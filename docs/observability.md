# Optional observability

Observability is disabled by default. It does not install the dashboard, contact Mautic for monitoring, persist telemetry, or make extra authorization requests.

## Configuration

In `config/mautic.php`:

```php
'observability' => [
    'enabled' => true,
    'connections' => [
        'main' => 'primary',
        'service' => 'automation',
    ],
    'observe_fakes' => false,
],
```

Keys are existing connection names; values are explicit, administrator-approved, non-sensitive aliases (1–64 ASCII letters, digits, underscores or hyphens, beginning with a letter or digit). Never use credentials or private names as aliases. Invalid, duplicate and unmapped aliases are omitted.

Resolve `CostaMateus\Mautic\Observability\Contracts\ConnectionCatalogInterface` from the Laravel container and call `connections()`. Each immutable `Data\ConnectionDescriptor` serializes exactly `connection_id`, `authentication_method` and `is_default`. Configured connections do not establish connectivity or valid authorization.

## Observer contract

Implement `CostaMateus\Mautic\Observability\Contracts\ObservationObserverInterface`:

```php
public function observe(
    OperationCompleted | TransportAttemptCompleted | AuthenticationCompleted $event
): void;
```

The event classes belong to `CostaMateus\Mautic\Observability\Events`. Register your observer as a Laravel container service, then register the service name in the dispatcher from your application's service provider:

```php
$app->make(\CostaMateus\Mautic\Observability\ObserverDispatcher::class)
    ->register(MyObservationObserver::class);
```

The dispatcher resolves each service independently and isolates thrown exceptions. Reentrant observations in the same execution context are suppressed. Delivery is synchronous, best-effort and in-process, not durable; keep observers fast and non-blocking. Operation-associated observations are delivered after the operation, outside critical token locks and retry budgets. An abruptly terminated process may produce no terminal event. No delivery order across operations or processes is guaranteed.

## Public schema version 1

Events are immutable, typed DTOs with JSON serialization restricted to the following fields:

| Common field | Value |
|---|---|
| schema_version | 1 |
| event_id | randomly generated UUID v4 |
| operation_id | UUID v4 of the logical operation, or null for standalone authentication |
| occurred_at | UTC timestamp |
| connection_id | approved alias |
| authentication_method | basic, authorization_code, client_credentials, unknown |
| source | real, simulated |
| duration_ms | monotonic milliseconds, or null when unavailable |

| Event | Additional fields |
|---|---|
| OperationCompleted | operation_type, resource, method, outcome, http_status, error_category, attempt_count |
| TransportAttemptCompleted | method, attempt_number, outcome, http_status, error_category |
| AuthenticationCompleted | authentication_action, outcome, http_status, error_category |

Operation types: legacy, typed_resource, advanced_http, upload, download. Resource values: contacts, emails, generic. Methods use a closed HTTP method enum (GET, POST, PUT, PATCH, DELETE, HEAD, OPTIONS, CONNECT, TRACE, unknown). Outcomes: success, failure, unknown. Authentication actions: authorization_initiated, token_exchange, token_acquired, token_refreshed, token_reissued, token_reused, token_invalidated.

Error categories: configuration, authentication, authorization, not_found, rate_limit, validation, timeout, transport, server, invalid_response, response_size_exceeded, file_transfer, unknown. Successful events have no error category. Status and attempt count may be null when a custom implementation supplies no evidence.

The API never uses a decoded integer JSON value as evidence of an HTTP status. A typed validation error can produce a failed operation with an HTTP 200 transport attempt. Each observed retry has its own attempt event but shares the logical operation identifier. Auth actions distinguish initiation from completed token exchange, actual refresh from token reuse, and invalidation from acquisition.

A fake is not observed unless explicitly opted in through `observe_fakes`. Simulated operations and attempts carry `source: simulated` and do not generate real authentication observations.

Only the listed fields are serialized, not raw endpoints, request data, credentials, tokens, files or exception details. Observability contracts and schema are public, subject to semantic versioning. Custom factory implementations which bypass the instrumented transport may produce an unknown outcome or missing attempt metadata; the package does not infer it from return values.

No persistence, aggregation, background monitoring, alerting or dashboard administration is provided by this feature.
