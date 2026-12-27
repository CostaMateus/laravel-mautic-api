# Testing and compatibility

Consumer tests can use the unreleased [request fakes](request-fakes.md) API for
managed Mautic requests without credentials or network access.

Install dependencies with Composer and run the regression suite.

```sh
composer install
composer validate --strict
composer test
composer analyse
composer analyse -- --level=5
```

The advanced HTTP checks exercise a loopback server for request encoding, timeouts,
and bounded plain, chunked and gzip responses. Retry scheduling uses a controlled
transport, clock and sleeper so those checks do not rely on long network delays.

The [compatibility script](../tests/compatibility.php) uses SQLite and an HTTP server on loopback. Enable cURL, mbstring, and PDO SQLite for local runs. The suite checks provider bindings and routing, request and return contracts, Basic Authentication without a token table, and OAuth authorization and refresh. The unreleased connection changes add checks for alternating named connections, legacy data, and migration rollback.

PHPStan analyses all of `src/` at level 3. The level 5 report is informational. Identifier-specific exceptions require a justification for the affected Laravel or package extension point.

The [workflow](../.github/workflows/php.yml) pairs PHP 8.2–8.5 with supported Laravel 12 and 13 versions on Linux. Windows covers PHP 8.2 with Laravel 12 and PHP 8.5 with Laravel 13. Linux also checks minimum dependencies on PHP 8.2 with Laravel 12 and PHP 8.3 with Laravel 13 using `composer update --prefer-lowest --prefer-stable`. The minimum jobs record the selected versions with `composer show --locked`. Composer's security policy still applies, so the selected versions can be newer than the declared lower bounds.

Laravel 13 requires PHP 8.3 or newer within this matrix. PHP 8.6 jobs are experimental. The compatibility script reports known upstream PHP 8.6
diagnostics emitted by Laravel 12 (native deprecations for container
`spl_object_hash()` and string helpers `mb_split()`, and an `E_WARNING` for
the array session handler's missing future PHP 9 methods `create_sid()` and
`validateId()`)
without aborting the suite, and prints occurrence counts. Other reported
warnings and deprecations still fail; exceptions are limited to the
corresponding framework files, severities, exact messages and PHP/Laravel
version pair. Remove it when the upstream issue is
resolved. A successful experimental run is not a declaration of official support. Run Composer Audit against the resolved dependencies in CI. [Laravel support policy](https://laravel.com/docs/13.x/releases#support-policy)

The local suite uses controlled HTTP fixtures. Before documenting Mautic server compatibility, record the server versions, authentication flows, and endpoints exercised against a test instance. Verify shared locking across hosts separately when they share a token table. [Mautic authentication](https://devdocs.mautic.org/en/7.3/rest_api/authentication.html)


For an application exposing the registration route, exercise the start and
callback over HTTP with fresh PHP processes in four configurations: neither
cache, configuration cache, route cache, and both. Verify that
`route:list -vv --path=mautic` shows one registration route with the intended
middleware after each rebuild. A successful cache build alone does not
verify the route's access controls. Test with the application's actual
authentication, sessions, and authorization policy.
Client Credentials coverage checks grant selection, per-connection token reuse, deterministic expiry, credential changes, and sanitized endpoint failures. The loopback fixture also verifies Basic Authentication remains independent and that Client Credentials works without an OAuth table or a usable database connection.

The typed resource fixtures cover the 13 operation mappings, response normalization, connection identity, pagination, HTTP error classification, and functional send failures. Verify real delivery behavior only in a laboratory with an isolated mail transport.
