<?php

declare(strict_types=1);

namespace Mupy\ProvetApi\Paths;

use DateTimeInterface;
use Mupy\ProvetApi\Enums\Operator;

/**
 * Fluent builder for the filter, pagination and ordering query parameters
 * accepted by Provet Cloud list endpoints (`field__operator=value`).
 */
final class Query
{
    /**
     * Dates are sent as wall-clock time, without an offset: convert them to the
     * tenant's timezone before passing them in.
     */
    public const DATE_FORMAT = 'Y-m-d H:i:s';

    /** @var array<string, string> */
    private array $filters = [];

    private ?int $page = null;

    private ?int $perPage = null;

    /** @var list<string> */
    private array $ordering = [];

    private ?bool $withArchived = null;

    private bool $matchAny = false;

    public function where(string $field, Operator $operator, mixed $value): static
    {
        $this->filters[$field.'__'.$operator->value] = $this->formatValue($value);

        return $this;
    }

    /**
     * Add a raw query parameter that does not follow the `field__operator`
     * syntax, e.g. `client=42` on endpoints filtered by a plain field.
     */
    public function param(string $key, mixed $value): static
    {
        $this->filters[$key] = $this->formatValue($value);

        return $this;
    }

    /**
     * Records modified at or after the given moment (`modified__gte`).
     */
    public function modifiedSince(DateTimeInterface|string $since): static
    {
        return $this->where('modified', Operator::GREATER_THAN_OR_EQUAL, $since);
    }

    /**
     * Records created at or after the given moment (`created__gte`).
     */
    public function createdSince(DateTimeInterface|string $since): static
    {
        return $this->where('created', Operator::GREATER_THAN_OR_EQUAL, $since);
    }

    public function page(int $page): static
    {
        $this->page = $page;

        return $this;
    }

    public function perPage(int $perPage): static
    {
        $this->perPage = $perPage;

        return $this;
    }

    public function orderBy(string $field): static
    {
        $this->ordering[] = $field;

        return $this;
    }

    public function orderByDesc(string $field): static
    {
        $this->ordering[] = '-'.$field;

        return $this;
    }

    public function withArchived(bool $withArchived = true): static
    {
        $this->withArchived = $withArchived;

        return $this;
    }

    /**
     * Combine filters with OR instead of the API's default AND.
     */
    public function matchAny(): static
    {
        $this->matchAny = true;

        return $this;
    }

    public function toArray(): array
    {
        $params = $this->filters;

        if ($this->page !== null) {
            $params['page'] = $this->page;
        }

        if ($this->perPage !== null) {
            $params['page_size'] = $this->perPage;
        }

        if ($this->ordering !== []) {
            $params['ordering'] = implode(',', $this->ordering);
        }

        if ($this->withArchived !== null) {
            $params['include_archived'] = $this->withArchived ? 'true' : 'false';
        }

        if ($this->matchAny) {
            $params['filter_type'] = 'or';
        }

        return $params;
    }

    private function formatValue(mixed $value): string
    {
        if (is_array($value)) {
            return implode(',', array_map($this->formatValue(...), $value));
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format(self::DATE_FORMAT);
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }
}
