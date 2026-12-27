# Incoming Mautic webhooks

Register the receiver explicitly in a machine-to-machine route group. Use HTTPS, a request-size limit at the ingress, and a rate limiter suited to the configured sender. Keep session authentication and CSRF middleware out of this route. If it is mounted in the web group, exempt only this route from CSRF protection.

```php
use CostaMateus\Mautic\Webhooks\WebhookController;

Route::post('/mautic/hooks/{receiver}', WebhookController::class);
```

Set the receiver in `config/mautic.php` and configure the same secret on its Mautic webhook.

```php
'webhooks' => [
    'receivers' => [
        'marketing' => [
            'connection' => 'main',
            'secret' => env('MAUTIC_MARKETING_WEBHOOK_SECRET'),
            'events' => ['mautic.lead_post_save_new'],
            'cache_store' => 'database',
        ],
    ],
    'max_body_bytes' => 1048576,
    'max_events' => 100,
    'replay_ttl' => 86400,
],
```

The alias in the URL selects the receiver. The controller verifies one `Webhook-Signature` header against the raw body using Base64-encoded HMAC-SHA256. Configure intermediaries to preserve the body and avoid normalizing duplicates into a single valid signature. The controller validates the entire event map, including the event allowlist, before dispatching.

Register Laravel listeners for `CostaMateus\Mautic\Webhooks\WebhookReceived`. Each event provides the receiver, connection, event type, signed item payload and opaque `deliveryKey`. This payload can contain personal data. Limit what listeners log, retain or serialize to queues.

| Status | Meaning |
| --- | --- |
| 200 | All local dispatch calls returned, or an identical delivery completed earlier. |
| 400 | Invalid batch or event not allowed. |
| 401 | Invalid or missing signature. |
| 404 | Unknown receiver. |
| 413 | Byte or item limit exceeded. |
| 503 | Concurrent delivery, unavailable store, invalid receiver configuration or failed dispatch. |

Use the same atomic cache store and prefix across the receiving workers. The cache stores a completion cursor, never the body. Identical retransmissions resume at the first incomplete item while that cursor survives. Set `replay_ttl` to at least 120 seconds, the duration of the processing lease. Keep synchronous listeners short, queue longer work using native listeners, and track their outcomes there. A crash between a listener effect and the cursor update can repeat the item. Use `deliveryKey` in application-level durable idempotency where needed. Changing the body, eviction or expiry can admit an otherwise repeated delivery. The sender controls its retry policy.

## Shared Client Credentials cache

Set `client_credentials_cache_store` on a Client Credentials connection to opt in. Workers sharing this store must also share the application cache prefix and encryption key. Give different applications separate prefixes even when they use the same backend. Cache entries contain the encrypted access token and absolute expiry; synchronize host clocks. The package coordinates emission through the cache lock and conditionally invalidates the token on HTTP 401. Cache failures surface as errors. An absent or null setting keeps process-local token reuse.

This option uses Laravel's encryption and atomic cache contracts. It does not use a token table or store refresh tokens. Existing authentication observations continue to provide sanitized operation metadata. See [observability](observability.md).
