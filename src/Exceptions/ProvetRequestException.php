<?php

declare(strict_types=1);

namespace Mupy\ProvetApi\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

final class ProvetRequestException extends RuntimeException
{
    private function __construct(
        string $message,
        public readonly int $status,
        public readonly string $method,
        public readonly string $url,
        public readonly ?string $responseBody,
        /** @var array<string, list<string>> */
        public readonly array $headers = [],
    ) {
        parent::__construct($message, $this->status);
    }

    public static function fromResponse(?Response $response, string $method, string $url): self
    {
        if (! $response instanceof Response) {
            return new self(
                "Provet API request failed: no response received for {$method} {$url}.",
                0,
                $method,
                $url,
                null,
            );
        }

        return new self(
            "Provet API request failed with status {$response->status()} for {$method} {$url}.",
            $response->status(),
            $method,
            $url,
            $response->body(),
            $response->headers(),
        );
    }

    /**
     * A response header's first value, matched case-insensitively.
     */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $values) {
            if (strcasecmp((string) $key, $name) === 0) {
                $value = is_array($values) ? ($values[0] ?? null) : $values;

                return $value === null ? null : (string) $value;
            }
        }

        return null;
    }

    /**
     * Seconds to wait before retrying, from a numeric `Retry-After` header.
     */
    public function retryAfter(): ?int
    {
        $value = $this->header('Retry-After');

        return is_numeric($value) ? max((int) $value, 0) : null;
    }
}
