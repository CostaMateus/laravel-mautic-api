# Technical roadmap

This roadmap covers the Laravel package and the Mautic REST API. The published baseline is v5.0.0. See the [architecture overview](../architecture/overview.md) for released and unreleased behavior and the [testing guide](../testing.md) for verification. Items below are planned unless marked as implemented locally.

## 1. Connection isolation and authentication improvements

Improve multi-instance support by ensuring that each configured Mautic connection maintains independent credentials, authentication state, and token storage. Preserve backward compatibility with existing integrations while improving reliability in multi-tenant environments.

1. **Isolate named OAuth connections. Implemented locally, pending release review.** Scope server URL, credentials, authorization state, access token, and refresh token to the selected connection. Preserve `Mautic::request()` and Basic Authentication without OAuth storage. Use an additive migration and require fresh authorization where the origin of an existing token cannot be confirmed. Verify alternating requests and refreshes across two connections, callback routing after a default-connection change, migration and rollback, and lock behavior. The unreleased implementation has been exercised against two Mautic instances and with Windows and Linux processes sharing an atomic cache store. [Mautic authentication](https://devdocs.mautic.org/en/7.3/rest_api/authentication.html) · [Laravel atomic locks](https://laravel.com/docs/12.x/cache#atomic-locks)
2. **Add Client Credentials. Implemented locally, unreleased.** Obtain and reissue tokens without an interactive session or an OAuth token table. Keep each token bound to its connection and validate expiration, errors, and refresh behavior alongside the existing authentication methods. Confirm support on the Mautic server versions the package will document. [Mautic OAuth grants](https://devdocs.mautic.org/en/7.3/rest_api/authentication.html)
3. **Expose typed resources and a predictable error contract. Implemented locally, unreleased.** Start with contacts and emails over the same connection and authentication context. Keep the generic REST interface and document return types, HTTP errors, transport failures, and invalid responses for new entry points. [Contacts API](https://devdocs.mautic.org/en/7.3/rest_api/contacts.html) · [Emails API](https://devdocs.mautic.org/en/7.3/rest_api/emails.html)

## 2. HTTP transport

The [advanced HTTP client](../advanced-http.md) is integrated and unreleased.

The replaceable PSR-7 transport and its Guzzle adapter are implemented locally
and remain unreleased. They preserve the existing API and OAuth profiles.
See the [transport architecture](../architecture/overview.md#http-transport).

Multipart uploads, bounded streaming downloads and optional ZIP validation are
integrated and unreleased. [Request simulation](../request-fakes.md) is implemented
locally and remains unreleased.

## 3. Laravel integrations

[Eloquent contact synchronization](../eloquent-sync.md) is under local validation.

- **Eloquent synchronization.** Make field mapping, remote deletion, and connection choice opt-in. Dispatch jobs after commit, track remote identities, and verify duplicate prevention, retry behavior, and recovery after partial failure. [Laravel queues and database transactions](https://laravel.com/docs/12.x/queues#jobs-and-database-transactions)
- **Notifications.** Support selecting a connection, Mautic email template, recipient, and personalization tokens. Verify delivery to a test contact and define how missing recipients and API failures are reported. [Laravel notifications](https://laravel.com/docs/12.x/notifications) · [Mautic emails](https://devdocs.mautic.org/en/7.3/rest_api/emails.html)

## 4. Compatibility and quality

Keep the existing regression suite and Composer audit. Expand Linux and Windows checks and exercise both minimum and recent supported dependencies. Adopt static analysis and automated style checks in focused changes. Preserve the current PHP and Laravel support policy and keep PHP 8.6 checks experimental until confirmed. [Laravel support policy](https://laravel.com/docs/13.x/releases#support-policy)

## 5. Incoming events and operations

- **Webhooks and events.** Add opt-in delivery handling scoped to a connection. Verify the signature on the raw request, bound payload sizes, and test duplicate, batched, and partially failed deliveries. Dispatch Laravel events for validated payloads. [Mautic webhooks](https://devdocs.mautic.org/en/5.x/webhooks/getting_started.html)
- **Token cache and diagnostics.** Offer configurable cache storage, expiration, and cross-worker coordination. Keep credentials and contact data out of default logs.
- **Bidirectional synchronization.** Evaluate record identity, field ownership, conflict resolution, and loop prevention before committing to a supported workflow.

## 6. Upgrade and release

Document supported versions, configuration, examples, migration order, and rollback constraints. Verify a clean installation and an upgrade from an existing configuration and token table. Choose the release version based on the verified compatibility impact.

### Publication review

Keep research notes and internal planning artifacts outside the repository. Use package requirements and official technology documentation to describe work in branches, commits, pull requests, issues, and releases. Develop the implementation, documentation, and tests from those requirements and preserve existing licenses, credits, attribution, and copyright notices.

Before publication, inspect untracked and tracked files, the index, local commits, and the complete outgoing diff. Check that publication includes only the intended material. If history contains sensitive material, report it for review before changing history.

### Consumer requirements and compatibility

| Area | Consumer problem and expected benefit | Compatibility and acceptance boundary |
| --- | --- | --- |
| OAuth isolation | Applications integrating multiple instances need credentials, authorization state, and tokens to follow the selected instance. | Preserve both existing authentication modes and generic requests. Verify upgrades with confirmed and unconfirmed legacy tokens. |
| Client Credentials | Scheduled jobs and services need authentication without a browser or token table. | Select the grant explicitly per connection. Verify token reuse, reissuance at expiry, and invalid credentials alongside existing flows. |
| Resources and errors | Generic requests leave endpoint discovery and error handling to consumers. Typed resources and documented errors make integrations easier to validate. | Add opt-in interfaces. Verify connection selection and cover API, transport, and decoding errors without changing legacy return values. |
| HTTP | Applications need structured payloads, bounded downloads, and controlled retries. | Verify form, query, JSON, multipart, timeouts, and downloads. Preserve the existing form-based request contract. |
| Eloquent and queues | Applications need to synchronize selected fields after a transaction commits and recover from failed jobs. | Enable synchronization explicitly per model. Verify mapping, rollback, duplicate delivery, and remote deletion policy. |
| Notifications | Applications need to send Mautic templates through Laravel's notification system. | Add an opt-in channel. Verify connection, recipient, template, personalization parameters, and error reporting. |
| Webhooks | Applications need to react to incoming Mautic events reliably. | Require explicit endpoint setup. Verify signature checks, bounded payloads, batch handling, and replay behavior. |
| Tests, static analysis, and compatibility | Consumers need evidence that supported versions and public contracts remain compatible. | Preserve the regression suite and dependency ranges. Verify the compatibility matrix and keep PHP 8.6 experimental pending support evidence. |
