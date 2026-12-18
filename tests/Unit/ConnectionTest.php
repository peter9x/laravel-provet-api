<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Mockery;
use Mupy\ProvetApi\Connection;
use Mupy\ProvetApi\ConnectionConfig;
use Mupy\ProvetApi\Exceptions\ProvetAuthenticationException;
use Mupy\ProvetApi\Exceptions\ProvetRequestException;
use Mupy\ProvetApi\Paths\Client;
use Mupy\ProvetApi\Paths\Invoice;
use Mupy\ProvetApi\Paths\Query;
use Orchestra\Testbench\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

class ConnectionTest extends TestCase
{
    private function connection(array $overrides = []): Connection
    {
        return new Connection(ConnectionConfig::fromArray('test', array_merge([
            'client_id' => 'id',
            'client_secret' => 'secret',
            'retries' => 3,
            'retry_delay_min' => 0,
            'retry_delay_max' => 0,
        ], $overrides)));
    }

    public function test_it_authenticates_and_fetches_a_resource(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/42/' => Http::response(['id' => 42, 'firstname' => 'Ada']),
        ]);

        $result = $this->connection()->get(Client::get(42));

        $this->assertSame(42, $result->id);
        $this->assertSame('Ada', $result->firstname);

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer tok-123'));
    }

    public function test_it_reuses_the_cached_token_across_requests(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/*' => Http::response(['id' => 1]),
        ]);

        $connection = $this->connection();
        $connection->get(Client::get(1));
        $connection->get(Client::get(2));

        Http::assertSentCount(3); // 1 token request + 2 resource requests
    }

    public function test_it_refreshes_the_token_and_retries_on_401(): void
    {
        Http::fakeSequence('provetcloud.com/test/oauth2/token/')
            ->push(['access_token' => 'stale'])
            ->push(['access_token' => 'fresh']);

        Http::fakeSequence('provetcloud.com/test/api/0.1/client/42/')
            ->push(['detail' => 'Unauthorized'], 401)
            ->push(['id' => 42]);

        $result = $this->connection()->get(Client::get(42));

        $this->assertSame(42, $result->id);
    }

    public function test_it_retries_on_429_and_honours_retry_after(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
        ]);

        Http::fakeSequence('provetcloud.com/test/api/0.1/client/42/')
            ->push(['detail' => 'Too Many Requests'], 429, ['Retry-After' => '0'])
            ->push(['id' => 42]);

        $result = $this->connection()->get(Client::get(42));

        $this->assertSame(42, $result->id);
    }

    public function test_it_throws_without_retrying_on_a_client_error(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/999/' => Http::response(['detail' => 'Not found'], 404),
        ]);

        $this->expectException(ProvetRequestException::class);

        $this->connection()->get(Client::get(999));

        Http::assertSentCount(2); // token + single failed attempt, no retry loop for 404
    }

    public function test_it_throws_a_provet_authentication_exception_when_the_token_request_fails(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['error' => 'invalid_client'], 400),
        ]);

        $this->expectException(ProvetAuthenticationException::class);

        $this->connection()->get(Client::get(1));
    }

    public function test_it_retries_on_server_errors(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
        ]);

        Http::fakeSequence('provetcloud.com/test/api/0.1/client/42/')
            ->push(['detail' => 'Bad Gateway'], 502)
            ->push(['id' => 42]);

        $this->assertSame(42, $this->connection()->get(Client::get(42))->id);
    }

    public function test_it_caches_get_responses_when_enabled(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/42/' => Http::response(['id' => 42]),
        ]);

        $connection = $this->connection(['use_cache' => true]);
        $connection->get(Client::get(42));
        $connection->get(Client::get(42));
        $connection->getUrl('https://provetcloud.com/test/api/0.1/client/42/');

        Http::assertSentCount(2); // token + one resource request, the rest served from cache
    }

    public function test_without_cache_always_hits_the_api(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/42/' => Http::response(['id' => 42]),
        ]);

        $cached = $this->connection(['use_cache' => true]);
        $cached->get(Client::get(42));

        $fresh = $cached->withoutCache();
        $fresh->get(Client::get(42));
        $fresh->get(Client::get(42));

        Http::assertSentCount(4); // token + cached request + two uncached requests
        $this->assertNotSame($cached, $fresh);
    }

    public function test_with_cache_enables_caching_on_an_uncached_connection(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/42/' => Http::response(['id' => 42]),
        ]);

        $connection = $this->connection()->withCache(60);
        $connection->get(Client::get(42));
        $connection->get(Client::get(42));

        Http::assertSentCount(2);
    }

    public function test_it_caches_the_token_no_longer_than_its_expires_in(): void
    {
        Http::fakeSequence('provetcloud.com/test/oauth2/token/')
            ->push(['access_token' => 'first', 'expires_in' => 120])
            ->push(['access_token' => 'second', 'expires_in' => 120]);

        $connection = $this->connection(['token_ttl' => 3600]);

        $this->assertSame('first', $connection->token());

        $this->travel(30)->seconds();
        $this->assertSame('first', $connection->token());

        $this->travel(31)->seconds(); // past expires_in minus the 60s safety margin
        $this->assertSame('second', $connection->token());
    }

    public function test_it_counts_records_with_a_single_item_page(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/invoice/*' => Http::response([
                'count' => 1234,
                'next' => null,
                'results' => [['id' => 1]],
            ]),
        ]);

        $count = $this->connection()->count(Invoice::all((new Query)->param('status', 3)->perPage(500)));

        $this->assertSame(1234, $count);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'invoice/')
            && $request['page_size'] === '1'
            && $request['page'] === '1'
            && $request['status'] === '3');
    }

    public function test_it_logs_retries_and_failures_to_the_configured_channel(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/42/' => Http::response(['detail' => 'Server Error'], 500),
        ]);

        $logger = Mockery::spy();
        Log::shouldReceive('channel')->with('provet')->andReturn($logger);

        try {
            $this->connection(['log_channel' => 'provet'])->get(Client::get(42));
            $this->fail('Expected a ProvetRequestException.');
        } catch (ProvetRequestException $exception) {
            $this->assertSame(500, $exception->status);
        }

        $logger->shouldHaveReceived('log')->with('warning', Mockery::any(), Mockery::any())->times(3);
        $logger->shouldHaveReceived('log')->with('error', Mockery::any(), Mockery::any())->once();
    }

    public function test_log_to_overrides_the_channel_and_null_disables_logging(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/999/' => Http::response(['detail' => 'Not found'], 404),
        ]);

        $logger = Mockery::spy();
        Log::shouldReceive('channel')->with('dw')->andReturn($logger);

        $connection = $this->connection();

        try {
            $connection->get(Client::get(999));
        } catch (ProvetRequestException) {
        }

        try {
            $connection->logTo('dw')->get(Client::get(999));
        } catch (ProvetRequestException) {
        }

        $logger->shouldHaveReceived('log')->with('info', Mockery::any(), Mockery::any())->once();
    }

    /**
     * A Guzzle middleware that records the URL of every request it sees.
     *
     * @param  list<string>  $seen
     */
    private function recordingMiddleware(array &$seen): callable
    {
        return function (callable $handler) use (&$seen): callable {
            return function (RequestInterface $request, array $options) use ($handler, &$seen) {
                $seen[] = (string) $request->getUri();

                return $handler($request, $options);
            };
        };
    }

    public function test_with_middleware_runs_on_every_api_request_but_not_on_the_token_request(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/42/' => Http::response(['id' => 42]),
            'provetcloud.com/test/api/0.1/client/' => Http::response(['id' => 43]),
            'provetcloud.com/test/api/0.1/invoice/?page=2' => Http::response([
                'count' => 2, 'next' => null, 'results' => [['id' => 2]],
            ]),
            'provetcloud.com/test/api/0.1/invoice/*' => Http::response([
                'count' => 2, 'next' => 'https://provetcloud.com/test/api/0.1/invoice/?page=2', 'results' => [['id' => 1]],
            ]),
        ]);

        $seen = [];
        $connection = $this->connection()->withMiddleware($this->recordingMiddleware($seen));

        $connection->get(Client::get(42));
        $connection->getUrl('https://provetcloud.com/test/api/0.1/client/42/');
        $connection->count(Invoice::all());
        $connection->post(Client::create(), ['firstname' => 'Ada']);
        $connection->put(Client::update(42), ['firstname' => 'Ada']);
        $connection->patch(Client::update(42), ['firstname' => 'Ada']);
        $connection->delete(Client::delete(42));
        $ids = [];
        foreach ($connection->paginate(Invoice::all()) as $invoice) {
            $ids[] = $invoice->id;
        }

        $this->assertSame([1, 2], $ids);
        $this->assertCount(9, $seen); // 7 calls + 2 pagination pages
        $this->assertEmpty(array_filter($seen, fn (string $url) => str_contains($url, 'oauth2/token')));
        Http::assertSentCount(10); // + the token request, which skipped the middleware
    }

    public function test_an_exception_thrown_by_the_middleware_on_429_escapes_without_retrying_or_sleeping(): void
    {
        Sleep::fake();

        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/42/' => Http::response(['detail' => 'Too Many Requests'], 429, ['Retry-After' => '30']),
        ]);

        $calls = 0;
        $throttle = function (callable $handler) use (&$calls): callable {
            return function (RequestInterface $request, array $options) use ($handler, &$calls) {
                $calls++;

                return $handler($request, $options)->then(function (ResponseInterface $response) {
                    if ($response->getStatusCode() === 429) {
                        throw new RuntimeException('throttled for '.$response->getHeaderLine('Retry-After'));
                    }

                    return $response;
                });
            };
        };

        try {
            $this->connection(['retries' => 3])->withMiddleware($throttle)->get(Client::get(42));
            $this->fail('Expected the middleware exception.');
        } catch (RuntimeException $exception) {
            $this->assertNotInstanceOf(ProvetRequestException::class, $exception);
            $this->assertSame('throttled for 30', $exception->getMessage());
        }

        $this->assertSame(1, $calls);
        Sleep::assertNeverSlept();
    }

    public function test_with_middleware_does_not_change_the_original_connection(): void
    {
        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/42/' => Http::response(['id' => 42]),
        ]);

        $seen = [];
        $original = $this->connection();
        $withMiddleware = $original->withMiddleware($this->recordingMiddleware($seen));

        $original->get(Client::get(42));
        $this->assertCount(0, $seen);

        $withMiddleware->get(Client::get(42));
        $this->assertCount(1, $seen);
        $this->assertNotSame($original, $withMiddleware);
    }

    public function test_without_middleware_a_429_still_sleeps_for_retry_after_and_retries(): void
    {
        Sleep::fake();

        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
        ]);

        Http::fakeSequence('provetcloud.com/test/api/0.1/client/42/')
            ->push(['detail' => 'Too Many Requests'], 429, ['Retry-After' => '7'])
            ->push(['id' => 42]);

        $this->assertSame(42, $this->connection()->get(Client::get(42))->id);

        Sleep::assertSlept(fn ($duration) => (int) $duration->totalSeconds === 7);
    }

    public function test_request_exception_exposes_response_headers_and_retry_after(): void
    {
        Sleep::fake();

        Http::fake([
            'provetcloud.com/test/oauth2/token/' => Http::response(['access_token' => 'tok-123']),
            'provetcloud.com/test/api/0.1/client/42/' => Http::response(['detail' => 'Too Many Requests'], 429, ['Retry-After' => '12']),
        ]);

        try {
            $this->connection(['retries' => 1])->get(Client::get(42));
            $this->fail('Expected a ProvetRequestException.');
        } catch (ProvetRequestException $exception) {
            $this->assertSame(429, $exception->status);
            $this->assertSame('12', $exception->header('retry-after'));
            $this->assertSame(12, $exception->retryAfter());
            $this->assertArrayHasKey('Retry-After', $exception->headers);
        }
    }
}
