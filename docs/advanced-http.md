# Advanced HTTP client

Use `Mautic::http()` for generic HTTP responses and per-request options.
`Mautic::request()` and `requestOn()` retain their legacy contracts. The Contacts
and Emails resources retain their typed, resource-specific responses and errors.

```php
$response = Mautic::on('secondary')->http()
    ->acceptJson()
    ->withQueryParameters(['limit' => 20])
    ->retry(3)
    ->get('contacts', ['start' => 0]);

$created = Mautic::http()->asJson()->post('contacts/new', [
    'firstname' => 'Jane',
]);
```

The builder fixes the connection name when created. It resolves the settings
and authenticates when you execute an operation. Fluent configuration returns
a new builder. Supported methods are GET, HEAD, POST, PUT, PATCH and DELETE,
including through `send()`.

GET and HEAD use terminal data as query parameters and send no body. Terminal
query values replace builder values by key, including replacing entire nested
arrays. Null query values are omitted. False, zero and empty strings are
preserved. Write operations use form encoding by default. Use `asJson()` to
encode terminal data as JSON or `withJsonBody()` for an explicit value such as
`null`, `false` or an empty object. Explicit JSON cannot be combined with
nonempty terminal data or form mode.

Pass relative API endpoints such as `contacts/123`. Segments accept ASCII
letters, digits, hyphens, underscores, dots and tildes. Dot segments, escapes,
embedded query strings, fragments and absolute paths are rejected. Use
`withQueryParameters()` for query strings. Redirects are disabled. Custom
headers cannot override authentication, cookies, framing, body encoding, method
or proxy and forwarding controls. Use `accept()` or `acceptJson()` to set Accept.

## Options and response handling

Options resolve in order from the builder, the connection's `http` array, the
global `mautic.http` array, and built-in defaults. The defaults are 5 seconds
to connect, 30 seconds per request and 10 MiB of response data. Timeouts below
one millisecond are rejected. These options apply to advanced calls only.

`MauticHttpResponse` exposes status, connection, method, endpoint and body.
`isJson()` distinguishes valid JSON, including JSON null, from textual or empty
responses. `json()` returns objects, lists and scalars as decoded, or null for
non-JSON. Invalid JSON on a successful JSON response raises
`InvalidResponseException`. HTTP error classification comes before JSON parsing.
A functional failure encoded in HTTP 2xx remains available in the response.
The response exposes only Content-Type, Content-Length, Retry-After, Date,
ETag, Last-Modified and Cache-Control, preserving repeated values.
The body can contain sensitive application data from the configured server.

The default cURL transport counts decoded bytes while writing to a bounded
sink, including on error responses. Over-limit transfers raise
`ResponseSizeExceededException`. Custom transports must implement
`BoundedHttpTransportInterface` and enforce `TransportOptions::maxResponseBytes`
during transfer, before materializing an excessive body. Advanced calls reject
transports without the capability before authentication. The default advanced
adapter requires an available PHP cURL handler. A runtime without cURL can use
a custom bounded transport. The package's existing Composer cURL requirement
still applies to normal installations. A
`GuzzleTransport` constructed with a caller-supplied client remains supported
for the existing profiles. For advanced calls use the default cURL adapter
or supply a bounded implementation. Advanced requests use the transport
binding directly after authentication. Existing factory request overrides
continue to apply to their legacy and typed paths.

## Retries

Retries are off by default. `retry(3)` permits at most three total
attempts for GET and HEAD. The absolute cap is five. `withoutRetries()` overrides
inherited policies. Writes reject an explicit retry request and ignore inherited
retry settings. Only HTTP 429, 502, 503 and 504 and recognized transient cURL
failures are eligible. TLS, response size, JSON and auth failures are excluded.
Client Credentials invalidates a token after HTTP 401 for the next operation
without replaying the current request.

Backoff starts at 250 ms, doubles to a cap of 2,000 ms and uses full jitter by
default. A valid Retry-After value is a minimum wait and is honored if the
remaining budget allows another attempt. Past dates impose no wait. Invalid
values are ignored. The default 30-second retry budget begins with API
transport, includes the first attempt and sleeps, and excludes OAuth token
acquisition and locks. The last effective failure is returned when time or
attempts run out.

Multipart, downloads and the public test fake remain planned.
