# Architecture overview

The service provider registers the facade, connection manager, factory, and OAuth registration route. The manager resolves Laravel configuration. The factory sends requests to the Mautic REST API and coordinates OAuth token exchange and persistence. [Laravel package development](https://laravel.com/docs/12.x/packages) · [Mautic authentication](https://devdocs.mautic.org/en/7.3/rest_api/authentication.html)

| Status | Behavior |
| --- | --- |
| Published in v5.0.0 | `Mautic::request()` uses the default connection, sends form parameters, and returns a decoded response or the status code for HTTP client errors. Basic Authentication works without OAuth storage. Authorization Code persists access and refresh tokens in the database. |
| Implemented locally, unreleased | `Mautic::requestOn()` selects a named connection for one call. OAuth registration, callback, token lookup, and refresh use the connection identity. The additive migration leaves legacy rows unassigned until their origins are confirmed. |
| Implemented locally, unreleased | Explicit Client Credentials connections acquire and reuse bearer tokens in memory, using the same API transport hook. |
| Implemented locally, unreleased | Typed Contacts and Emails share existing authentication and HTTP transport while retaining actual response status. |
| Implemented locally, unreleased | A replaceable PSR-7 transport handles package-owned API calls and OAuth token exchanges. |
| Implemented locally, unreleased | Advanced HTTP with generic responses, bounded transfers and opt-in retries for GET and HEAD. |
| Integrated, unreleased | Bounded multipart uploads, streaming file downloads and optional ZIP validation. |
| Implemented locally, unreleased | [Request fakes](../request-fakes.md) intercept managed operations before authentication and reuse response and file processing. |
| Planned | Optional Laravel integrations. See the [roadmap](../roadmap/technical-roadmap.md). |
| Local implementation under validation | [Eloquent contact synchronization](../eloquent-sync.md) uses typed Contacts, an opt-in model contract and database-backed write intentions. |

The connection identity combines the configured name, base URL, and OAuth client identifier. The native PHP session binds authorization to that identity. When the route uses Laravel session middleware, the callback also checks the initiating Laravel session and user. The application is responsible for authorizing the registration route. See [administrative setup](../../README.md#protect-the-oauth-registration-route). Token refresh rechecks storage after acquiring a connection-specific lock. Workers on different hosts sharing a token table need the same shared atomic lock store. [Laravel atomic locks](https://laravel.com/docs/12.x/cache#atomic-locks)

Client Credentials token acquisition and expiry are handled separately from API transport and from the Authorization Code token table. Each factory owns its in-memory entries. A factory subclass can supply a provider configured with another Guzzle client and can intercept API requests through the existing `callConnection()` hook.

## HTTP transport

The [advanced HTTP client](../advanced-http.md) uses the same factory authentication
flow and a bounded transport. It applies the retry policy above physical
dispatch, with token acquisition and renewal outside the retry loop.

File transfers require a separate transport capability. Multipart streams are
bounded while read. Download responses stream into an exclusive local temporary
file, which is published after HTTP and content validation. The existing
transport interface remains compatible with conventional operations.

`HttpTransportInterface::send(RequestInterface $request, TransportOptions $options): ResponseInterface`
operates on PSR-7 messages. The default `GuzzleTransport` accepts an optional
Guzzle client and uses its `send()` method to retain middleware behavior. The
package declares `psr/http-message` for the transport contract and
`guzzlehttp/psr7` for constructing request messages. The
immutable options carry connection and request timeouts, redirect and HTTP
error handling, TLS verification, and whether to bypass proxy settings.
Unspecified options retain the default client's behavior.

Register a trusted replacement in a consumer service provider before the
package factory or manager is resolved.

```php
use CostaMateus\Mautic\Contracts\HttpTransportInterface;

$this->app->singleton(HttpTransportInterface::class, CustomTransport::class);
```

The resolved factory retains its transport. Rebinding the interface does not
update existing instances. Overrides of `callConnection()` still run and can
use their own transport. Typed resources continue to require a real PSR-7
response from those overrides. An explicitly supplied Guzzle client on an
existing Client Credentials token provider retains its `request()` contract.

The replacement must honor the effective options and preserve response status,
headers, and the body stream. Legacy Basic and Authorization Code API calls
inherit Guzzle redirect, proxy, timeout, and HTTP error defaults. Typed calls
return HTTP error responses and disable redirects, with 5-second connection
and 10-second request timeouts. Authorization Code exchanges and renewals keep
those timeouts and disable redirects, while retaining Guzzle error exceptions.
Client Credentials enforces TLS verification and disables redirects. Its
explicit HTTP loopback exception bypasses proxies.

For compatibility with the current callers, use Guzzle-compatible
`ClientException` and `ServerException` for HTTP errors when enabled and
Guzzle transfer exceptions for connection failures and timeouts. Return the PSR
response at any status when HTTP errors are disabled. Keep timeout diagnostics
in the transfer context where supported. A custom implementation can receive
authorization headers and OAuth forms and must treat the message as sensitive.
Avoid logging or attaching it to public diagnostics. Mark request arguments
with `SensitiveParameter` in the implementation as well.

The manager resolves the logical operation before its private authentication
dispatch. This boundary is where future test interception would have to occur
to skip token lookup, renewal, cache mutation, and custom factory calls.

Preserve the facade and generic request behavior when adding interfaces. See the [upgrade instructions](../../README.md#upgrading-oauth-token-storage) for the unreleased migration.
