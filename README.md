# Mautic API for Laravel
Free and Open Source Marketing Automation API

## Requirements
* PHP ^8.2 with cURL support
* Laravel ^12.0 or ^13.0 (Laravel 13 requires PHP ^8.3)
* Mautic API Library ^4.0, Guzzle ^7.17 and Graham Campbell Manager ^5.3

Version **5.0.0** renames the public namespace to `CostaMateus\Mautic`.
Laravel, PHP and Mautic SDK requirements remain the same as version 4.
PHP 8.2–8.5 are covered by the compatibility matrix, subject to Laravel's own PHP requirements.
PHP 8.6 checks are experimental until Laravel officially lists support for it.
See [CHANGELOG.md](CHANGELOG.md) for the compatibility investigation, upgrade notes and validation limits.
See the [technical roadmap](docs/roadmap/technical-roadmap.md) for planned package changes and acceptance criteria.
See [request fakes](docs/request-fakes.md) for the unreleased Laravel testing API.
See [Eloquent contact synchronization](docs/eloquent-sync.md) for the opt-in integration under local validation.
See [Laravel Notifications](docs/notifications.md) for the opt-in Mautic notification channel.
See [incoming webhooks and shared Client Credentials caching](docs/webhooks.md) for the opt-in integrations.

## Upgrading from 4.x to 5.x

While version 4 and the old namespace references are still installed, drain any
jobs serialized with old class names and clear the application caches:

```sh
php artisan optimize:clear
```

Replace `Triibo\Mautic` with `CostaMateus\Mautic` in application imports,
manual provider registrations, fully qualified class names, extended package
classes and references in configuration or serialized jobs. No aliases for the
old namespace are provided.

```php
use CostaMateus\Mautic\Facades\Mautic;
```

The Composer package name remains `costamateus/laravel-mautic-api`:

```sh
composer require costamateus/laravel-mautic-api:^5.0
php artisan optimize:clear
```

Update any old manual provider entry before running Composer, because Laravel's
Composer scripts may boot the application. Applications using package discovery
do not need manual provider registration. Restart long-running workers after
upgrading; jobs serialized with old class names must be drained before upgrading
or explicitly migrated. Existing Mautic configuration, credentials, tokens and
database schema are unchanged; no migration needs to be republished or rerun.

## Previous releases

### v 2.0.7
* Laravel ^8.0
* PHP ^7.3 or newer

### v 3.0.1
* Laravel ^9.0
* PHP ^8.0.2 or newer

### v 3.0.2
* Laravel ^10.0
* PHP ^8.1 or newer

### v 3.0.3
* Laravel ^11.0
* PHP ^8.2 or newer

### v 3.0.4
* Laravel ^12.0
* PHP ^8.2 or newer

## Mautic Setup
The API must be enabled in Mautic.

Within Mautic, go to the Configuration page (located in the Settings menu) and under API Settings enable Mautic's API. You can also choose which OAuth2 protocol to use here.

After saving the configuration, go to the API Credentials page (located in the Settings menu) and create a new client. Enter the `callback/redirect` URI ( must be `https://your-app.com/mautic/application/register`) that the request will be sent from. Click Apply then copy the `Client ID` and `Client Secret` to the application that will be using the API.

## Installation
First, you'll need to require the package with Composer:
```sh
composer require costamateus/laravel-mautic-api
```
Laravel automatically discovers the service provider and facade. If package discovery is disabled,
register `CostaMateus\Mautic\MauticServiceProvider::class` in `bootstrap/providers.php`.
Finally, from the command line run `php artisan vendor:publish --provider="CostaMateus\Mautic\MauticServiceProvider"` to publish the default configuration file.
This publishes `config/mautic.php` and the consumer migration. The model is autoloaded from the package.

Then, run `php artisan migrate` migration command to create consumer table in your database.

## Configuration
You need to add your `client id`, `client secret` and  `callback url` for OAuth2 or `username` and `password` for BasicAuth in `config/mautic.php`.
Or put it in your `.env` file.
```
## OAuth2
MAUTIC_BASE_URL="https://your-mautic.com"
MAUTIC_PUBLIC_KEY="publicKey"
MAUTIC_SECRET_KEY="secretKey"
MAUTIC_CALLBACK="https://your-app.com/mautic/application/register"
## or BasicAuth
MAUTIC_BASE_URL="https://your-mautic.com"
MAUTIC_USERNAME="username"
MAUTIC_PASSWORD="password"
```

## Authorization
The package supports Basic Authentication and the OAuth2 Authorization Code and Client Credentials grants.
For OAuth2 you need to create a `OAuth2` client in order to use the api.
For BasicAuth, set `"default" => "basic"` in `config/mautic.php`; no OAuth registration or token table is needed.
The existing `MAUTIC_AUTH_VERSION` setting does not select the default connection.

### OAuth2 Client Credentials

Use Client Credentials for server-to-server jobs, Artisan commands, and workers.
In Mautic, enable the API and create dedicated OAuth2 API credentials with an
administrator account that can enable this grant. Verify the effective role
and permissions of the client on that Mautic instance. Treat the credentials
as service credentials. The integration was tested against an official Mautic 7.3
development snapshot. [Mautic authentication](https://devdocs.mautic.org/en/7.3/rest_api/authentication.html)

| Authentication | Typical use | Setup and storage |
| --- | --- | --- |
| Basic Authentication | An existing integration using a Mautic username and password | Enable Basic Authentication in Mautic. No OAuth storage. |
| OAuth2 Authorization Code | An integration that needs interactive authorization | Register the callback, complete browser authorization, and migrate the OAuth token table. |
| OAuth2 Client Credentials | Background and service-to-service integrations | Enable the grant on the Mautic client. Tokens live in the factory's process memory. No callback, browser, session, refresh token, or token table. |

The published `config/mautic.php` provides a `service` example. Set
`MAUTIC_SERVICE_BASE_URL`, `MAUTIC_SERVICE_PUBLIC_KEY`, and
`MAUTIC_SERVICE_SECRET_KEY` in the application environment. For configurations
published by an earlier version, add the connection yourself.

```php
// Add to the connections array in config/mautic.php.
'service' => [
    'version' => 'OAuth2',
    'grant_type' => 'client_credentials',
    'baseUrl' => env('MAUTIC_SERVICE_BASE_URL'),
    'clientKey' => env('MAUTIC_SERVICE_PUBLIC_KEY'),
    'clientSecret' => env('MAUTIC_SERVICE_SECRET_KEY'),
],
```

Keep the existing `main` connection for Authorization Code. Its `grant_type`
defaults to `authorization_code` when omitted. Add another service entry with
distinct environment settings to connect to a second instance. Each connection
chooses its grant independently. With just one service connection, set
`'default' => 'service'` in the package configuration. Use HTTPS for the
Mautic URL and rebuild the Laravel configuration cache after changing
credentials. Restart long-running workers so they load the updated config.

```php
use CostaMateus\Mautic\Facades\Mautic;

$contacts = Mautic::requestOn('service', 'GET', 'contacts');
$defaultContacts = Mautic::request('GET', 'contacts');
```

For example, register an Artisan command in `routes/console.php`. Inside a job's
`handle()` method, use the same facade call so the worker obtains its own token.

```php
use CostaMateus\Mautic\Facades\Mautic;
use Illuminate\Support\Facades\Artisan;

Artisan::command('mautic:contacts-count', function (): int {
    $result = Mautic::requestOn('service', 'GET', 'contacts');
    if (!is_array($result)) {
        return 1;
    }

    $this->info((string) ($result['total'] ?? count($result['contacts'] ?? [])));

    return 0;
});
```

Client Credentials requires HTTPS by default for token issuance and API
requests. Certificate verification stays enabled. Both requests refuse
redirects, including redirects to another HTTPS origin. Use a trusted local
certificate for development when possible.

For a development or test connection that must use HTTP, set
`'allow_insecure_http' => true` on that connection and use a literal loopback
base URL such as `http://127.0.0.1:8080` or `http://[::1]:8080`. Requests to
these HTTP endpoints bypass configured proxies. Plain HTTP exposes
credentials and tokens to local interception and does not satisfy OAuth's
TLS requirements. This exception is disabled by default, applies only to the
configured connection, and is independent of Laravel's environment name.
Basic Authentication and Authorization Code retain their existing transport
behavior.

Tokens are reused in the same factory instance until shortly before expiry.
The next request obtains a new token using Client Credentials. Independent
processes issue their own tokens. A changed URL, client ID, or secret replaces
the cached entry when the configuration is used again. Token acquisition
errors raise a sanitized `MauticException`. API requests preserve the integer
HTTP client-error result. A 401 discards the rejected token for the next
invocation. A 403 preserves the cached token. Requests are never replayed
automatically. The browser registration route is unnecessary for these
connections. Use `request()` or `requestOn()` for them. The legacy
`connection()` and factory `make()` APIs are for existing authentication flows.


## Registering Application
For OAuth2, visit this URL once in a browser to authorize the application. The OAuth handshake uses a native PHP session;
the browser must retain its session cookie across the redirect. BasicAuth does not use this route.
```url
https://your-app.com/mautic/application/register
```

To register a named OAuth connection, open
`/mautic/application/register?connection=your_connection`. Use the callback URL
registered for that connection. The browser session binds the callback to the
connection that started registration.

### Protect the OAuth registration route

The package automatically registers one unnamed `GET|HEAD` route at
`/mautic/application/register`. It has no package-level authentication or
authorization middleware by default. Anyone who can reach an unprotected
route can start registration and, if they can authorize the configured client
at Mautic, affect which credentials the application uses for that connection.

Apply the Laravel `web`, `auth`, and authorization middleware to both the
initial request and the callback. They share the same route. The following
method belongs in the consuming application's `AppServiceProvider`. The
example reads the operator's email from deployment configuration.

```php
public function boot(): void
{
    \Illuminate\Support\Facades\Gate::define(
        'manage-mautic',
        static fn (\Illuminate\Contracts\Auth\Authenticatable $user): bool =>
            $user->email === config('services.mautic.operator_email')
    );

    $this->app->booted(function (): void {
        if ($this->app->routesAreCached()) {
            return;
        }

        foreach ($this->app['router']->getRoutes() as $route) {
            if ($route->uri() === 'mautic/application/register'
                && $route->getControllerClass() === \CostaMateus\Mautic\Http\Controllers\MauticController::class) {
                $route->middleware(['web', 'auth', 'can:manage-mautic']);
            }
        }
    });
}
```

In `config/services.php`, add `'mautic' => ['operator_email' => env('MAUTIC_OPERATOR_EMAIL')]`
and set `MAUTIC_OPERATOR_EMAIL` in the application's environment. This is
consumer configuration. Use your application's existing Gate or policy when
available. Rebuild configuration and route caches after deploying changes:

```sh
php artisan config:cache
php artisan route:cache
php artisan route:list -vv --path=mautic
```

The cached route retains its middleware. Keep access to the cached
configuration file restricted because it contains resolved connection
credentials. Keep authorization query strings, cookies, and token exchange
payloads out of application and proxy logs. Use HTTPS, retain the PHP session
across the Mautic redirect,
and configure native PHP session storage or affinity consistently when
multiple application servers handle registration. With the `web` middleware,
the callback also checks the Laravel session and authenticated identity that
started registration. Start registration again after switching users,
regenerating the session, or letting the ten-minute state expire. Starting
registration again for the same connection replaces its previous pending state
in that browser session.

### Configure named connections

Copy the existing `main` entry under `connections` in `config/mautic.php`
to add an OAuth connection. Give it a separate base URL, client ID, secret, and
registered callback as appropriate. Keep credentials in the application
environment and read them from configuration files. Set `default` to the
connection name used by `Mautic::request()`. For a single call, use
`Mautic::requestOn('secondary', 'GET', 'contacts')` without changing the
default. The OAuth access and refresh tokens are stored by connection and
renewed when the access token expires.



## Upgrading from v5 to the upcoming v6 (unreleased)

### Factory overrides

In v5, `Mautic::request()` sent API requests through
`MauticFactory::callMautic($method, $endpoints, $body, $token)`. When an OAuth
access token expired and a refresh token was available, the manager called
`MauticFactory::refreshToken(string $refreshToken)`. Both hooks relied on
implicit configuration.

The upcoming v6 keeps both public methods available for direct callers.
`callMautic()` uses the default connection. Direct calls to `refreshToken()`
use the current default OAuth connection and require the supplied refresh token
to match its latest scoped record. `request()` and `requestOn()` now use these
connection-aware hooks instead:

| Override | When the manager calls it |
| --- | --- |
| `callConnection(array $config, $method, $endpoint, $body, $token)` | To send the API request. For Basic Authentication, `$token` is `null`. |
| `renew(array $config): MauticConsumer\|array\|null` | When the selected connection has an expired OAuth token. The base implementation locks that connection, rechecks its latest token, and refreshes only if needed. It returns a token record, a decoded upstream error array, or `null`. Operational failures can throw. |

Move custom transport or renewal instrumentation to the new hooks. Use the
provided configuration, including `$config['name']`, throughout. Delegate
renewal to the parent method to retain connection-specific locking, token
selection, and persistence. Never log credentials, tokens, or full connection
configuration.

**Before (v5)**

```php
class CustomMauticFactory extends \CostaMateus\Mautic\Factories\MauticFactory
{
    public function callMautic($method, $endpoints, $body, $token)
    {
        logger()->debug('Sending a Mautic API request.');

        return parent::callMautic($method, $endpoints, $body, $token);
    }

    public function refreshToken(string $refreshToken)
    {
        logger()->debug('Checking Mautic token renewal.');

        return parent::refreshToken($refreshToken);
    }
}
```

**After (upcoming v6)**

```php
class CustomMauticFactory extends \CostaMateus\Mautic\Factories\MauticFactory
{
    public function callConnection(array $config, $method, $endpoint, $body, $token)
    {
        logger()->debug('Sending a Mautic API request.', ['connection' => $config['name']]);

        return parent::callConnection($config, $method, $endpoint, $body, $token);
    }

    public function renew(array $config): \CostaMateus\Mautic\Models\MauticConsumer|array|null
    {
        logger()->debug('Checking Mautic token renewal.', ['connection' => $config['name']]);

        return parent::renew($config);
    }
}
```

Keep binding the custom factory to `mautic.factory` before the manager is
resolved. Update overrides or mocks of the legacy hooks if they are intended
to intercept manager calls.

The facade and the signature of `Mautic::request()` remain unchanged. It uses
the default connection and continues returning decoded responses or the HTTP
status code for HTTP client errors. `Mautic::requestOn()` selects a connection
for one request. Basic Authentication still works without an OAuth token table.

### Upgrading OAuth token storage

Back up the consumer table and configuration. Pause requests and workers using
OAuth, install the updated package, and publish the missing migration. Do not
overwrite your published configuration.

```sh
php artisan vendor:publish --provider="CostaMateus\Mautic\MauticServiceProvider"
php artisan migrate
```

Run migrations before restarting the updated workers. Existing rows are
preserved, and rows without a verified connection require a new browser
authorization. When you can independently confirm the origin of a specific
legacy row, associate it using your application's administrative console:

```php
app(\CostaMateus\Mautic\Factories\MauticFactory::class)
    ->associateLegacyToken($verifiedTokenId, 'your_connection');
```

For workers on multiple hosts sharing the token table, set
`mautic.token_lock_store` to the same shared cache store with atomic locks.
The default `file` store coordinates workers using the same local cache path.
Workers sharing a token table across hosts must share the atomic lock backend
and its cache prefix. For a Laravel database store, set `token_lock_store` to
`database` and provision Laravel's cache and cache-lock tables in a database
reachable by every worker. Locks are scoped by connection name, base URL,
and OAuth client ID. A worker waits up to 15 seconds and holds a 60-second
lease. Separate file stores, databases, or prefixes can allow duplicate
refreshes and waste rotating refresh tokens.

Rolling back the new migration retains token payloads but removes connection
associations. A refresh token rotated at Mautic cannot be restored by rolling
back the schema or a backup. Reauthorize if a token is no longer valid or its
origin cannot be verified. Basic Authentication works without the token table.

# Usage

See [Typed Contacts and Emails](docs/typed-resources.md) for the connection-bound resource API, responses, and exceptions.

See the [advanced HTTP client](docs/advanced-http.md) for generic responses, limits, and opt-in retries.
The same guide covers [multipart uploads and streaming downloads](docs/advanced-http.md#file-transfers).
Add Mautic Facade in your controller.
```php
use CostaMateus\Mautic\Facades\Mautic;
```

`Mautic::request()` uses the configured default connection. To select a
connection for just one request, use `Mautic::requestOn('your_connection', 'GET', 'contacts')`.

#### Send a request to mautic ( Example )
Create a new contact in mautic.
```php
$params = array(
    'firstname' => 'Mateus',
    'lastname'  => 'Costa',
    'email'     => 'mateus@costamateus.com.br'
);

Mautic::request('POST','contacts/new',$params);
```
Get List of all contacts
```php
Mautic::request('GET','contacts');
```
Get a unique contact
```php
Mautic::request('GET','contacts/1');
//where 1 is unique id for a contact.
```

Delete a contact
```php
Mautic::request('Delete','contacts/1/delete');
```
##### And many more endpoints support by mautic.
### List of Endpoints supported by Mautic.

#### Assets
```json
[
    "assets",
    "assets/new",
    "assets/{asset_id}",
    "assets/{asset_id}/edit",
    "assets/{asset_id}/delete"
]
```

#### Campaigns
```json
[
    "campaigns",
    "campaigns/new",
    "campaigns/{campaign_id}",
    "campaigns/{campaign_id}/contacts",
    "campaigns/clone/{campaign_id}",
    "campaigns/{campaign_id}/edit",
    "campaigns/{campaign_id}/delete",
    "campaigns/{campaign_id}/contact/{contact_id}/add",
    "campaigns/{campaign_id}/contact/{contact_id}/remove"
]
```

#### Categories
```json
[
    "categories",
    "categories/new",
    "categories/{category_id}",
    "categories/{category_id}/edit",
    "categories/{category_id}/delete"
]
```

#### Companies
```json
[
    "companies",
    "companies/new",
    "companies/{company_id}",
    "companies/{company_id}/edit",
    "companies/{company_id}/delete",
    "companies/{company_id}/contact/{contact_id}/add",
    "companies/{company_id}/contact/{contact_id}/remove"
]
```

#### Contacts
```json
[
    "contacts",
    "contacts/batch/new",
    "contacts/batch/edit",
    "contacts/batch/delete",
    "contacts/new",
    "contacts/{contact_id}",
    "contacts/{contact_id}/edit",
    "contacts/{contact_id}/delete",
    "contacts/{contact_id}/dnc/{channel}/add",
    "contacts/{contact_id}/dnc/{channel}/remove",
    "contacts/{contact_id}/utm/add",
    "contacts/{contact_id}/utm/{utm_id}/remove",
    "contacts/{contact_id}/points/plus/{points}",
    "contacts/{contact_id}/points/minus/{points}",
    "contacts/list/owners",
    "contacts/list/fields",
    "contacts/{contact_id}/notes",
    "contacts/{contact_id}/segments",
    "contacts/{contact_id}/campaigns",
    "contacts/{contact_id}/events",
    "contacts/{contact_id}/activity",
    "contacts/activity",
    "contacts/{contact_id}/companies",
    "contacts/{contact_id}/devices"
]
```

#### Data
```json
[
    "data",
    "data/{type}",
    "data/emails.in.time",
    "data/sent.email.to.contacts",
    "data/most.hit.email.redirects"
]
```

#### Dynamic Content
```json
[
    "dynamiccontents",
    "dynamiccontents/new",
    "dynamiccontents/{dynamiccontent_id}",
    "dynamiccontents/{dynamiccontent_id}/edit",
    "dynamiccontents/{dynamiccontent_id}/delete"
]
```

#### Emails
```json
[
    "emails",
    "emails/new",
    "emails/{email_id}",
    "emails/{email_id}/edit",
    "emails/{email_id}/delete",
    "emails/{email_id}/send",
    "emails/reply/{tracking_hash}"
]
```

#### Fields
```json
[
    "fields/company",
    "fields/company/new",
    "fields/company/{company_id}",
    "fields/company/{company_id}/edit",
    "fields/company/{company_id}/delete",
    "fields/contact",
    "fields/contact/new",
    "fields/contact/{contact_id}",
    "fields/contact/{contact_id}/edit",
    "fields/contact/{contact_id}/delete"
]
```

#### Files
```json
[
    "files/images",
    "files/{dir}/new",
    "files/{dir}/{file}/delete"
]
```

#### Forms
```json
[
    "forms",
    "forms/new",
    "forms/{form_id}",
    "forms/{form_id}/edit",
    "forms/{form_id}/delete",
    "forms/{form_id}/fields/delete",
    "forms/{form_id}/actions/delete",
    "forms/{form_id}/submissions",
    "forms/{form_id}/submissions/contact/{contact_id}",
    "forms/{form_id}/submissions/{submission_id}"
]
```

#### Marketing Messages
```json
[
    "messages",
    "messages/new",
    "messages/{message_id}",
    "messages/{message_id}/edit",
    "messages/{message_id}/delete"
]
```

#### Notes
```json
[
    "notes",
    "notes/new",
    "notes/{note_id}",
    "notes/{note_id}/edit",
    "notes/{note_id}/delete"
]
```

#### Notifications
```json
[
    "notifications",
    "notifications/new",
    "notifications/{notification_id}",
    "notifications/{notification_id}/edit",
    "notifications/{notification_id}/delete"
]
```

#### Pages
```json
[
    "pages",
    "pages/new",
    "pages/{page_id}",
    "pages/{page_id}/edit",
    "pages/{page_id}/delete"
]
```

#### Points Actions
```json
[
    "points",
    "points/new",
    "points/{point_id}",
    "points/{point_id}/edit",
    "points/{point_id}/delete",
    "points/actions/types",
    "points/triggers",
    "points/triggers/new",
    "points/triggers/{point_id}",
    "points/triggers/{point_id}/edit",
    "points/triggers/{point_id}/delete",
    "points/triggers/{point_id}/events/delete",
    "points/triggers/events/types"
]
```

#### Reports
```json
[
    "reports",
    "reports/{report_id}"
]
```

#### Roles
```json
[
    "roles",
    "roles/new",
    "roles/{role_id}",
    "roles/{role_id}/edit",
    "roles/{role_id}/delete"
]
```

#### Segments
```json
[
    "segments",
    "segments/new",
    "segments/{segment_id}",
    "segments/{segment_id}/edit",
    "segments/{segment_id}/delete",
    "segments/{segment_id}/contact/{contact_id}/add",
    "segments/{segment_id}/contact/{contact_id}/remove"
]
```

#### Text messages
```json
[
    "smses",
    "smses/new",
    "smses/{sms_id}",
    "smses/{sms_id}/edit",
    "smses/{sms_id}/delete",
    "smses/{sms_id}/contact/{contact_id}/send"
]
```

#### Stages
```json
[
    "stages",
    "stages/new",
    "stages/{stage_id}",
    "stages/{stage_id}/edit",
    "stages/{stage_id}/delete",
    "stages/{stage_id}/contact/{contact_id}/add",
    "stages/{stage_id}/contact/{contact_id}/remove"
]
```

#### Stats
```json
[
    "stats",
    "stats/{table}"
]
```

#### Tags
```json
[
    "tags",
    "tags/new",
    "tags/{tag_id}",
    "tags/{tag_id}/edit",
    "tags/{tag_id}/delete"
]
```

#### Themes
```json
[
    "themes",
    "themes/new",
    "themes/{theme_name}",
    "themes/{theme_name}/delete"
]
```

#### Tweets
```json
[
    "tweets",
    "tweets/new",
    "tweets/{tweet_id}",
    "tweets/{tweet_id}/edit",
    "tweets/{tweet_id}/delete"
]
```

#### Users
```json
[
    "users",
    "users/new",
    "users/{user_id}",
    "users/{user_id}/edit",
    "users/{user_id}/delete",
    "users/self",
    "users/{user_id}/permissioncheck"
]
```

#### Webhooks
```json
[
    "hooks",
    "hooks/new",
    "hooks/{hook_id}",
    "hooks/{hook_id}/edit",
    "hooks/{hook_id}/delete",
    "hooks/triggers"
]
```

Please refer to [Documentation](https://developer.mautic.org).
for all customizable parameters.

## Development

BracketSmith formats spacing in PHP arrays under `src/` and `tests/`.

- `composer format` applies the configured array formatting.
- `composer format:preview` lists files that would change without writing files or failing on formatting differences.
- `composer format:check` validates spacing without writing files. CI requires it to pass. Run `composer format` to fix any reported differences.

Apply this formatting to new PHP code. If Laravel Pint is introduced, review its array spacing rules for conflicts before enabling it.

```sh
composer update --no-plugins
composer test
composer audit
```

The compatibility check uses an in-memory SQLite database and a local HTTP server.
It requires `pdo_sqlite`, `proc_open` and an available loopback port, and never contacts a real Mautic server.

## Optional observability

The package provides an opt-in, sanitized observation interface and connection catalog. See [Observability](docs/observability.md) for configuration, event schemas, observer registration and delivery limitations.
