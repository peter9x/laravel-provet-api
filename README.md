<p align="center">
    <a href="https://github.com/peter9x/laravel-provet-api/actions"><img src="https://github.com/peter9x/laravel-provet-api/actions/workflows/php.yml/badge.svg" alt="Build Status"></a>
    <a href="https://packagist.org/packages/peter9x/laravel-provet-api"><img src="https://img.shields.io/packagist/v/peter9x/laravel-provet-api?style=for-the-badge" alt="Latest Stable Version"></a>
    <a href="https://packagist.org/packages/peter9x/laravel-provet-api"><img src="https://img.shields.io/packagist/l/peter9x/laravel-provet-api?style=for-the-badge" alt="License"></a>
</p>

# Laravel Provet API

A Laravel package for communicating with the [Provet Cloud API](https://developers.provetcloud.com/restapi/0.1/).

## Features

- OAuth2 client-credentials authentication with token caching
- Multiple named connections (multi-tenant / multi-organization support)
- Typed, capability-safe resource path builders (`Client::all()`, `Patient::get(42)`, ...)
- Fluent filter/pagination query builder
- Automatic retries with 401/429 handling, or your own HTTP middleware for external rate limiting
- Lazy, memory-safe pagination for large datasets
- Laravel Facade

## Installation

```bash
composer require peter9x/laravel-provet-api
php artisan vendor:publish --provider="Mupy\\ProvetApi\\ProvetServiceProvider" --tag=config
```

## Configuration

Set your Provet credentials in `.env`:

```env
PROVET_ID=7456
PROVET_CLIENT_ID=your-client-id
PROVET_CLIENT_SECRET=your-client-secret
```

For multiple tenants/organizations, add one entry per connection in `config/provet.php`:

```php
'default' => env('PROVET_CONNECTION', '7456'),

'connections' => [
    '7456' => [
        'client_id' => env('PROVET_API_7456_ID'),
        'client_secret' => env('PROVET_API_7456_SECRET'),
    ],
    '2449' => [
        'client_id' => env('PROVET_API_2449_ID'),
        'client_secret' => env('PROVET_API_2449_SECRET'),
    ],
],
```

## Usage

```php
use Mupy\ProvetApi\Facades\Provet;
use Mupy\ProvetApi\Paths\Client;
use Mupy\ProvetApi\Paths\Query;
use Mupy\ProvetApi\Enums\Operator;

// Retrieve
$client = Provet::get(Client::get(42));

// List, with filters, ordering and pagination
$query = (new Query())
    ->where('email', Operator::ICONTAINS, 'acme')
    ->orderByDesc('created')
    ->perPage(50);

$clients = Provet::get(Client::all($query));

// Create / update / delete (only exposed on resources the API actually supports)
Provet::post(Client::create(), ['firstname' => 'Ada']);
Provet::patch(Client::update(42), ['firstname' => 'Ada Lovelace']);
Provet::delete(Client::delete(42));
```

### Dependency injection

`ProvetClient` is bound as a singleton, so it can be injected instead of using the facade:

```php
use Mupy\ProvetApi\ProvetClient;
use Mupy\ProvetApi\Paths\Client;

class SyncClientsController
{
    public function __construct(
        private readonly ProvetClient $provet,
    ) {}

    public function __invoke(int $id)
    {
        // Pass a connection name to use a tenant other than the default one.
        return $this->provet->connection('2449')->get(Client::get($id));
    }
}
```

### Multiple connections

```php
Provet::connection('2449')->get(Client::all());
```

### Pagination

`paginate()` streams results lazily, following the API's `next` links, so it's safe for endpoints with millions of records:

```php
use Mupy\ProvetApi\Paths\Invoice;

foreach (Provet::paginate(Invoice::all()) as $invoice) {
    // one invoice at a time, no buffering
}

// Or with a stop condition and progress tracking:
Provet::paginate(Invoice::all())
    ->onPageEnd(fn ($page) => logger()->info("page done, next: {$page->next}"))
    ->each(function ($invoice) {
        // return false to stop early
    });
```

To resume a walk that stopped (e.g. a failed sync), save the page's `next` link in `onPageEnd()` and pass it back with `startingAt()`:

```php
Provet::paginate(Invoice::all($query))
    ->startingAt($savedNextUrl) // null starts from the first page
    ->onPageEnd(fn ($page) => $state->update(['next' => $page->next]))
    ->each(fn ($invoice) => $this->store($invoice));
```

### Counting records

`count()` returns a list endpoint's total without fetching the records (it requests a single-item page):

```php
$total = Provet::connection('5200')->count(Invoice::all((new Query)->param('status', 3)));
```

### Filters, dates and raw parameters

```php
$query = (new Query)
    ->modifiedSince(now('Europe/Madrid')->subDay()) // modified__gte
    ->createdSince('2026-01-01 00:00:00')         // created__gte
    ->where('invoice_number', Operator::NOT_NULL, true)
    ->where('id', Operator::IN, [10, 11, 12])
    ->param('client', 42)                         // plain `client=42`, no operator
    ->orderBy('id');
```

Dates (`DateTimeInterface`) are sent as wall-clock time (`Y-m-d H:i:s`) without an offset, so convert them to the tenant's timezone first.

### Response cache

With `use_cache` enabled, successful GET responses (including `getUrl()` and pagination pages) are cached for `cache_ttl` seconds. Override it per call:

```php
// Always fresh data, e.g. for data warehouse syncs
Provet::connection('5200')->withoutCache()->get(Invoice::get(1));

// Cache on a connection that has it disabled
Provet::connection('5200')->withCache(600)->get(VatGroup::all());
```

Access tokens are cached for `token_ttl` seconds, or less when the token response's `expires_in` is shorter.

### Logging

Set `log_channel` on a connection (or `PROVET_LOG_CHANNEL`) to log retries (warning), failed requests (error; 404s as info) and authentication failures. Override it per call with `logTo()`:

```php
Provet::connection('5200')->logTo('provet-sync')->get(Client::get(42));
```

### HTTP middleware (external rate limiting)

`withMiddleware()` returns a copy of the connection that runs a [Guzzle middleware](https://docs.guzzlephp.org/en/stable/handlers-and-middleware.html) on every API request: `get`, `getUrl`, `count`, `post`, `put`, `patch`, `delete` and every `paginate()` page. The OAuth token request is left out. Call it several times to stack middleware.

Use it to control rate limiting yourself, e.g. in a queued job: throw from the middleware on a 429 and the exception leaves the connection as-is. It is not retried, not wrapped and does not sleep, so the job can release itself back onto the queue instead of blocking a worker:

```php
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

$throttle = fn (callable $handler) => function (RequestInterface $request, array $options) use ($handler) {
    return $handler($request, $options)->then(function (ResponseInterface $response) {
        if ($response->getStatusCode() === 429) {
            throw new ApiThrottledException((int) $response->getHeaderLine('Retry-After'));
        }

        return $response;
    });
};

try {
    Provet::connection('5200')->withoutCache()->withMiddleware($throttle)->get(Invoice::all());
} catch (ApiThrottledException $exception) {
    $this->release($exception->retryAfter); // inside a queued job
}
```

Without middleware nothing changes: a 429 still waits for `Retry-After` and retries in-process, up to `retries` times.

When retries run out, `ProvetRequestException` carries the response headers, so the wait is still available without middleware:

```php
try {
    Provet::get(Client::get(42));
} catch (ProvetRequestException $exception) {
    $exception->status;                // 429
    $exception->header('Retry-After'); // '30' (case-insensitive lookup)
    $exception->retryAfter();          // 30, or null when absent / not numeric
    $exception->headers;               // all response headers
}
```
