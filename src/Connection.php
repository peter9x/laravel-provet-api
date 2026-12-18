<?php

declare(strict_types=1);

namespace Mupy\ProvetApi;

use Illuminate\Http\Client\ConnectionException as HttpConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Mupy\ProvetApi\Exceptions\ProvetAuthenticationException;
use Mupy\ProvetApi\Exceptions\ProvetRequestException;
use Mupy\ProvetApi\Paths\Path;

/**
 * A single, authenticated connection to one Provet Cloud organization (tenant).
 * Handles OAuth2 client-credentials auth, token caching, retries and rate limiting.
 */
final class Connection
{
    /**
     * Seconds subtracted from the token's `expires_in`, so a cached token is
     * never sent right as it expires.
     */
    private const TOKEN_EXPIRY_MARGIN = 60;

    private bool $useCache;

    private int $cacheTtl;

    private ?string $logChannel;

    /**
     * Guzzle middleware applied to every API request (not the token request).
     *
     * @var list<callable>
     */
    private array $middleware = [];

    public function __construct(
        private readonly ConnectionConfig $config,
    ) {
        $this->useCache = $config->useCache;
        $this->cacheTtl = $config->cacheTtl;
        $this->logChannel = $config->logChannel;
    }

    /**
     * A copy of this connection that always hits the API, ignoring the
     * response cache (e.g. for data syncs that must never read stale data).
     */
    public function withoutCache(): self
    {
        $clone = clone $this;
        $clone->useCache = false;

        return $clone;
    }

    /**
     * A copy of this connection that caches successful GET responses, even
     * when the connection's config disables the response cache.
     */
    public function withCache(?int $ttl = null): self
    {
        $clone = clone $this;
        $clone->useCache = true;
        $clone->cacheTtl = $ttl ?? $this->cacheTtl;

        return $clone;
    }

    /**
     * A copy of this connection that logs retries and failed requests to the
     * given channel; null disables logging.
     */
    public function logTo(?string $channel): self
    {
        $clone = clone $this;
        $clone->logChannel = $channel;

        return $clone;
    }

    /**
     * A copy of this connection that runs the given Guzzle middleware on every
     * API request (GET, POST, PUT, PATCH, DELETE and pagination pages), but not
     * on the OAuth token request. Exceptions thrown by the middleware (e.g. an
     * external rate limiter reacting to a 429) are rethrown as-is, without
     * retries or sleeping.
     */
    public function withMiddleware(callable $middleware): self
    {
        $clone = clone $this;
        $clone->middleware[] = $middleware;

        return $clone;
    }

    public function config(): ConnectionConfig
    {
        return $this->config;
    }

    public function get(Path $path): object
    {
        return $this->cachedGet($this->urlFor($path));
    }

    /**
     * Fetch an already-resolved absolute URL directly, e.g. a pagination `next`
     * link or a hyperlinked resource (`invoice.client`, `invoice.invoice_row[]`).
     */
    public function getUrl(string $url): object
    {
        return $this->cachedGet($url);
    }

    /**
     * Total number of records a list endpoint matches, without fetching them:
     * requests a single-item page and reads its `count`.
     */
    public function count(Path $path): int
    {
        $result = $this->get(new Path([
            'endpoint' => $path->getEndPoint(),
            'query' => array_merge($path->getQuery(), ['page' => 1, 'page_size' => 1]),
        ]));

        return (int) ($result->count ?? count($result->results ?? []));
    }

    public function post(Path $path, array $data = []): object
    {
        return $this->send('POST', $path, ['json' => $data])->object();
    }

    public function put(Path $path, array $data = []): object
    {
        return $this->send('PUT', $path, ['json' => $data])->object();
    }

    public function patch(Path $path, array $data = []): object
    {
        return $this->send('PATCH', $path, ['json' => $data])->object();
    }

    public function delete(Path $path): bool
    {
        return $this->send('DELETE', $path)->successful();
    }

    public function paginate(Path $path): Paginator
    {
        return new Paginator($this, $path);
    }

    /**
     * The current bearer token, fetching (and caching) a new one if needed.
     * It is cached for the configured `token_ttl`, or for less when the API
     * reports an earlier `expires_in`.
     */
    public function token(bool $fresh = false): string
    {
        if ($fresh) {
            Cache::forget($this->tokenCacheKey());
        }

        $cached = Cache::get($this->tokenCacheKey());

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        [$token, $expiresIn] = $this->requestToken();

        $ttl = $this->config->tokenTtl;

        if ($expiresIn !== null) {
            $ttl = min($ttl, max($expiresIn - self::TOKEN_EXPIRY_MARGIN, 1));
        }

        Cache::put($this->tokenCacheKey(), $token, $ttl);

        return $token;
    }

    /**
     * @return array{0: string, 1: int|null} The access token and its `expires_in`, in seconds.
     */
    private function requestToken(): array
    {
        $response = Http::asForm()
            ->timeout($this->config->timeout)
            ->post($this->config->authUrl(), [
                'grant_type' => 'client_credentials',
                'client_id' => $this->config->clientId,
                'client_secret' => $this->config->clientSecret,
            ]);

        if ($response->failed()) {
            $this->log('error', 'Provet authentication failed', [
                'connection' => $this->config->name,
                'status' => $response->status(),
            ]);

            throw ProvetAuthenticationException::fromResponse($response, $this->config->name);
        }

        $token = $response->json('access_token');

        if (! is_string($token) || $token === '') {
            throw ProvetAuthenticationException::invalidTokenResponse($this->config->name);
        }

        $expiresIn = $response->json('expires_in');

        return [$token, is_numeric($expiresIn) ? (int) $expiresIn : null];
    }

    private function cachedGet(string $url): object
    {
        if (! $this->useCache) {
            return $this->send('GET', $url)->object();
        }

        return Cache::remember(
            $this->responseCacheKey($url),
            $this->cacheTtl,
            fn (): object => $this->send('GET', $url)->object(),
        );
    }

    private function send(string $method, Path|string $target, array $options = []): Response
    {
        $url = $this->urlFor($target);
        $response = null;

        for ($attempt = 1; $attempt <= $this->config->retries; $attempt++) {
            try {
                $request = Http::withToken($this->token())
                    ->timeout($this->config->timeout);

                foreach ($this->middleware as $middleware) {
                    $request = $request->withMiddleware($middleware);
                }

                $response = $request->send($method, $url, $options);
            } catch (HttpConnectionException $exception) {
                $this->logRetry($method, $url, $attempt, $exception->getMessage());
                $this->sleep();

                continue;
            }

            if ($response->successful() || $response->status() === 204) {
                return $response;
            }

            if ($response->status() === 401) {
                $this->logRetry($method, $url, $attempt, 'HTTP 401');
                $this->token(fresh: true);
                $this->sleep();

                continue;
            }

            if ($response->status() === 429) {
                $this->logRetry($method, $url, $attempt, 'HTTP 429');
                $this->sleep($response->header('Retry-After'));

                continue;
            }

            if ($response->status() >= 500) {
                $this->logRetry($method, $url, $attempt, "HTTP {$response->status()}");
                $this->sleep();

                continue;
            }

            break;
        }

        $exception = ProvetRequestException::fromResponse($response, $method, $url);

        $this->log($exception->status === 404 ? 'info' : 'error', $exception->getMessage(), [
            'connection' => $this->config->name,
            'status' => $exception->status,
            'method' => $method,
            'url' => $url,
        ]);

        throw $exception;
    }

    private function logRetry(string $method, string $url, int $attempt, string $reason): void
    {
        $this->log('warning', "Provet API request failed ({$reason}), retrying", [
            'connection' => $this->config->name,
            'method' => $method,
            'url' => $url,
            'attempt' => $attempt,
            'retries' => $this->config->retries,
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function log(string $level, string $message, array $context = []): void
    {
        if ($this->logChannel === null) {
            return;
        }

        Log::channel($this->logChannel)->log($level, $message, $context);
    }

    private function urlFor(Path|string $target): string
    {
        if (is_string($target)) {
            return $target;
        }

        return $this->config->baseUrl().ltrim((string) $target, '/');
    }

    private function sleep(?string $retryAfter = null): void
    {
        $seconds = is_numeric($retryAfter)
            ? (int) $retryAfter
            : random_int($this->config->retryDelayMin, $this->config->retryDelayMax);

        Sleep::sleep($seconds);
    }

    private function tokenCacheKey(): string
    {
        return "mupy:provet-api:token:{$this->config->name}";
    }

    private function responseCacheKey(string $url): string
    {
        return 'mupy:provet-api:response:'.$this->config->name.':'.sha1($url);
    }
}
