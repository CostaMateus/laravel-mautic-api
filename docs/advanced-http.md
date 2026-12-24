# Advanced HTTP client

For application tests, see [request fakes](request-fakes.md) for deterministic
retries, multipart validation and fixture-backed downloads.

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

## File transfers

```php
$result = Mautic::on('secondary')->http()
    ->attachFile('file', $zipPath)
    ->post('themes/new');

$download = Mautic::http()->validateZip()
    ->download('themes/blank', $destination);
```

`attach()` accepts binary strings, PHP stream resources and PSR-7 streams.
`attachFile()` opens local files when the request runs. Both select multipart
automatically. Multipart supports POST, PUT and PATCH, repeated attachment names,
and ordinary form fields. The caller retains ownership of supplied streams.
The request consumes them from their current cursor, so reusing a builder with
a consumed stream may send different bytes. Internally opened files are closed
by the package.

The upload limit includes the complete multipart body. Downloads count decoded
bytes written to disk. Both default to 100 MiB and 120 seconds. The limit can be
reduced in `mautic.http.upload.max_bytes` or `mautic.http.download.max_bytes`,
in the connection's `http` settings, or per operation via `maxUploadBytes()` and
the `maxBytes` download argument. The corresponding `timeout` settings apply
to transfers, with the builder's explicit timeout taking precedence.
Transfers ignore inherited retry policies and reject explicit retries.

Downloads require a complete HTTP 200 response. Use `allowJson()` for a JSON
file or `accept('text/html')` for HTML. Use `validateZip()` for optional
structural ZIP validation with `ext-zip` before publication. Structural
validation checks the archive format. The caller owns any later extraction and
handling of its contents.

Supply a local destination in an existing writable directory under your
control. The client writes a temporary file in that directory and publishes it
only after transfer and validation complete. By default publication requires
filesystem support for hard links, which prevent a concurrent writer from
silently overwriting a destination. With `overwrite: true`, publication relies
on a same-directory rename and fails if the platform rejects replacement.
`MauticDownloadResponse` exposes the path, byte count and safe HTTP metadata.
The published file belongs to the caller.

The default adapter uses cURL. A replacement must implement
`FileTransferTransportInterface` and honor its streaming and limit guarantees.
Local transfer failures use `FileTransferException` or its specialized types.
Response size violations remain `ResponseSizeExceededException`.
