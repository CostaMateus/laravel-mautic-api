<?php

// One file doubles as a local HTTP server; no Mautic credentials or external calls.
if (PHP_SAPI === 'cli-server') {
    header('Content-Type: application/json');
    if ($_SERVER[ 'REQUEST_URI' ] === '/secondary/oauth/v2/token') {
        $input = $_POST ?: json_decode(file_get_contents('php://input'), true);
        if (($input[ 'client_id' ] ?? '') !== 'second-key' || ($input[ 'client_secret' ] ?? '') !== 'second-secret'
            || ($input[ 'redirect_uri' ] ?? '') !== 'http://localhost/mautic/application/register'
            || (($input[ 'grant_type' ] ?? '') === 'refresh_token' && ($input[ 'refresh_token' ] ?? '') !== 'second-refresh')
            || (($input[ 'grant_type' ] ?? '') === 'authorization_code' && ($input[ 'code' ] ?? '') !== 'second-code')) {
            http_response_code(401);
            echo '{"error":"invalid_client"}';
        } else {
            echo '{"access_token":"second-renewed","refresh_token":"second-next","token_type":"bearer","expires_in":3600}';
        }
    } elseif ($_SERVER[ 'REQUEST_URI' ] === '/secondary/api/contacts') {
        echo json_encode([ 'instance' => 'secondary', 'authorization' => $_SERVER[ 'HTTP_AUTHORIZATION' ] ?? null ]);
    } elseif ($_SERVER[ 'REQUEST_URI' ] === '/oauth/v2/token') {
        $input = $_POST ?: json_decode(file_get_contents('php://input'), true);
        if (($input[ 'client_id' ] ?? '') !== 'key' || ($input[ 'client_secret' ] ?? '') !== 'secret') {
            http_response_code(401);
            echo '{"error":"invalid_client"}';
        } elseif (($input[ 'grant_type' ] ?? '') === 'refresh_token'
            && !in_array($input[ 'refresh_token' ] ?? '', [ 'refresh', 'first-refresh' ], true)) {
            http_response_code(400);
            echo '{"error":"invalid_grant"}';
        } else {
            echo '{"access_token":"renewed","refresh_token":"next-refresh","token_type":"bearer","expires_in":3600}';
        }
    } elseif ($_SERVER[ 'REQUEST_URI' ] === '/api/missing') {
        http_response_code(404);
        echo '{}';
    } else {
        echo json_encode([ 'authorization' => $_SERVER[ 'HTTP_AUTHORIZATION' ] ?? null, 'body' => $_POST ]);
    }
    return;
}

$root = getenv('MAUTIC_TEST_ROOT') ?: dirname(__DIR__);
$loader = require getenv('MAUTIC_TEST_AUTOLOAD') ?: __DIR__.'/../vendor/autoload.php';
$loader->addPsr4('CostaMateus\\Mautic\\', $root.'/src', true);

use Illuminate\Config\Repository;
use Illuminate\Cache\CacheServiceProvider;
use Illuminate\Database\DatabaseServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Schema;
use CostaMateus\Mautic\Factories\MauticFactory;
use CostaMateus\Mautic\Mautic;
use CostaMateus\Mautic\MauticServiceProvider;
use CostaMateus\Mautic\Models\MauticConsumer;

error_reporting(E_ALL);
set_error_handler(static function ($severity, $message, $file, $line) {
    if (error_reporting() & $severity) {
        throw new ErrorException($message, 0, $severity, $file, $line);
    }
});

function check($condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function registration(Application $app, string $uri)
{
    $request = Request::create($uri);
    $app->instance('request', $request);

    return $app[ 'router' ]->dispatch($request);
}

$socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
check($socket !== false, $error);
$address = stream_socket_get_name($socket, false);
fclose($socket);
$process = proc_open([ PHP_BINARY, '-S', $address, __FILE__ ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes);
check(is_resource($process), 'Cannot start local HTTP server');
$cachePath = sys_get_temp_dir().'/mautic-test-'.bin2hex(random_bytes(16));
try {
    $ready = false;
    for ($i = 0; $i < 100; $i++) {
        $probe = @stream_socket_client('tcp://'.$address, $errno, $error, 0.1);
        if ($probe) {
            fclose($probe);
            $ready = true;
            break;
        }
        usleep(50000);
    }
    check($ready, 'Local HTTP server did not start');

    $app = new Application($root);
    $app->instance('config', new Repository([
        'database' => [ 'default' => 'sqlite', 'connections' => [ 'sqlite' => [ 'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '' ] ] ],
        'cache' => [ 'stores' => [ 'file' => [ 'driver' => 'file', 'path' => $cachePath ] ] ],
    ]));
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($app);
    $app->instance('files', new Filesystem());
    $app->register(DatabaseServiceProvider::class);
    $app->register(CacheServiceProvider::class);
    $app->boot();

    $tests = [];
    $tests[ 'provider boots without application facade aliases and merges defaults' ] = static function () use ($app) {
        $app->register(MauticServiceProvider::class);
        check(config('mautic.default') === 'main', 'Missing package configuration defaults');
        check($app->make('mautic') instanceof Mautic, 'Manager binding failed');
        check($app->make(Mautic::class) === $app->make('mautic'), 'Manager class alias failed');
        check($app->make(MauticFactory::class) === $app->make('mautic.factory'), 'Factory class alias failed');
    };
    $tests[ 'provider leaves route registration to the framework when routes are cached' ] = static function () use ($root, $app) {
        $cachedApp = new Application($root);
        $cachedApp->instance('config', new Repository());
        $cachedApp->instance('files', new Filesystem());
        $cache = $cachedApp->getCachedRoutesPath();
        check(!is_file($cache), 'The fixture route cache already exists');
        if (!is_dir(dirname($cache))) {
            mkdir(dirname($cache), 0777, true);
        }
        file_put_contents($cache, '<?php');
        try {
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($cachedApp);
            $cachedApp->register(MauticServiceProvider::class);
            check(count($cachedApp[ 'router' ]->getRoutes()) === 0, 'Provider registered routes before the framework loaded its cache');
        } finally {
            unlink($cache);
            Application::setInstance($app);
            Facade::clearResolvedInstance('router');
            Facade::setFacadeApplication($app);
        }
    };
    $tests[ 'published migration runs without a global Schema alias' ] = static function () use ($root) {
        require_once $root.'/src/migrations/0000_00_00_000000_mautic_api_consumer_key.php';
        (new MauticApiConsumerKey())->up();
        check(Schema::hasTable('mautic_consumer'), 'Migration did not create token table');
        $legacy = MauticConsumer::create([ 'access_token' => 'legacy', 'refresh_token' => 'legacy-refresh', 'token_type' => 'bearer', 'expires' => time() + 3600 ]);
        $migration = require $root.'/src/migrations/2026_12_22_000001_scope_mautic_consumer_tokens.php';
        $migration->up();
        check($legacy->fresh()->connection === null && $legacy->fresh()->access_token === 'legacy', 'Migration changed an unverified token');
    };
    $tests[ 'controller loads independently of the host application controller' ] = static function () {
        check(class_exists(\CostaMateus\Mautic\Http\Controllers\MauticController::class), 'Controller cannot autoload');
    };
    $tests[ 'callback route dispatches and can be serialized for route caching' ] = static function () use ($app) {
        $legacy = MauticConsumer::where('access_token', 'legacy')->firstOrFail();
        $factory = $app->make(MauticFactory::class);
        check($factory->latestToken($app->make(Mautic::class)->getConnectionConfig()) === null, 'An unverified legacy token was selected');
        $token = MauticConsumer::create([ 'access_token' => 'existing', 'refresh_token' => 'refresh', 'token_type' => 'bearer', 'expires' => time() + 3600 ]);
        check($factory->associateLegacyToken($token->id, 'main'), 'Verified legacy record could not be associated');
        check(!$factory->associateLegacyToken($token->id, 'main'), 'Scoped record was adopted again');
        check($legacy->fresh()->connection === null, 'Association affected another record');
        ob_start();
        try {
            $response = registration($app, '/mautic/application/register');
            $body = ob_get_contents().$response->getContent();
        } finally {
            ob_end_clean();
        }
        check(str_contains($body, 'Already Register'), 'Callback route did not dispatch');
        foreach ($app[ 'router' ]->getRoutes() as $route) {
            $route->prepareForSerialization();
        }
        check(count($app[ 'router' ]->getRoutes()->compile()[ 'attributes' ]) === 1, 'Callback route did not compile');
    };

    $factory = new MauticFactory();
    $manager = new Mautic($app[ 'config' ], $factory);
    $tests[ 'valid OAuth token authenticates the HTTP request' ] = static function () use ($manager) {
        check($manager->request('POST', 'contacts/new', [ 'email' => 'test@example.test' ]) === [
            'authorization' => 'Bearer existing', 'body' => [ 'email' => 'test@example.test' ],
        ], 'OAuth request payload or bearer token is incorrect');
    };
    $tests[ 'expired OAuth token is renewed and persisted before the request' ] = static function () use ($manager) {
        MauticConsumer::query()->update([ 'expires' => time() - 10 ]);
        $response = $manager->request('GET', 'contacts');
        check($response[ 'authorization' ] === 'Bearer renewed', 'Expired token was used');
        check(MauticConsumer::where('access_token', 'renewed')->where('refresh_token', 'next-refresh')->exists(), 'Refreshed token was not persisted');
    };
    $tests[ 'subsequent requests reuse the newest token when timestamps tie' ] = static function () use ($manager) {
        MauticConsumer::query()->update([ 'created_at' => '2026-01-01 00:00:00' ]);
        $count = MauticConsumer::count();
        check($manager->request('GET', 'contacts')[ 'authorization' ] === 'Bearer renewed', 'Newest token was not used');
        check(MauticConsumer::count() === $count, 'Timestamp tie caused an unnecessary token refresh');
    };
    $tests[ 'failed refresh preserves the existing token record' ] = static function () use ($factory) {
        $count = MauticConsumer::count();
        $token = $factory->latestToken(app(Mautic::class)->getConnectionConfig());
        $token->update([ 'refresh_token' => 'rejected' ]);
        check($factory->refreshToken('rejected') === [ 'error' => 'invalid_grant' ], 'Refresh error contract changed');
        check(MauticConsumer::count() === $count, 'Refresh failure changed saved tokens');
    };
    $tests[ 'HTTP client errors preserve the status-code return contract' ] = static function () use ($factory) {
        check($factory->callMautic('GET', 'missing', null, 'token') === 404, 'Expected HTTP 404');
    };
    $tests[ 'expiry boundary rejects a token expiring now' ] = static function () use ($factory) {
        check($factory->checkExpirationTime(time()), 'Token expiring now was accepted');
        check(!$factory->checkExpirationTime(time() + 3600), 'Future token was rejected');
    };
    $tests[ 'BasicAuth works without the OAuth table or tokens' ] = static function () use ($manager, $root) {
        Schema::drop('mautic_consumer');
        check($manager->requestOn('basic', 'GET', 'contacts')[ 'authorization' ] === 'Basic dXNlcjpwYXNz',
            'A named Basic request consulted the default OAuth table');
        config([ 'mautic.default' => 'basic' ]);
        check($manager->request('GET', 'contacts')[ 'authorization' ] === 'Basic dXNlcjpwYXNz', 'BasicAuth requires OAuth or sends incorrect credentials');
        (new MauticApiConsumerKey())->up();
        (require $root.'/src/migrations/2026_12_22_000001_scope_mautic_consumer_tokens.php')->up();
        config([ 'mautic.default' => 'main' ]);
    };
    $tests[ 'incomplete OAuth flow raises a package exception' ] = static function () use ($app) {
        $factory = new class extends MauticFactory {
            public function make(array $config) { return null; }
        };
        try {
            (new Mautic($app[ 'config' ], $factory))->request('GET', 'contacts');
        } catch (\CostaMateus\Mautic\Exceptions\MauticException $e) {
            return;
        }
        throw new RuntimeException('Expected MauticException for missing token');
    };
    $tests[ 'factory OAuth callback exchanges the code and saves the token with an active session' ] = static function () use ($factory, $manager) {
        $url = $factory->beginAuthorization($manager->getConnectionConfig('main'));
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $_GET = [ 'state' => $params[ 'state' ], 'code' => 'test-code' ];
        try {
            $consumer = $factory->make(config('mautic.connections.main'));
            check($consumer instanceof MauticConsumer && $consumer->access_token === 'renewed', 'SDK callback did not persist the access token');
            check($consumer->expires > time(), 'SDK token expiry was not saved');
        } finally {
            $_GET = [];
            $_SESSION = [];
            session_destroy();
        }
    };
    $tests[ 'rejected refresh falls back to OAuth and authenticates with the replacement token' ] = static function () use ($manager, $factory) {
        MauticConsumer::query()->delete();
        $consumer = MauticConsumer::create([ 'access_token' => 'expired', 'refresh_token' => 'rejected', 'token_type' => 'bearer', 'expires' => time() - 10 ]);
        check($factory->associateLegacyToken($consumer->id, 'main'), 'Could not prepare expired scoped token');
        $url = $factory->beginAuthorization($manager->getConnectionConfig('main'));
        parse_str(parse_url($url, PHP_URL_QUERY), $params);
        $_GET = [ 'state' => $params[ 'state' ], 'code' => 'fallback-code' ];
        try {
            check($manager->request('GET', 'contacts')[ 'authorization' ] === 'Bearer renewed', 'Failed refresh did not fall back to OAuth');
        } finally {
            $_GET = [];
            $_SESSION = [];
            session_destroy();
        }
    };

    $tests[ 'switching defaults alternates between isolated endpoints and bearer tokens' ] = static function () use ($manager, $address, $factory) {
        config([ 'mautic.connections.secondary' => [
            'version' => 'OAuth2', 'baseUrl' => 'http://'.$address.'/secondary/',
            'clientKey' => 'second-key', 'clientSecret' => 'second-secret',
            'callback' => 'http://localhost/mautic/application/register',
        ] ]);
        MauticConsumer::query()->delete();
        foreach ([ 'main' => 'first', 'secondary' => 'second' ] as $connection => $token) {
            $consumer = MauticConsumer::create([
                'access_token' => $token, 'refresh_token' => $token.'-refresh',
                'token_type' => 'bearer', 'expires' => time() + 3600,
            ]);
            check($factory->associateLegacyToken($consumer->id, $connection), 'Could not prepare scoped token');
        }
        try {
            check($manager->request('GET', 'contacts')[ 'authorization' ] === 'Bearer first',
                'Main API received the newest token from another connection');
            check($manager->requestOn('secondary', 'GET', 'contacts')[ 'authorization' ] === 'Bearer second'
                && $manager->getDefaultConnection() === 'main', 'Named request changed the default or sent the wrong token');
            $manager->setDefaultConnection('secondary');
            check($manager->request('GET', 'contacts') === [ 'instance' => 'secondary', 'authorization' => 'Bearer second' ],
                'Secondary API received the wrong endpoint or token');
            $manager->setDefaultConnection('main');
            check($manager->request('GET', 'contacts')[ 'authorization' ] === 'Bearer first',
                'Returning to main reused the secondary token');
        } finally {
            $manager->setDefaultConnection('main');
        }
    };

    $tests[ 'custom factory intercepts requests and renewals without mixing connections' ] = static function () use ($app, $address) {
        $factory = new class extends MauticFactory {
            public array $requests = [];
            public array $renewals = [];

            public function callConnection(array $config, $method, $endpoint, $body, $token)
            {
                $this->requests[] = $config[ 'name' ];

                return parent::callConnection($config, $method, $endpoint, $body, $token);
            }

            public function renew(array $config): MauticConsumer|array|null
            {
                $this->renewals[] = $config[ 'name' ];

                return parent::renew($config);
            }
        };
        $manager = new Mautic($app[ 'config' ], $factory);
        config([ 'mautic.connections.secondary' => [
            'version' => 'OAuth2', 'baseUrl' => 'http://'.$address.'/secondary/',
            'clientKey' => 'second-key', 'clientSecret' => 'second-secret',
            'callback' => 'http://localhost/mautic/application/register',
        ] ]);
        MauticConsumer::query()->update([ 'expires' => time() - 10 ]);
        try {
            $manager->setDefaultConnection('secondary');
            check($manager->request('GET', 'contacts')[ 'authorization' ] === 'Bearer second-renewed', 'Secondary renewal mixed instances');
            $manager->setDefaultConnection('main');
            check($manager->request('GET', 'contacts')[ 'authorization' ] === 'Bearer renewed', 'Main renewal mixed instances');
            $manager->setDefaultConnection('secondary');
            check($manager->requestOn('secondary', 'GET', 'contacts')[ 'authorization' ] === 'Bearer second-renewed',
                'Named request lost the rotated token');
            check($factory->requests === [ 'secondary', 'main', 'secondary' ], 'Request override did not receive the selected connection');
            check($factory->renewals === [ 'secondary', 'main' ], 'Renewal override did not receive only the expired connections');
            check(MauticConsumer::where('connection', 'secondary')->where('refresh_token', 'second-next')->count() === 1,
                'Secondary refresh token was not isolated or was renewed twice');
        } finally {
            $manager->setDefaultConnection('main');
        }
    };

    $tests[ 'callback uses the connection that initiated authorization even if the default changes' ] = static function () use ($app, $manager, $factory) {
        $mainUrl = $factory->beginAuthorization($manager->getConnectionConfig('main'));
        parse_str(parse_url($mainUrl, PHP_URL_QUERY), $mainParams);
        $manager->setDefaultConnection('secondary');
        MauticConsumer::where('connection', 'secondary')->update([ 'expires' => time() - 10 ]);
        try {
            $response = registration($app, '/mautic/application/register');
        } finally {
            $manager->setDefaultConnection('main');
        }
        $target = $response->headers->get('Location') ?? '';
        check(str_contains($target, '/secondary/oauth/v2/authorize?'), 'Registration selected the wrong authorization endpoint');
        parse_str(parse_url($target, PHP_URL_QUERY), $params);
        check($params[ 'client_id' ] === 'second-key', 'Registration sent the wrong client identifier');
        $response = registration($app, '/mautic/application/register?'.http_build_query([
            'state' => $params[ 'state' ], 'code' => 'second-code', 'connection' => 'main',
        ]));
        check($response->getStatusCode() === 400, 'Callback accepted a conflicting connection');
        $response = registration($app, '/mautic/application/register?'.http_build_query([
            'state' => $params[ 'state' ], 'code' => 'second-code',
        ]));
        check(str_contains($response->getContent(), 'Successfully Registered'), 'Scoped callback did not complete');
        check(MauticConsumer::where('connection', 'secondary')->latest('id')->first()->access_token === 'second-renewed',
            'Callback persisted the token under the wrong connection');
        $response = registration($app, '/mautic/application/register?'.http_build_query([
            'state' => $mainParams[ 'state' ], 'code' => 'main-code',
        ]));
        check(str_contains($response->getContent(), 'Successfully Registered')
            && MauticConsumer::where('connection', 'main')->latest('id')->first()->access_token === 'renewed',
            'Secondary registration replaced the main authorization state');
        check(registration($app, '/mautic/application/register?'.http_build_query([
            'state' => $params[ 'state' ], 'code' => 'second-code',
        ]))->getStatusCode() === 400, 'Callback accepted consumed state');
    };

    $tests[ 'callback rejects a different Laravel session even with the native cookie' ] = static function () use ($app, $manager, $factory) {
        $request = Request::create('/mautic/application/register');
        $session = new \Illuminate\Session\Store('test', new \Illuminate\Session\ArraySessionHandler(120));
        $request->setLaravelSession($session);
        $owner = new \Illuminate\Foundation\Auth\User();
        $owner->setRawAttributes([ 'id' => 1 ]);
        $request->setUserResolver(static fn () => $owner);
        $app->instance('request', $request);
        try {
            $url = $factory->beginAuthorization($manager->getConnectionConfig('main'));
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            check(!array_key_exists('browser', $query), 'Authorization URL exposes the Laravel session and user identifiers');
            $original = $session->getId();
            $session->regenerate();
            $count = MauticConsumer::count();
            try {
                $factory->completeAuthorization([ 'state' => $query[ 'state' ], 'code' => 'fixture' ]);
                throw new RuntimeException('Callback accepted a different Laravel session');
            } catch (\CostaMateus\Mautic\Exceptions\MauticException) {
                check(MauticConsumer::count() === $count, 'Rejected callback persisted a token');
            }
            $session->setId($original);
            $owner->setRawAttributes([ 'id' => 2 ]);
            try {
                $factory->completeAuthorization([ 'state' => $query[ 'state' ], 'code' => 'fixture' ]);
                throw new RuntimeException('Callback accepted a different Laravel user');
            } catch (\CostaMateus\Mautic\Exceptions\MauticException) {
                check(MauticConsumer::count() === $count, 'Callback for the wrong user persisted a token');
            }
            $owner->setRawAttributes([ 'id' => 1 ]);
            check($factory->completeAuthorization([ 'state' => $query[ 'state' ], 'code' => 'fixture' ]) instanceof MauticConsumer,
                'The original Laravel session lost its authorization');
        } finally {
            $app->instance('request', Request::create('/'));
        }
    };

    $tests[ 'named request rejects an empty connection instead of using the default' ] = static function () use ($manager) {
        try {
            $manager->requestOn('', 'GET', 'contacts');
        } catch (InvalidArgumentException) {
            return;
        }
        throw new RuntimeException('Empty connection silently used the default');
    };

    $tests[ 'renewal rechecks the token after acquiring the lock' ] = static function () use ($factory, $manager) {
        $config = $manager->getConnectionConfig('main');
        $count = MauticConsumer::count();
        $fresh = $factory->latestToken($config);
        check($factory->renew($config)->id === $fresh->id, 'A waiter failed to reuse the already rotated token');
        check(MauticConsumer::count() === $count, 'A waiter persisted a second token');
    };

    $tests[ 'unverified records and tokens for a reconfigured instance require authorization' ] = static function () use ($manager) {
        $legacy = MauticConsumer::create([ 'access_token' => 'unknown', 'refresh_token' => 'unknown-refresh', 'token_type' => 'bearer', 'expires' => time() + 3600 ]);
        $oldUrl = config('mautic.connections.main.baseUrl');
        config([ 'mautic.connections.main.baseUrl' => $oldUrl.'/changed' ]);
        try {
            $manager->request('GET', 'contacts');
        } catch (\CostaMateus\Mautic\Exceptions\MauticException) {
            check($legacy->fresh()->connection === null, 'An unverified token was reassigned');
            return;
        } finally {
            config([ 'mautic.connections.main.baseUrl' => $oldUrl ]);
        }
        throw new RuntimeException('Old or unverified token was sent to the reconfigured instance');
    };

    $tests[ 'migration rollback retains token payloads' ] = static function () use ($root) {
        $migration = require $root.'/src/migrations/2026_12_22_000001_scope_mautic_consumer_tokens.php';
        $count = MauticConsumer::count();
        $migration->down();
        check(!Schema::hasColumn('mautic_consumer', 'connection') && !Schema::hasColumn('mautic_consumer', 'connection_identity'),
            'Rollback left connection metadata behind');
        check(MauticConsumer::count() === $count && MauticConsumer::where('access_token', 'unknown')->exists(),
            'Rollback removed token data');
    };

    $results = [];
    $failures = 0;
    foreach ($tests as $name => $test) {
        try {
            // Keep later checks independent of configuration/migration failures.
            if ($name === 'controller loads independently of the host application controller') {
                config([ 'mautic' => require $root.'/src/config/mautic.php' ]);
                config([
                    'mautic.connections.main.baseUrl' => 'http://'.$address,
                    'mautic.connections.main.clientKey' => 'key',
                    'mautic.connections.main.clientSecret' => 'secret',
                    'mautic.connections.main.callback' => 'http://localhost/callback',
                    'mautic.connections.basic.baseUrl' => 'http://'.$address,
                    'mautic.connections.basic.username' => 'user',
                    'mautic.connections.basic.password' => 'pass',
                ]);
            }
            $test();
            $results[] = 'PASS '.$name;
        } catch (Throwable $e) {
            $failures++;
            $results[] = 'FAIL '.$name.': '.$e->getMessage();
        }
    }
    echo implode(PHP_EOL, $results).PHP_EOL;
    echo count($tests).' checks, '.$failures.' failures; PHP '.PHP_VERSION.'; Laravel '.Application::VERSION.PHP_EOL;
} finally {
    (new Filesystem())->deleteDirectory($cachePath);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    proc_terminate($process);
    foreach ($pipes as $pipe) { fclose($pipe); }
    proc_close($process);
}
exit($failures ? 1 : 0);
