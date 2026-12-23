# Architecture overview

The service provider registers the facade, connection manager, factory, and OAuth registration route. The manager resolves Laravel configuration. The factory sends requests to the Mautic REST API and coordinates OAuth token exchange and persistence. [Laravel package development](https://laravel.com/docs/12.x/packages) · [Mautic authentication](https://devdocs.mautic.org/en/7.3/rest_api/authentication.html)

| Status | Behavior |
| --- | --- |
| Published in v5.0.0 | `Mautic::request()` uses the default connection, sends form parameters, and returns a decoded response or the status code for HTTP client errors. Basic Authentication works without OAuth storage. Authorization Code persists access and refresh tokens in the database. |
| Implemented locally, unreleased | `Mautic::requestOn()` selects a named connection for one call. OAuth registration, callback, token lookup, and refresh use the connection identity. The additive migration leaves legacy rows unassigned until their origins are confirmed. |
| Implemented locally, unreleased | Explicit Client Credentials connections acquire and reuse bearer tokens in memory, using the same API transport hook. |
| Implemented locally, unreleased | Typed Contacts and Emails share existing authentication and HTTP transport while retaining actual response status. |
| Planned | A replaceable transport, and optional Laravel integrations. See the [roadmap](../roadmap/technical-roadmap.md). |

The connection identity combines the configured name, base URL, and OAuth client identifier. The native PHP session binds authorization to that identity. When the route uses Laravel session middleware, the callback also checks the initiating Laravel session and user. The application is responsible for authorizing the registration route. See [administrative setup](../../README.md#protect-the-oauth-registration-route). Token refresh rechecks storage after acquiring a connection-specific lock. Workers on different hosts sharing a token table need the same shared atomic lock store. [Laravel atomic locks](https://laravel.com/docs/12.x/cache#atomic-locks)

Client Credentials token acquisition and expiry are handled separately from API transport and from the Authorization Code token table. Each factory owns its in-memory entries. A factory subclass can supply a provider configured with another Guzzle client and can intercept API requests through the existing `callConnection()` hook.

Preserve the facade and generic request behavior when adding interfaces. See the [upgrade instructions](../../README.md#upgrading-oauth-token-storage) for the unreleased migration.
