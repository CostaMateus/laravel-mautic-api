<?php

// One file doubles as a local HTTP server; no Mautic credentials or external calls.
if (PHP_SAPI === 'cli-server') {
    header('Content-Type: application/json');
    if (str_starts_with($_SERVER[ 'REQUEST_URI' ], '/advanced/api/')) {
        $path = parse_url($_SERVER[ 'REQUEST_URI' ], PHP_URL_PATH);
        if (str_ends_with($path, '/slow')) {
            usleep(200000);
            echo '{}';
            return;
        }
        if (str_ends_with($path, '/bytes') || str_ends_with($path, '/compressed') || str_ends_with($path, '/chunked')) {
            header('Content-Type: text/plain');
            $content = str_repeat('x', (int) ($_GET[ 'size' ] ?? 64));
            if (str_ends_with($path, '/compressed')) {
                header('Content-Encoding: gzip');
                $content = gzencode($content);
                header('Content-Length: '.strlen($content));
            }
            if (str_ends_with($path, '/chunked')) {
                header('Transfer-Encoding: chunked');
                foreach (str_split($content, 100) as $part) {
                    printf("%x\r\n%s\r\n", strlen($part), $part);
                }
                echo "0\r\n\r\n";
                return;
            }
            echo $content;
            return;
        }
        if (str_ends_with($path, '/broken')) {
            echo '{';
            return;
        }
        if (str_ends_with($path, '/json-value')) {
            echo $_GET[ 'value' ] ?? 'null';
            return;
        }
        if (str_ends_with($path, '/multipart')) {
            $files = array_map(static fn (string $file): string => file_get_contents($file), $_FILES[ 'file' ][ 'tmp_name' ] ?? []);
            echo json_encode([ 'files' => $files, 'form' => $_POST ]);
            return;
        }
        if (str_ends_with($path, '/archive')) {
            header('Content-Type: application/zip');
            echo base64_decode($_GET[ 'bytes' ], true);
            return;
        }
        header('Set-Cookie: fixture=private');
        header('Cache-Control: no-cache', false);
        header('Cache-Control: no-store', false);
        echo json_encode([
            'method' => $_SERVER[ 'REQUEST_METHOD' ], 'query' => $_GET,
            'form' => $_POST, 'body' => file_get_contents('php://input'),
        ]);
        return;
    }
    if (in_array($_SERVER[ 'REQUEST_URI' ], [ '/api/typed-fixture', '/api/contacts/777' ], true)) {
        echo '{"contact":{"id":777}}';

        return;
    }
    if (preg_match('#^/service-[ab]/oauth/v2/token$#', $_SERVER[ 'REQUEST_URI' ])) {
        $id = $_POST[ 'client_id' ] ?? '';
        if ($_SERVER[ 'REQUEST_METHOD' ] !== 'POST'
            || !str_starts_with($_SERVER[ 'CONTENT_TYPE' ] ?? '', 'application/x-www-form-urlencoded')
            || $_POST !== [ 'grant_type' => 'client_credentials', 'client_id' => $id, 'client_secret' => 'fixture-'.$id ]) {
            http_response_code(400);
            echo '{"error":"invalid_client"}';
        } else {
            echo json_encode([ 'access_token' => $id.'-'.bin2hex(random_bytes(8)), 'expires_in' => 120, 'token_type' => 'Bearer' ]);
        }

        return;
    }

    if ($_SERVER[ 'REQUEST_URI' ] === '/service-a/api/upstream-error') {
        http_response_code(503);
        echo '{"error":"fixture-private-body"}';

        return;
    }

    if ($_SERVER[ 'REQUEST_URI' ] === '/service-a/api/redirect') {
        header('Location: http://127.0.0.1:1/unauthorized-origin', true, 307);

        return;
    }

    if (preg_match('#^/service-[ab]/api/(unauthorized|forbidden)$#', $_SERVER[ 'REQUEST_URI' ], $match)) {
        http_response_code($match[ 1 ] === 'unauthorized' ? 401 : 403);
        echo '{}';

        return;
    }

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

// Keep the experimental PHP 8.6 / Laravel 12 run functional while reporting
// known upstream diagnostics. Do not ignore other diagnostics.
$knownUpstreamDiagnostics = [
    \Illuminate\Container\Container::class => [ [ E_DEPRECATED, 'Function spl_object_hash() is deprecated since 8.6, consider using spl_object_id() instead' ] ],
    \Illuminate\Support\Str::class => [ [ E_DEPRECATED, 'Function mb_split() is deprecated since 8.6, because the underlying library is no longer maintained' ] ],
    \Illuminate\Session\ArraySessionHandler::class => [
        [ E_WARNING, 'Class Illuminate\\Session\\ArraySessionHandler implementing SessionHandlerInterface is missing the create_sid() method which will be required in PHP 9.0' ],
        [ E_WARNING, 'Class Illuminate\\Session\\ArraySessionHandler implementing SessionHandlerInterface is missing the validateId() method which will be required in PHP 9.0' ],
    ],
];
$knownDiagnosticsByFile = [];
foreach ($knownUpstreamDiagnostics as $class => $diagnostics) {
    $file = $loader->findFile($class);
    if ($file !== false && ($path = realpath($file)) !== false) {
        $knownDiagnosticsByFile[ $path ] = $diagnostics;
    }
}
$upstreamDiagnostics = [];
set_error_handler(static function ($severity, $message, $file, $line) use ($knownDiagnosticsByFile, &$upstreamDiagnostics) {
    if (!(error_reporting() & $severity)) {
        return true;
    }

    if (PHP_VERSION_ID >= 80600 && PHP_VERSION_ID < 80700
        && str_starts_with(Application::VERSION, '12.')
        && in_array([ $severity, $message ], $knownDiagnosticsByFile[ realpath($file) ] ?? [], true)) {
        $upstreamDiagnostics[ $message ] = ($upstreamDiagnostics[ $message ] ?? 0) + 1;
        if ($upstreamDiagnostics[ $message ] === 1) {
            fwrite(STDERR, 'Known upstream diagnostic (severity '.$severity.'): '.$message.' in '.$file.':'.$line.PHP_EOL);
        }

        return true;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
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
$process = proc_open([ PHP_BINARY, '-S', $address, __FILE__ ], [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w' ] ], $pipes);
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
    $tests[ 'unexpected warnings and package deprecations still fail' ] = static function () {
        foreach ([ E_USER_WARNING, E_USER_DEPRECATED ] as $severity) {
            try {
                trigger_error('compatibility policy regression fixture', $severity);
            } catch (ErrorException $error) {
                check($error->getSeverity() === $severity, 'Diagnostic severity changed');
                continue;
            }
            throw new RuntimeException('Unexpected diagnostic did not fail');
        }
    };
    $tests[ 'unexpected native warnings still fail' ] = static function () use ($cachePath) {
        try {
            file_get_contents($cachePath.'/missing-policy-fixture');
        } catch (ErrorException $error) {
            check($error->getSeverity() === E_WARNING, 'Native warning severity changed');
            return;
        }
        throw new RuntimeException('Unexpected native warning did not fail');
    };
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

    $tests[ 'replacement transport receives Authorization Code renewal under the existing token scope' ] = static function () use ($app) {
        $history = [];
        $originalObservation = config('mautic.observability');
        config([ 'mautic.observability' => [ 'enabled' => true, 'connections' => [ 'transport_fixture' => 'oauth-fixture' ] ] ]);
        $dispatcher = new \CostaMateus\Mautic\Observability\ObserverDispatcher($app, $app[ 'config' ]);
        $runtime = new \CostaMateus\Mautic\Observability\ObservationRuntime(new \CostaMateus\Mautic\Observability\ConnectionCatalog($app[ 'config' ]), $dispatcher, $app[ 'config' ]);
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], '{"access_token":"replacement","refresh_token":"rotated","token_type":"Bearer","expires_in":3600}'),
            new \GuzzleHttp\Psr7\Response(200, [], '{"access_token":"CANARY-access","refresh_token":"CANARY-refresh","token_type":"Bearer","expires_in":3600}'),
        ]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $factory = new MauticFactory(new \CostaMateus\Mautic\Http\Transport\GuzzleTransport(new \GuzzleHttp\Client([ 'handler' => $stack ])), $runtime);
        $connection = config('mautic.connections.main');
        config([ 'mautic.connections.transport_fixture' => $connection ]);
        $token = MauticConsumer::create([
            'access_token' => 'expired-fixture', 'refresh_token' => 'refresh-fixture', 'token_type' => 'bearer', 'expires' => time() - 10,
        ]);
        try {
            check($factory->associateLegacyToken($token->id, 'transport_fixture'), 'Could not scope the fixture token');
            $config = $app->make('mautic')->getConnectionConfig('transport_fixture');
            $lockName = 'mautic:token:'.$token->fresh()->connection_identity;
            $observer = new class($lockName) implements \CostaMateus\Mautic\Observability\Contracts\ObservationObserverInterface {
                public array $events = [];
                public bool $outsideLock = true;
                public function __construct(private string $lockName) {}
                public function observe(\CostaMateus\Mautic\Observability\Events\OperationCompleted|\CostaMateus\Mautic\Observability\Events\TransportAttemptCompleted|\CostaMateus\Mautic\Observability\Events\AuthenticationCompleted $event): void
                {
                    $lock = \Illuminate\Support\Facades\Cache::store(config('mautic.token_lock_store', 'file'))->lock($this->lockName, 60);
                    if (!$lock->get()) {
                        $this->outsideLock = false;
                    } else {
                        $lock->release();
                    }
                    $this->events[] = $event;
                }
            };
            $app->instance('test.oauth.observer', $observer);
            $dispatcher->register('test.oauth.observer');
            $renewed = $factory->renew($config);
            check($renewed instanceof MauticConsumer && $renewed->connection === 'transport_fixture'
                && $renewed->refresh_token === 'rotated', 'Renewal lost its connection scope');
            $factory->renew($config);
            check(count($history) === 1, 'Renewal dispatched again for a valid token');
            check(count($observer->events) === 2 && $observer->outsideLock
                && $observer->events[ 0 ]->authenticationAction === \CostaMateus\Mautic\Observability\Enums\AuthenticationAction::TokenRefreshed
                && $observer->events[ 0 ]->httpStatus === 200
                && $observer->events[ 1 ]->authenticationAction === \CostaMateus\Mautic\Observability\Enums\AuthenticationAction::TokenReused
                && $observer->events[ 1 ]->httpStatus === null
                && $observer->events[ 0 ]->operationId === null,
                'OAuth refresh or lock reuse observation was incorrect');
            check(!str_contains(json_encode($observer->events, JSON_THROW_ON_ERROR), 'refresh-fixture'), 'Refresh token escaped observation');
            $request = $history[ 0 ][ 'request' ];
            parse_str((string) $request->getBody(), $form);
            check($request->getMethod() === 'POST' && str_ends_with($request->getUri()->getPath(), '/oauth/v2/token')
                && $form[ 'grant_type' ] === 'refresh_token' && $form[ 'refresh_token' ] === 'refresh-fixture'
                && $history[ 0 ][ 'options' ][ 'allow_redirects' ] === false, 'Authorization Code transport profile changed');
            $url = $factory->beginAuthorization($config);
            parse_str(parse_url($url, PHP_URL_QUERY), $parameters);
            check(count($observer->events) === 3
                && $observer->events[ 2 ]->authenticationAction === \CostaMateus\Mautic\Observability\Enums\AuthenticationAction::AuthorizationInitiated,
                'Interactive authorization initiation was not distinguished');
            try {
                $factory->completeAuthorization([ 'state' => 'CANARY-invalid', 'code' => 'CANARY-code' ], 'transport_fixture');
                throw new RuntimeException('Invalid OAuth state was accepted');
            } catch (\CostaMateus\Mautic\Exceptions\MauticException) {}
            check(count($observer->events) === 3, 'An invalid callback disclosed a connection');
            $factory->completeAuthorization([ 'state' => $parameters[ 'state' ], 'code' => 'CANARY-code' ], 'transport_fixture');
            check(count($observer->events) === 4 && $observer->outsideLock
                && $observer->events[ 3 ]->authenticationAction === \CostaMateus\Mautic\Observability\Enums\AuthenticationAction::TokenExchange
                && $observer->events[ 3 ]->httpStatus === 200 && $observer->events[ 3 ]->operationId === null,
                'Authorization code exchange did not emit a standalone event outside the lock');
            check(!str_contains(json_encode($observer->events, JSON_THROW_ON_ERROR), 'CANARY'), 'OAuth code or token escaped observation');
        } finally {
            MauticConsumer::where('connection', 'transport_fixture')->delete();
            $token->delete();
            config([ 'mautic.connections.transport_fixture' => null, 'mautic.observability' => $originalObservation ]);
        }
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

    $tests[ 'Client Credentials requests isolate in-memory tokens and need no OAuth table' ] = static function () use ($app, $address) {
        $manager = new Mautic($app[ 'config' ], new class extends MauticFactory {
            public array $calls = [];

            public function callConnection(array $config, $method, $endpoint, $body, $token)
            {
                $this->calls[] = [ $config[ 'name' ], $method, $endpoint ];

                return parent::callConnection($config, $method, $endpoint, $body, $token);
            }
        });
        foreach ([ 'service-a', 'service-b' ] as $name) {
            config([ "mautic.connections.$name" => [
                'version' => 'OAuth2', 'grant_type' => 'client_credentials', 'baseUrl' => "http://$address/$name",
                'allow_insecure_http' => true,
                'clientKey' => $name, 'clientSecret' => "fixture-$name",
            ] ]);
        }

        $session = session_status();
        Schema::drop('mautic_consumer');
        $app[ 'config' ]->set('database.default', 'missing-connection');
        try {
            $manager->setDefaultConnection('service-a');
            $a = $manager->request('GET', 'contacts')[ 'authorization' ];
            $b = $manager->requestOn('service-b', 'GET', 'contacts')[ 'authorization' ];
            check(str_starts_with($a, 'Bearer service-a-') && str_starts_with($b, 'Bearer service-b-'), 'Credentials or bearer tokens crossed connections');
            check($manager->request('GET', 'contacts')[ 'authorization' ] === $a && $manager->getDefaultConnection() === 'service-a',
                'Named request altered the default or the valid token was not reused');
            check($manager->requestOn('basic', 'GET', 'contacts')[ 'authorization' ] === 'Basic '.base64_encode('user:pass'), 'Basic failed alongside Client Credentials');
            try {
                $manager->getFactory()->callConnection($manager->getConnectionConfig('service-a'),
                    'GET', 'upstream-error', null, 'fixture-bearer');
                throw new RuntimeException('Direct bearer request accepted a 503');
            } catch (\CostaMateus\Mautic\Exceptions\MauticException $error) {
                check(!str_contains($error->getMessage(), 'fixture-private-body') && $error->getPrevious() === null,
                    'Direct bearer request leaked the upstream error');
            }
            check($manager->requestOn('service-a', 'POST', 'redirect') === 307, 'API request followed a redirect');
            check($manager->requestOn('service-a', 'POST', 'forbidden') === 403
                && $manager->request('GET', 'contacts')[ 'authorization' ] === $a, 'A 403 evicted a valid token');
            check($manager->requestOn('service-a', 'POST', 'unauthorized') === 401
                && $manager->request('GET', 'contacts')[ 'authorization' ] !== $a, 'A 401 did not invalidate the entry for the next call');
            check(count(array_filter($manager->getFactory()->calls, static fn (array $call) => $call === [ 'service-a', 'POST', 'unauthorized' ])) === 1,
                'The rejected write was replayed');
            check($manager->requestOn('service-b', 'GET', 'contacts')[ 'authorization' ] === $b, 'A 401 affected another connection');
            check(registration($app, '/mautic/application/register?connection=service-a')->getStatusCode() === 200,
                'A service connection tried to authorize interactively');
            try {
                $manager->connection('service-a');
                throw new RuntimeException('Legacy connection() accepted a service connection');
            } catch (InvalidArgumentException) {
            }
            check(session_status() === $session && !Schema::connection('sqlite')->hasTable('mautic_consumer'), 'Client Credentials used session or OAuth storage');
        } finally {
            $app[ 'config' ]->set('database.default', 'sqlite');
            $manager->setDefaultConnection('main');
        }
    };


    $tests[ 'Client Credentials scopes token reuse, credential changes and short expiry' ] = static function () {
        $now = 10.0;
        $history = [];
        $responses = [];
        foreach (range(1, 7) as $id) {
            $responses[] = new \GuzzleHttp\Psr7\Response(200, [], json_encode([
                'access_token' => "fixture-$id", 'token_type' => 'bearer', 'expires_in' => 2, 'scope' => 'contacts',
            ]));
        }
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler($responses));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $tokens = new \CostaMateus\Mautic\Authentication\ClientCredentialsTokens(new \GuzzleHttp\Client([ 'handler' => $stack ]),
            static function () use (&$now): float { return $now; });
        $a = [ 'name' => 'a', 'baseUrl' => 'https://example.test/a/', 'clientKey' => 'fixture-a', 'clientSecret' => 'fixture-secret' ];
        $b = array_replace($a, [ 'name' => 'b', 'clientKey' => 'fixture-b' ]);
        check($tokens->get($a) === 'fixture-1', 'Initial token missing');
        $now = 10.5;
        check($tokens->get($b) === 'fixture-2' && $tokens->get($a) === 'fixture-1', 'Entries sharing a URL were mixed');
        $now = 11.8;
        check($tokens->get($a) === 'fixture-3' && $tokens->get($b) === 'fixture-2', 'Expiry margin did not affect only the expiring connection');
        $a[ 'clientSecret' ] = 'rotated-fixture-secret';
        check($tokens->get($a) === 'fixture-4', 'A rotated secret reused the old entry');
        $a[ 'baseUrl' ] = 'https://example.test/b';
        check($tokens->get($a) === 'fixture-5', 'A changed URL reused the old entry');
        $a[ 'clientKey' ] = 'fixture-new-id';
        check($tokens->get($a) === 'fixture-6', 'A changed client ID reused the old entry');
        $independent = new \CostaMateus\Mautic\Authentication\ClientCredentialsTokens(new \GuzzleHttp\Client([ 'handler' => $stack ]));
        check($independent->get($a) === 'fixture-7', 'Independent providers shared memory');
        $request = $history[ 3 ][ 'request' ];
        parse_str((string) $request->getBody(), $form);
        check($request->getMethod() === 'POST' && (string) $request->getUri() === 'https://example.test/a/oauth/v2/token'
            && $form === [ 'grant_type' => 'client_credentials', 'client_id' => 'fixture-a', 'client_secret' => 'rotated-fixture-secret' ],
            'Token request used the wrong method, origin, or fields');
        check($history[ 3 ][ 'options' ][ 'allow_redirects' ] === false && $history[ 3 ][ 'options' ][ 'verify' ] === true,
            'Credential transport weakened redirect or TLS policy');
    };

    $tests[ 'Client Credentials rejects unsafe configuration and sanitizes token endpoint failures' ] = static function () {
        $valid = [ 'name' => 'a', 'baseUrl' => 'https://example.test', 'clientKey' => 'fixture-a', 'clientSecret' => 'fixture-secret' ];
        $request = new \GuzzleHttp\Psr7\Request('POST', 'https://example.test/oauth/v2/token');
        $response = static fn ($body, int $status = 200) => new \GuzzleHttp\Psr7\Response($status, [], $body);
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            $response('{"token_type":"Bearer","expires_in":60}'),
            $response('{"access_token":"","token_type":"Bearer","expires_in":60}'),
            $response('{"access_token":"fixture","token_type":"unsupported","expires_in":60}'),
            $response('{"access_token":"fixture","token_type":"Bearer","expires_in":-1}'),
            $response('{"access_token":"fixture","token_type":"Bearer","expires_in":1.2}'),
            $response('{"access_token":"fixture","token_type":"Bearer","expires_in":true}'),
            $response('{"access_token":"fixture","token_type":"Bearer","expires_in":0}'),
            $response('{"error":"invalid_client","detail":"fixture-secret"}', 400),
            $response('fixture-secret', 502),
            $response('fixture-secret', 307),
            $response('not-json fixture-secret'),
            new \GuzzleHttp\Exception\ConnectException('fixture-secret: connection refused', $request),
            new \GuzzleHttp\Exception\ConnectException('fixture-secret: timeout', $request),
            $response('{"access_token":"fixture-recovered","token_type":"Bearer","expires_in":60}'),
        ]));
        $tokens = new \CostaMateus\Mautic\Authentication\ClientCredentialsTokens(new \GuzzleHttp\Client([ 'handler' => $stack ]));
        foreach ([ 'clientKey' => '', 'clientSecret' => null, 'baseUrl' => 'https://example.test?secret=fixture' ] as $key => $value) {
            try {
                $tokens->get(array_replace($valid, [ $key => $value ]));
                throw new RuntimeException('Invalid configuration reached the token endpoint');
            } catch (InvalidArgumentException) {
            }
        }
        foreach (range(1, 13) as $attempt) {
            try {
                $tokens->get($valid);
                throw new RuntimeException("Invalid token response accepted at attempt $attempt");
            } catch (\CostaMateus\Mautic\Exceptions\MauticException $e) {
                check(!str_contains($e->getMessage(), 'fixture-secret') && $e->getPrevious() === null, 'Authentication failure leaked upstream details');
            }
        }
        check($tokens->get($valid) === 'fixture-recovered', 'Failure poisoned subsequent attempts');
        check(MauticFactory::oauthGrant([]) === 'authorization_code'
            && MauticFactory::oauthGrant([ 'grant_type' => 'authorization_code' ]) === 'authorization_code', 'Published legacy settings changed grants');
        try {
            MauticFactory::oauthGrant([ 'grant_type' => 'unknown' ]);
            throw new RuntimeException('Unknown grant was accepted');
        } catch (InvalidArgumentException) {
        }
    };


    $tests[ 'Client Credentials requires HTTPS or explicit unproxied literal loopback and rejects redirects' ] = static function () {
        $history = [];
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(200, [], '{"access_token":"fixture","token_type":"Bearer","expires_in":60}'),
            new \GuzzleHttp\Psr7\Response(307, [ 'Location' => 'http://127.0.0.1/other' ]),
            new \GuzzleHttp\Psr7\Response(302, [ 'Location' => 'https://other.example.test/other' ]),
        ]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $tokens = new \CostaMateus\Mautic\Authentication\ClientCredentialsTokens(
            new \GuzzleHttp\Client([ 'handler' => $stack, 'verify' => false, 'proxy' => 'http://example.test:8888' ])
        );
        $config = [ 'name' => 'fixture', 'baseUrl' => 'http://127.0.0.1', 'clientKey' => 'fixture', 'clientSecret' => 'fixture-secret' ];
        foreach ([
            $config,
            array_replace($config, [ 'allow_insecure_http' => 'true' ]),
            array_replace($config, [ 'baseUrl' => 'http://localhost', 'allow_insecure_http' => true ]),
            array_replace($config, [ 'baseUrl' => 'http://example.test', 'allow_insecure_http' => true ]),
            array_replace($config, [ 'baseUrl' => 'ftp://example.test' ]),
            array_replace($config, [ 'baseUrl' => 'https:/invalid' ]),
        ] as $invalid) {
            try {
                $tokens->get($invalid);
                throw new RuntimeException('Unsafe endpoint was accepted');
            } catch (InvalidArgumentException) {
            }
        }
        check(count($history) === 0, 'Invalid configuration contacted the token endpoint');
        $allowed = $config + [ 'allow_insecure_http' => true ];
        check($tokens->get($allowed) === 'fixture' && $history[ 0 ][ 'options' ][ 'proxy' ] === '',
            'An opted-in literal loopback request used a proxy');
        $factory = new MauticFactory();
        try {
            $factory->callConnection($config + [ 'version' => 'OAuth2', 'grant_type' => 'client_credentials' ],
                'GET', 'contacts', null, 'fixture');
            throw new RuntimeException('Direct bearer request bypassed the transport policy');
        } catch (InvalidArgumentException) {
        }
        $https = array_replace($config, [ 'baseUrl' => 'https://example.test' ]);
        foreach ([ 307, 302 ] as $status) {
            try {
                $tokens->get($https);
                throw new RuntimeException('Redirect accepted for token request');
            } catch (\CostaMateus\Mautic\Exceptions\MauticException $error) {
                check(str_contains($error->getMessage(), "HTTP $status"), 'Unexpected redirect result');
            }
        }
        check(count($history) === 3, 'Token request followed an unauthorized redirect');
        foreach (array_slice($history, 1) as $entry) {
            check((string) $entry[ 'request' ]->getUri() === 'https://example.test/oauth/v2/token'
                && $entry[ 'options' ][ 'verify' ] === true, 'HTTPS destination or certificate verification changed');
        }
    };


    $tests[ 'typed resources preserve routes, status, normalization and connection context' ] = static function () use ($app) {
        $factory = new class extends MauticFactory {
            public array $calls = [];
            public function callConnection(array $config, $method, $endpoint, $body, $token)
            {
                $this->calls[] = [ $config[ 'name' ], $method, $endpoint, $body ];
                $path = explode('?', $endpoint)[ 0 ];
                $resource = explode('/', $path)[ 0 ];
                $entity = $resource === 'contacts' ? 'contact' : 'email';
                $record = [ 'id' => 42, 'fields' => [ 'all' => [ 'email' => null, 'zero' => 0, 'published' => false ] ] ];
                $data = match (true) {
                    $path === $resource => [ 'total' => '3', $resource => [ 42 => $record ] ],
                    str_ends_with($path, '/send') => [ 'success' => true ],
                    default => [ $entity => $record ],
                };
                return new \GuzzleHttp\Psr7\Response($method === 'POST' && !str_ends_with($path, '/send') ? 201 : 200, [], json_encode($data));
            }
        };
        $manager = new Mautic($app[ 'config' ], $factory);
        config([ 'mautic.default' => 'basic', 'mautic.connections.other-basic' => config('mautic.connections.basic') ]);
        try {
            foreach ([ 'contacts', 'emails' ] as $resource) {
                $bound = $manager->on('other-basic')->{$resource}();
                $item = $bound->get(42);
                $page = $bound->getList(search: 'name:A & B', start: 1, limit: 2, orderByDir: 'DESC', publishedOnly: false, minimal: false);
                check($item->status() === 200 && $item->connection() === 'other-basic' && $item->resource() === $resource
                    && $item->operation() === 'get' && $item->has('fields.all.email') && $item->data('fields.all.email', 'fallback') === null
                    && $item->data('fields.all.zero') === 0 && $item->data('fields.all.published') === false, 'Individual response contract');
                check($item->toArray() === $item->data() && json_decode($item->toJson(), true) === $item->data()
                    && array_values($item->raw())[ 0 ] === $item->data(), 'Individual serialization or raw contract');
                check($page->nextStart() === 2 && $page->count() === 1 && $page->total() === 3 && $page->limit() === 2
                    && $page->first() === $page->last() && $page->first()[ 'id' ] === 42 && isset($page->raw()[ $resource ][ 42 ]), 'Collection contract');
                $copy = $page->collect();
                $copy->forget(0);
                check(iterator_to_array($page) === $page->items() && $page->isNotEmpty() && count($page) === 1, 'Collection mutated original');
                check($bound->create([ 'custom' => false ])->status() === 201, 'Creation did not preserve actual 201');
                $bound->update(42, [ 'custom' => 0 ]);
                $bound->replace(42, [ 'custom' => '' ]);
                $bound->delete(42);
                check(array_splice($factory->calls, 0) === [
                    [ 'other-basic', 'GET', "$resource/42", null ],
                    [ 'other-basic', 'GET', "$resource?search=name%3AA%20%26%20B&start=1&limit=2&orderByDir=desc&published=0&minimal=0", null ],
                    [ 'other-basic', 'POST', "$resource/new", [ 'custom' => false ] ],
                    [ 'other-basic', 'PATCH', "$resource/42/edit", [ 'custom' => 0 ] ],
                    [ 'other-basic', 'PUT', "$resource/42/edit", [ 'custom' => '' ] ],
                    [ 'other-basic', 'DELETE', "$resource/42/delete", null ],
                ], 'Resource request methods, path or payload differ');
            }
            $manager->emails()->sendToContact(emailId: 42, contactId: 43, tokens: [ '{name}' => 'Fixture' ]);
            check($factory->calls === [ [ 'basic', 'POST', 'emails/42/contact/43/send', [ 'tokens' => [ '{name}' => 'Fixture' ] ] ] ], 'Email send contract');
            check($manager->getDefaultConnection() === 'basic', 'Named resource changed global default');
        } finally {
            $manager->setDefaultConnection('main');
        }
    };

    $tests[ 'typed failures have safe context and send requires functional confirmation' ] = static function () use ($app) {
        $factory = new class extends MauticFactory {
            public mixed $response;
            public int $calls = 0;
            public function callConnection(array $config, $method, $endpoint, $body, $token)
            {
                $this->calls++;
                if ($this->response instanceof Throwable) {
                    throw $this->response;
                }

                return $this->response;
            }
        };
        $manager = new Mautic($app[ 'config' ], $factory);
        $cases = [
            [ 400, '{"errors":[{"message":"fixture-private"}]}', 'ApiException' ],
            [ 422, '{"errors":[]}', 'ValidationException' ],
            [ 401, '{}', 'AuthenticationException' ],
            [ 403, '{}', 'AuthorizationException' ],
            [ 404, '{}', 'ResourceNotFoundException' ],
            [ 429, '{}', 'RateLimitException' ],
            [ 502, '{}', 'ServerException' ],
            [ 307, '{}', 'ApiException' ],
            [ 200, 'malformed', 'InvalidResponseException' ],
            [ 200, '{"errors":[{"message":"fixture-private"}]}', 'ApiException' ],
            [ 200, '{"success":false}', 'EmailSendException' ],
            [ 200, '{"failed":["fixture-private"]}', 'EmailSendException' ],
            [ 200, '{"success":"false"}', 'InvalidResponseException' ],
        ];
        foreach ($cases as [ $status, $payload, $class ]) {
            $factory->response = new \GuzzleHttp\Psr7\Response($status, [ 'Retry-After' => '005' ], $payload);
            try {
                $manager->on('basic')->emails()->sendToContact(42, 43);
                throw new RuntimeException("Failure accepted: $class");
            } catch (\CostaMateus\Mautic\Exceptions\MauticException $e) {
                check(get_class($e) === 'CostaMateus\\Mautic\\Exceptions\\'.$class && $e->getStatusCode() === $status
                    && $e->getPrevious() === null && $e->getConnectionName() === 'basic' && $e->getOperation() === 'sendToContact'
                    && !str_contains(json_encode([ $e->getMessage(), $e->getErrors() ]), 'fixture-private'), 'Wrong exception, context or disclosure');
                if ($e instanceof \CostaMateus\Mautic\Exceptions\RateLimitException) {
                    check($e->getRetryAfter() === 5, 'Retry-After lost');
                }
            }
        }
        foreach ([ 7 => 'TransportException', 28 => 'TimeoutException' ] as $errno => $class) {
            $request = new \GuzzleHttp\Psr7\Request('POST', 'https://example.test', [ 'Authorization' => 'fixture-private' ]);
            $factory->response = new \GuzzleHttp\Exception\ConnectException('fixture-private', $request, null, [ 'errno' => $errno ]);
            try {
                $manager->on('basic')->emails()->sendToContact(42, 43);
                throw new RuntimeException('Expected transport failure');
            } catch (\CostaMateus\Mautic\Exceptions\MauticException $e) {
                check(get_class($e) === 'CostaMateus\\Mautic\\Exceptions\\'.$class && $e->getPrevious() === null, 'Unsafe transport exception');
            }
        }
        check($factory->calls === count($cases) + 2, 'Failed email send was replayed');
        try {
            $manager->on('basic')->contacts()->getList(start: -1);
            throw new RuntimeException('Invalid pagination accepted');
        } catch (InvalidArgumentException) {
            check($factory->calls === count($cases) + 2, 'Invalid pagination contacted Mautic');
        }
    };

    $tests[ 'typed lists stop on empty pages and reject malformed records' ] = static function () use ($app) {
        $factory = new class extends MauticFactory {
            public string $json = '{"contacts":[],"total":"10"}';
            public int $status = 200;
            public function callConnection(array $config, $method, $endpoint, $body, $token)
            {
                return new \GuzzleHttp\Psr7\Response($this->status, [], $this->json);
            }
        };
        $contacts = (new Mautic($app[ 'config' ], $factory))->on('basic')->contacts();
        $empty = $contacts->getList(start: 2);
        check($empty->total() === 10 && $empty->isEmpty() && $empty->limit() === null && $empty->nextStart() === null
            && $empty->first() === null && $empty->last() === null, 'Empty page can trigger another pagination request');
        foreach ([ '{"contacts":[[1]],"total":1}', '{"contacts":[],"total":2.5}', '{"contacts":[],"total":"-1"}' ] as $json) {
            $factory->json = $json;
            try {
                $contacts->getList();
                throw new RuntimeException('Malformed collection accepted');
            } catch (\CostaMateus\Mautic\Exceptions\InvalidResponseException) {
            }
        }
        $factory->status = 400;
        $factory->json = '{"errors":[{"code":400,"type":null,"details":{"email":["fixture-private"]}}]}';
        try {
            $contacts->create([ 'email' => 'bad' ]);
            throw new RuntimeException('Mautic form validation was accepted');
        } catch (\CostaMateus\Mautic\Exceptions\ValidationException $e) {
            check($e->getStatusCode() === 400 && !str_contains(json_encode($e->getErrors()), 'fixture-private'), 'Form errors leaked user data');
        }
    };

    $tests[ 'typed requests retain real HTTP status and legacy transport remains compatible' ] = static function () use ($app) {
        $manager = new Mautic($app[ 'config' ], new MauticFactory());
        $legacy = $manager->requestOn('basic', 'GET', 'typed-fixture');
        $typed = $manager->on('basic')->contacts()->get(777);
        check($legacy[ 'contact' ][ 'id' ] === 777 && $typed->status() === 200 && $typed->data('id') === 777,
            'Shared Basic transport lost status or changed legacy output');
    };


    $tests[ 'legacy factory overrides preserve arrays and status and typed calls require HTTP metadata' ] = static function () use ($app) {
        $factory = new class extends MauticFactory {
            public function callConnection(array $config, $method, $endpoint, $body, $token)
            {
                return $endpoint === 'limited' ? 429 : [ 'contact' => [ 'id' => 1 ] ];
            }
        };
        $manager = new class($app[ 'config' ], $factory) extends Mautic {
            public function getConnectionConfig(?string $name = null): array
            {
                $config = parent::getConnectionConfig($name);
                unset($config[ 'name' ]);

                return $config;
            }
        };
        $previous = $manager->getDefaultConnection();
        $manager->setDefaultConnection('basic');
        try {
            check($manager->request('GET', 'contacts/1') === [ 'contact' => [ 'id' => 1 ] ], 'Legacy array changed');
            check($manager->requestOn('basic', 'GET', 'limited') === 429, 'Legacy integer changed');
            try {
                $manager->contacts()->get(1);
                throw new RuntimeException('Typed request synthesized a successful response');
            } catch (\CostaMateus\Mautic\Exceptions\InvalidResponseException $error) {
                check($error->getStatusCode() === null && $error->getConnectionName() === 'basic'
                    && $error->getOperation() === 'get', 'Missing typed transport diagnostic');
            }
            foreach ([ $manager->on('basic'), $manager->contacts(), $manager->emails() ] as $handle) {
                check($handle->__debugInfo() === [ 'connection' => 'basic' ], 'Debug view exposes the transport or configuration');
                try {
                    serialize($handle);
                    throw new RuntimeException('Runtime handle can be serialized');
                } catch (LogicException) {
                }
            }
        } finally {
            $manager->setDefaultConnection($previous);
        }
    };

    $tests[ 'PSR transport preserves Guzzle middleware and omitted legacy options' ] = static function () {
        $history = [];
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(302, [ 'Location' => '/next' ]),
            new \GuzzleHttp\Psr7\Response(404),
            new \GuzzleHttp\Psr7\Response(502, [ 'Retry-After' => '3' ]),
        ]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $transport = new \CostaMateus\Mautic\Http\Transport\GuzzleTransport(new \GuzzleHttp\Client([ 'handler' => $stack ]));
        $request = new \GuzzleHttp\Psr7\Request('GET', 'https://example.test/api');
        try {
            $transport->send($request, new \CostaMateus\Mautic\Http\TransportOptions());
            throw new RuntimeException('Legacy middleware did not throw for a client error');
        } catch (\GuzzleHttp\Exception\ClientException $error) {
            check($error->getResponse()->getStatusCode() === 404, 'Legacy client error status changed');
        }
        $response = $transport->send($request, new \CostaMateus\Mautic\Http\TransportOptions(
            connectTimeout: 5, timeout: 10, allowRedirects: false, httpErrors: false, verifyTls: true, disableProxy: true,
        ));
        check($response->getStatusCode() === 502 && $response->getHeaderLine('Retry-After') === '3', 'PSR response metadata lost');
        check(count($history) === 3 && $history[ 1 ][ 'request' ]->getUri()->getPath() === '/next', 'Legacy redirect behavior changed');
        $legacy = $history[ 0 ][ 'options' ];
        $typed = $history[ 2 ][ 'options' ];
        check(!isset($legacy[ 'timeout' ]) && !isset($legacy[ 'connect_timeout' ]), 'Legacy timeout defaults changed');
        check($typed[ 'timeout' ] === 10.0 && $typed[ 'connect_timeout' ] === 5.0 && $typed[ 'proxy' ] === ''
            && $typed[ 'verify' ] === true && $typed[ 'allow_redirects' ] === false, 'Transport options did not reach the handler');

        $statuses = [ 200, 204, 307, 400, 401, 403, 404, 422, 429, 500, 502, 503 ];
        $responses = array_map(static fn (int $status) => new \GuzzleHttp\Psr7\Response(
            $status, [ 'Retry-After' => '3' ], $status === 204 ? '' : '{invalid-json',
        ), $statuses);
        $failures = [
            new \GuzzleHttp\Exception\ConnectException('connection fixture', $request, null, [ 'errno' => 7 ]),
            new \GuzzleHttp\Exception\ConnectException('timeout fixture', $request, null, [ 'errno' => 28 ]),
            new \GuzzleHttp\Exception\RequestException('TLS fixture', $request, null, null, [ 'errno' => 60 ]),
        ];
        $history = [];
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler(array_merge($responses, $failures)));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $transport = new \CostaMateus\Mautic\Http\Transport\GuzzleTransport(new \GuzzleHttp\Client([ 'handler' => $stack ]));
        $options = new \CostaMateus\Mautic\Http\TransportOptions(allowRedirects: false, httpErrors: false);
        foreach ($responses as $expected) {
            $actual = $transport->send($request, $options);
            check($actual === $expected && $actual->getBody() === $expected->getBody(), 'Transport replaced the response or its stream');
        }
        foreach ($failures as $expected) {
            try {
                $transport->send($request, $options);
                throw new RuntimeException('Transport suppressed a transfer exception');
            } catch (\GuzzleHttp\Exception\TransferException $actual) {
                check($actual === $expected, 'Transport altered the failure or its handler context');
            }
        }
        check(count($history) === count($responses) + count($failures), 'Transport retried or unexpectedly redirected a call');
    };

    $tests[ 'application transport intercepts token issuance and standard API calls with separate profiles' ] = static function () use ($root, $app) {
        $isolated = new Application($root);
        $isolated->instance('config', new Repository());
        $isolated->instance('files', new Filesystem());
        $transport = new class implements \CostaMateus\Mautic\Contracts\HttpTransportInterface {
            public array $calls = [];
            public int $apiStatus = 200;

            public function send(\Psr\Http\Message\RequestInterface $request, \CostaMateus\Mautic\Http\TransportOptions $options): \Psr\Http\Message\ResponseInterface
            {
                $this->calls[] = [ $request, $options ];
                $body = str_ends_with($request->getUri()->getPath(), '/token')
                    ? '{"access_token":"fixture-bearer","token_type":"Bearer","expires_in":3600}'
                    : '{"contact":{"id":1}}';

                return new \GuzzleHttp\Psr7\Response(str_ends_with($request->getUri()->getPath(), '/token') ? 200 : $this->apiStatus, [], $body);
            }
        };
        try {
            $isolated->instance(\CostaMateus\Mautic\Contracts\HttpTransportInterface::class, $transport);
            $isolated->register(MauticServiceProvider::class);
            $isolated[ 'config' ]->set('mautic.connections.service', [
                'version' => 'OAuth2', 'grant_type' => 'client_credentials', 'baseUrl' => 'https://example.test/mautic',
                'clientKey' => 'id', 'clientSecret' => 'fixture-secret',
            ]);
            $observer = new class implements \CostaMateus\Mautic\Observability\Contracts\ObservationObserverInterface {
                public array $events = [];
                public function observe(\CostaMateus\Mautic\Observability\Events\OperationCompleted|\CostaMateus\Mautic\Observability\Events\TransportAttemptCompleted|\CostaMateus\Mautic\Observability\Events\AuthenticationCompleted $event): void
                {
                    $this->events[] = $event;
                }
            };
            $isolated[ 'config' ]->set('mautic.observability', [
                'enabled' => true,
                'connections' => [ 'service' => 'automation' ],
            ]);
            $isolated->instance('test.auth.observer', $observer);
            $isolated->make(\CostaMateus\Mautic\Observability\ObserverDispatcher::class)->register('test.auth.observer');
            $manager = $isolated->make('mautic');
            check($manager->on('service')->contacts()->get(1)->data('id') === 1, 'Typed operation missed the custom transport');
            check($manager->requestOn('service', 'post', 'contacts/1?flag=1', [ 'a' => 'a b' ]) === [ 'contact' => [ 'id' => 1 ] ],
                'Legacy operation missed the custom transport');
            check(count($transport->calls) === 3, 'Expected one token exchange and two API calls');
            $auth = array_values(array_filter($observer->events, static fn ($event) =>
                $event instanceof \CostaMateus\Mautic\Observability\Events\AuthenticationCompleted));
            check(count($auth) === 2
                && $auth[ 0 ]->authenticationAction === \CostaMateus\Mautic\Observability\Enums\AuthenticationAction::TokenAcquired
                && $auth[ 0 ]->httpStatus === 200
                && $auth[ 1 ]->authenticationAction === \CostaMateus\Mautic\Observability\Enums\AuthenticationAction::TokenReused
                && $auth[ 1 ]->httpStatus === null
                && $auth[ 0 ]->operationId !== $auth[ 1 ]->operationId,
                'Client Credentials acquisition and reuse were not distinguished or correlated');
            check(!str_contains(json_encode($observer->events, JSON_THROW_ON_ERROR), 'fixture-bearer'), 'Token escaped observations');
            [ [ $token, $tokenOptions ], [ $typed, $typedOptions ], [ $legacy, $legacyOptions ] ] = $transport->calls;
            check($token->getUri()->getPath() === '/mautic/oauth/v2/token' && $token->getMethod() === 'POST'
                && str_contains((string) $token->getBody(), 'grant_type=client_credentials') && !$token->hasHeader('Authorization'),
                'Token exchange message changed');
            check($typed->getUri()->getPath() === '/mautic/api/contacts/1' && $typed->getHeaderLine('Authorization') === 'Bearer fixture-bearer',
                'Typed API message changed');
            check($legacy->getMethod() === 'POST' && $legacy->getUri()->getQuery() === 'flag=1' && (string) $legacy->getBody() === 'a=a+b'
                && $legacy->getHeaderLine('Content-Type') === 'application/x-www-form-urlencoded', 'Legacy form or query changed');
            check($tokenOptions->httpErrors === false && $typedOptions->httpErrors === false && $legacyOptions->httpErrors === null
                && $legacyOptions->allowRedirects === false && $legacyOptions->verifyTls === true, 'Client Credentials profiles were flattened');
            check($app->make(\CostaMateus\Mautic\Contracts\HttpTransportInterface::class)
                instanceof \CostaMateus\Mautic\Http\Transport\GuzzleTransport, 'Custom transport leaked into a different container');
            $transport->apiStatus = 401;
            check($manager->requestOn('service', 'GET', 'contacts') === 401, 'HTTP 401 behavior changed');
            $transport->apiStatus = 200;
            $manager->requestOn('service', 'GET', 'contacts');
            $auth = array_values(array_filter($observer->events, static fn ($event) =>
                $event instanceof \CostaMateus\Mautic\Observability\Events\AuthenticationCompleted));
            check(count($auth) === 5
                && $auth[ 2 ]->authenticationAction === \CostaMateus\Mautic\Observability\Enums\AuthenticationAction::TokenReused
                && $auth[ 3 ]->authenticationAction === \CostaMateus\Mautic\Observability\Enums\AuthenticationAction::TokenInvalidated
                && $auth[ 4 ]->authenticationAction === \CostaMateus\Mautic\Observability\Enums\AuthenticationAction::TokenReissued,
                'Token invalidation and reissue were not distinguished');
            $isolated[ 'config' ]->set('mautic.observability.observe_fakes', true);
            $manager->fake([ 'GET contacts' => $manager->response('', 401) ]);
            $manager->requestOn('service', 'GET', 'contacts');
            $afterFake = array_values(array_filter($observer->events, static fn ($event) =>
                $event instanceof \CostaMateus\Mautic\Observability\Events\AuthenticationCompleted));
            check(count($afterFake) === 5 && count($transport->calls) === 6, 'Simulated OAuth operation triggered actual authentication');
        } finally {
            Application::setInstance($app);
        }
    };

    $tests[ 'advanced HTTP preserves wire semantics and bounds decoded physical responses' ] = static function () use ($app, $address) {
        config([ 'mautic.connections.advanced' => [
            'version' => 'BasicAuth', 'username' => 'fixture', 'password' => 'fixture',
            'baseUrl' => 'http://'.$address.'/advanced', 'http' => [ 'max_response_bytes' => 512 ],
        ] ]);
        $manager = $app->make('mautic');
        $previous = $manager->getDefaultConnection();
        $manager->setDefaultConnection('advanced');
        $base = $manager->http()->withQueryParameters([ 'nested' => [ 'old' => 1 ], 'zero' => 0, 'false' => false, 'empty' => '', 'omit' => null ]);
        $manager->setDefaultConnection($previous);
        $result = $base->get('echo', [ 'nested' => [ 'new' => 2 ] ])->json();
        check($result->query->nested == (object) [ 'new' => '2' ] && $result->query->zero === '0'
            && $result->query->false === '0' && $result->query->empty === '' && !isset($result->query->omit)
            && $result->body === '', 'Advanced query or connection selection changed');
        check($base->head('echo')->hasBody() === false, 'HEAD exposed a response body');
        foreach ([ 'post', 'put', 'patch', 'delete' ] as $method) {
            $response = $base->withJsonBody(null)->$method('echo');
            check($response->json()->body === 'null' && $response->method() === strtoupper($method)
                && $response->header('Set-Cookie') === null && count($response->headerValues('Cache-Control')) === 2,
                'JSON body or response metadata changed');
        }
        check($base->send('post', 'echo', [ 'x' => 'a b' ])->json()->form->x === 'a b', 'Form body changed');
        foreach ([ 'null', 'false', '0', '"text"', '[]', '{}' ] as $json) {
            $value = $base->get('json-value', [ 'value' => $json ]);
            check($value->isJson() && json_encode($value->json()) === $json, 'JSON root type changed');
        }
        $response = $base->get('json-value', [ 'value' => '{"success":false,"item":{"id":1}}' ]);
        $response->json()->item->id = 2;
        check($response->json()->item->id === 1 && $response->json()->success === false, 'Response shape or immutability changed');
        $queryValue = 'original';
        $snapshot = $base->withQueryParameters([ 'nested' => [ 'ref' => &$queryValue ] ]);
        $queryValue = 'modified';
        check($snapshot->get('echo')->json()->query->nested->ref === 'original', 'Builder retained a mutable query reference');
        check(strlen($base->get('bytes', [ 'size' => 512 ])->body()) === 512, 'Exact-size body rejected');
        foreach ([ 'bytes', 'compressed', 'chunked' ] as $endpoint) {
            try {
                $base->get($endpoint, [ 'size' => 513 ]);
                throw new RuntimeException('Oversized physical response accepted');
            } catch (\CostaMateus\Mautic\Exceptions\ResponseSizeExceededException $error) {
                check($error->getStatusCode() === 200, 'Response size failure lost HTTP status');
            }
        }
        try {
            $base->get('broken');
            throw new RuntimeException('Invalid JSON accepted');
        } catch (\CostaMateus\Mautic\Exceptions\InvalidResponseException) {
        }
        try {
            $base->timeout(0.025)->get('slow');
            throw new RuntimeException('Physical timeout was not applied');
        } catch (\CostaMateus\Mautic\Exceptions\TimeoutException $error) {
            check($error->getPrevious() === null, 'Physical timeout attached a sensitive cause');
        }
        foreach ([ 'https://example.test/path', '//example.test', 'a/../b', 'a/%2e/b', 'a?query=1', 'a#b' ] as $endpoint) {
            try {
                $base->get($endpoint);
                throw new RuntimeException('Invalid endpoint accepted');
            } catch (\CostaMateus\Mautic\Exceptions\ConfigurationException) {
            }
        }
        foreach ([ 'aUtHoRiZaTiOn' => 'invalid', 'X-Original-Method' => 'DELETE', 'Example' => "first\r\nsecond" ] as $name => $value) {
            try {
                $base->withHeaders([ $name => $value ]);
                throw new RuntimeException('Unsafe header accepted');
            } catch (\CostaMateus\Mautic\Exceptions\ConfigurationException) {
            }
        }
    };

    $tests[ 'advanced HTTP retries only eligible operations within the same budget' ] = static function () use ($app) {
        $time = 0;
        $delays = [];
        $executor = new \CostaMateus\Mautic\Http\AdvancedHttp(
            clock: static function () use (&$time) { return $time; },
            sleep: static function ($delay) use (&$time, &$delays) { $time += $delay; $delays[] = $delay; },
            jitter: static fn ($minimum, $maximum) => $maximum,
            wallClock: static fn () => 1700000000,
        );
        $transport = new class implements \CostaMateus\Mautic\Contracts\BoundedHttpTransportInterface {
            public array $statuses = [ 503, 429, 200, 503 ];
            public int $attempts = 0;
            public string $retryAfter = '1';
            public function send(\Psr\Http\Message\RequestInterface $request, \CostaMateus\Mautic\Http\TransportOptions $options): \Psr\Http\Message\ResponseInterface
            {
                $this->attempts++;
                $status = array_shift($this->statuses);
                if ($status < 100) {
                    throw new \GuzzleHttp\Exception\ConnectException('fixture private', $request, null, [ 'errno' => $status ]);
                }
                return new \GuzzleHttp\Psr7\Response($status, $status === 429 ? [ 'Retry-After' => $this->retryAfter ] : []);
            }
        };
        $manager = new Mautic($app[ 'config' ], new MauticFactory($transport), $executor);
        check($manager->on('advanced')->http()->retry(3)->get('echo')->status() === 200
            && $delays === [ 250, 1000 ] && $transport->attempts === 3, 'Retry order or delay changed');
        try {
            $manager->on('advanced')->http()->retry(3)->post('echo');
            throw new RuntimeException('Explicit write retry accepted');
        } catch (\CostaMateus\Mautic\Exceptions\ConfigurationException) {
            check($transport->attempts === 3, 'Write replay reached the transport');
        }
        try {
            $manager->on('advanced')->http()->get('echo');
            throw new RuntimeException('HTTP 503 accepted');
        } catch (\CostaMateus\Mautic\Exceptions\ServerException) {
            check($transport->attempts === 4, 'Default request retried');
        }
        $pending = $manager->on('advanced')->http();
        foreach ([ 429, 502, 503, 504 ] as $status) {
            $transport->statuses = [ $status, 200 ];
            check($pending->retry(2)->get('echo')->status() === 200 && $transport->statuses === [], 'Eligible response was not retried');
        }
        $transport->retryAfter = gmdate('D, d M Y H:i:s \G\M\T', 1700000002);
        $transport->statuses = [ 429, 200 ];
        $pending->retry(2)->get('echo');
        check(end($delays) === 2000, 'HTTP-date Retry-After was not respected');
        $transport->statuses = [ 28, 7, 200 ];
        check($pending->retry(3)->get('echo')->status() === 200 && $transport->statuses === [], 'Transient failures were not retried');
        $transport->statuses = [ 60, 200 ];
        try {
            $pending->retry(3)->get('echo');
            throw new RuntimeException('TLS failure was retried');
        } catch (\CostaMateus\Mautic\Exceptions\TransportException $failure) {
            check($transport->statuses === [ 200 ] && $failure->getPrevious() === null, 'TLS handling leaked or replayed the request');
        }
        foreach ([ 400, 401, 403, 404, 422, 500 ] as $status) {
            $transport->statuses = [ $status, 200 ];
            try {
                $pending->retry(2)->get('echo');
                throw new RuntimeException('Ineligible response retried');
            } catch (\CostaMateus\Mautic\Exceptions\MauticException $failure) {
                check($failure->getStatusCode() === $status && $transport->statuses === [ 200 ], 'Unexpected retry or HTTP status');
            }
        }
        config([ 'mautic.connections.advanced.http.retry' => [ 'enabled' => true, 'max_elapsed_ms' => 100 ] ]);
        $transport->statuses = [ 429, 200 ];
        try {
            $pending->get('echo');
            throw new RuntimeException('Retry-After exceeded the budget');
        } catch (\CostaMateus\Mautic\Exceptions\RateLimitException $failure) {
            check($transport->statuses === [ 200 ] && $failure->getStatusCode() === 429, 'Budget lost the final rate limit error');
            foreach ([ static fn () => $pending->post('echo'), static fn () => $pending->withoutRetries()->get('echo') ] as $call) {
                $transport->statuses = [ 503, 200 ];
                try {
                    $call();
                    throw new RuntimeException('Disabled or inherited write retry replayed');
                } catch (\CostaMateus\Mautic\Exceptions\ServerException) {
                    check($transport->statuses === [ 200 ], 'A forbidden retry was sent');
                }
            }
        } finally {
            config([ 'mautic.connections.advanced.http.retry' => [] ]);
        }
        $unsupported = new Mautic($app[ 'config' ], new MauticFactory(
            new \CostaMateus\Mautic\Http\Transport\GuzzleTransport(new \GuzzleHttp\Client()),
        ));
        try {
            $unsupported->on('advanced')->http()->get('echo');
            throw new RuntimeException('Unverified bounded client accepted');
        } catch (\CostaMateus\Mautic\Exceptions\ConfigurationException) {
        }
    };

    $tests[ 'advanced Client Credentials invalidates after 401 without replaying or invalidating on 403' ] = static function () use ($app) {
        $transport = new class implements \CostaMateus\Mautic\Contracts\BoundedHttpTransportInterface {
            public int $issued = 0;
            public array $bearers = [];
            public bool $interrupted = false;

            public function send(#[\SensitiveParameter] \Psr\Http\Message\RequestInterface $request,
                \CostaMateus\Mautic\Http\TransportOptions $options): \Psr\Http\Message\ResponseInterface
            {
                if (str_ends_with($request->getUri()->getPath(), '/token')) {
                    $this->issued++;
                    return new \GuzzleHttp\Psr7\Response(200, [], json_encode([
                        'access_token' => 'fixture-'.$this->issued, 'token_type' => 'Bearer', 'expires_in' => 3600,
                    ]));
                }
                $this->bearers[] = $request->getHeaderLine('Authorization');
                $status = match (count($this->bearers)) { 1 => 401, 2 => 403, default => 200 };
                if ($status === 401 && $this->interrupted) {
                    throw new \GuzzleHttp\Exception\ConnectException('Interrupted after response headers', $request, null,
                        [ 'errno' => 28, 'http_code' => 401 ]);
                }
                return new \GuzzleHttp\Psr7\Response($status);
            }
        };
        $app[ 'config' ]->set('mautic.connections.advanced_service', [
            'version' => 'OAuth2', 'grant_type' => 'client_credentials', 'baseUrl' => 'https://example.test',
            'clientKey' => 'fixture', 'clientSecret' => 'fixture',
        ]);
        foreach ([ false, true ] as $interrupted) {
            $fixture = clone $transport;
            $fixture->interrupted = $interrupted;
            $manager = new Mautic($app[ 'config' ], new MauticFactory($fixture));
            $request = $manager->on('advanced_service')->http()->retry(3);
            foreach ([ 401, 403 ] as $status) {
                try {
                    $request->get('contacts');
                    throw new RuntimeException('Authentication failure replayed');
                } catch (\CostaMateus\Mautic\Exceptions\MauticException $failure) {
                    check($failure->getStatusCode() === $status, 'Authentication error status changed');
                }
            }
            check($request->get('contacts')->status() === 200 && $fixture->issued === 2
                && $fixture->bearers === [ 'Bearer fixture-1', 'Bearer fixture-2', 'Bearer fixture-2' ], 'Client Credentials policy changed');
        }
    };

    $tests[ 'file transfers use the default streaming transport and preserve caller resources' ] = static function () use ($app, $address) {
        $app[ 'config' ]->set('mautic.connections.transfers', [
            'version' => 'BasicAuth', 'username' => 'fixture', 'password' => 'fixture', 'baseUrl' => 'http://'.$address.'/advanced',
        ]);
        $originalObservation = config('mautic.observability');
        config([ 'mautic.observability' => [ 'enabled' => true, 'connections' => [ 'transfers' => 'files' ] ] ]);
        $observer = new class implements \CostaMateus\Mautic\Observability\Contracts\ObservationObserverInterface {
            public array $events = [];
            public function observe(\CostaMateus\Mautic\Observability\Events\OperationCompleted|\CostaMateus\Mautic\Observability\Events\TransportAttemptCompleted|\CostaMateus\Mautic\Observability\Events\AuthenticationCompleted $event): void
            {
                $this->events[] = $event;
            }
        };
        $app->instance('test.transfer.observer', $observer);
        $app->make(\CostaMateus\Mautic\Observability\ObserverDispatcher::class)->register('test.transfer.observer');
        $http = $app->make('mautic')->on('transfers')->http();
        $resource = fopen('php://temp', 'w+b');
        fwrite($resource, 'skipfixture');
        fseek($resource, 4);
        $destination = sys_get_temp_dir().'/mautic-2c-'.bin2hex(random_bytes(12));
        try {
            $upload = $http->attach('file[]', $resource, 'fixture.txt', 'text/plain')
                ->attach('file[]', "second\x00file")->post('multipart', [ 'nested' => [ 'enabled' => false, 'empty' => null ] ]);
            check($upload->json()->files === [ 'fixture', "second\x00file" ] && $upload->json()->form->nested->enabled === '0'
                && $upload->json()->form->nested->empty === '' && is_resource($resource) && feof($resource),
                'Multipart framing, form data or borrowed cursor changed');
            $pipe = popen(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg("echo 'pipe fixture';"), 'r');
            check(is_resource($pipe), 'Cannot open the native pipe fixture');
            try {
                $upload = $http->attach('file[]', $pipe)->post('multipart');
                check($upload->json()->files === [ 'pipe fixture' ] && is_resource($pipe),
                    'Multipart failed to read or preserve the native pipe');
            } finally {
                pclose($pipe);
            }
            $download = $http->download('bytes', $destination, 64);
            check($download->bytes() === 64 && file_get_contents($destination) === str_repeat('x', 64), 'Downloaded bytes changed');
            try {
                $http->download('bytes', $destination, 64);
                throw new RuntimeException('Download overwrote an existing file');
            } catch (\CostaMateus\Mautic\Exceptions\FileTransferException) {}
            check(file_get_contents($destination) === str_repeat('x', 64), 'Original download was not preserved');
            $replacement = $http->withQueryParameters([ 'size' => 17 ])->download('compressed', $destination, 17, true);
            check($replacement->bytes() === 17 && file_get_contents($destination) === str_repeat('x', 17), 'Compressed replacement failed');
            foreach ([
                static fn () => $http->download('echo', $destination, overwrite: true),
                static fn () => $http->validateZip()->download('bytes', $destination, overwrite: true),
                static fn () => $http->attach('file', 'too large')->maxUploadBytes(1)->post('multipart'),
            ] as $reject) {
                try {
                    $reject();
                    throw new RuntimeException('An invalid transfer was accepted');
                } catch (\CostaMateus\Mautic\Exceptions\FileTransferException) {
                    check(file_get_contents($destination) === str_repeat('x', 17), 'Failed transfer replaced a previous file');
                }
            }
            $json = $http->allowJson()->withQueryParameters([ 'value' => '{"fixture":true}' ])
                ->download('json-value', $destination, overwrite: true);
            check($json->bytes() === 16 && file_get_contents($destination) === '{"fixture":true}', 'JSON file changed during transfer');
            $small = \GuzzleHttp\Psr7\Utils::streamFor('untouched');
            $unknown = \GuzzleHttp\Psr7\FnStream::decorate($small, [
                'getSize' => static fn () => null,
                'isSeekable' => static fn () => false,
            ]);
            try {
                $http->attach('first', $unknown)->attach('second', str_repeat('z', 1024))
                    ->maxUploadBytes(512)->post('multipart');
                throw new RuntimeException('An oversized known part reached the server');
            } catch (\CostaMateus\Mautic\Exceptions\UploadSizeExceededException) {
                check($small->tell() === 0, 'Early multipart validation consumed the unknown source');
            }
            if (extension_loaded('zip')) {
                $source = $destination.'.zip';
                $archive = new \ZipArchive();
                check($archive->open($source, \ZipArchive::CREATE | \ZipArchive::EXCL) === true, 'Cannot create ZIP fixture');
                try {
                    $archive->addFromString('fixture.txt', 'synthetic fixture');
                    $archive->close();
                    $bytes = file_get_contents($source);
                    $zip = $http->validateZip()->withQueryParameters([ 'bytes' => base64_encode($bytes) ]);
                    check($zip->download('archive', $destination, overwrite: true)->bytes() === strlen($bytes)
                        && file_get_contents($destination) === $bytes, 'ZIP validation changed the published bytes');
                    try {
                        $zip->withQueryParameters([ 'bytes' => base64_encode(substr($bytes, 0, -12)) ])
                            ->download('archive', $destination, overwrite: true);
                        throw new RuntimeException('A truncated archive was published');
                    } catch (\CostaMateus\Mautic\Exceptions\InvalidArchiveException) {
                        check(file_get_contents($destination) === $bytes, 'Invalid ZIP replaced the original');
                    }
                } finally {
                    if (is_file($source)) {
                        unlink($source);
                    }
                }
            }
            $operations = array_values(array_filter($observer->events, static fn ($event) =>
                $event instanceof \CostaMateus\Mautic\Observability\Events\OperationCompleted));
            $types = array_map(static fn ($event) => $event->operationType->value, $operations);
            check(in_array('upload', $types, true) && in_array('download', $types, true), 'File transfer operations were not observed');
            check(count(array_filter($operations, static fn ($event) => $event->outcome === \CostaMateus\Mautic\Observability\Enums\Outcome::Failure)) > 0,
                'File transfer failures were not observed');
            ob_start();
            var_dump($observer->events);
            $debug = ob_get_clean();
            foreach ([ $debug, serialize($observer->events), json_encode($observer->events, JSON_THROW_ON_ERROR) ] as $representation) {
                check(!str_contains($representation, $destination) && !str_contains($representation, 'fixture.txt')
                    && !str_contains($representation, 'skipfixture'), 'File path or content escaped observation data');
            }
        } finally {
            config([ 'mautic.observability' => $originalObservation ]);
            fclose($resource);
            if (is_file($destination)) {
                unlink($destination);
            }
        }
    };

    $tests[ 'request fakes intercept preexisting builders without authentication' ] = static function () use ($app) {
        $config = new Repository([ 'mautic' => [
            'default' => 'synthetic',
            'connections' => [
                'synthetic' => [ 'version' => 'OAuth2' ],
                'second' => [ 'version' => 'BasicAuth' ],
            ],
        ] ]);
        $factory = new class extends MauticFactory {
            public function boundedTransport(): \CostaMateus\Mautic\Contracts\BoundedHttpTransportInterface
            {
                throw new RuntimeException('Fake attempted to resolve the real transport');
            }
            public function latestToken(array $config): ?\CostaMateus\Mautic\Models\MauticConsumer
            {
                throw new RuntimeException('Fake attempted to look up a real token');
            }
        };
        $manager = new \CostaMateus\Mautic\Mautic($config, $factory);
        $http = $manager->httpFor('synthetic');
        $fake = $manager->fake([
            'GET contacts/123' => $manager->sequence([ $manager->response('', 503), $manager->jsonResponse([ 'id' => 123 ]) ]),
        ]);
        check($http->retry(2)->get('contacts/123')->json()->id === 123, 'Fake retry did not return the configured JSON');
        $fake->assertSentCount(2);
        $fake->assertSequencesAreEmpty();
        $records = $fake->recorded();
        check($records[ 0 ]->operationId() === $records[ 1 ]->operationId() && $records[ 1 ]->attempt() === 2, 'Retries were not correlated');
        $fake->when('GET', 'contacts/*', $manager->jsonResponse([ 'contact' => [ 'id' => 321 ] ]));
        $fake->forConnection('synthetic')->when('GET', 'contacts/321', $manager->jsonResponse([ 'contact' => [ 'id' => 321 ] ]));
        check($manager->contacts()->get(321)->data('id') === 321, 'Typed normalization changed');
        check($manager->request('GET', 'contacts/321')[ 'contact' ][ 'id' ] === 321, 'Legacy normalization changed');
        try {
            $http->get('unmatched');
            throw new RuntimeException('Unmatched operation did not fail');
        } catch (\CostaMateus\Mautic\Exceptions\UnmatchedFakeRequestException) {}
        $fake->assertSentCount(5);
        $fake->when('GET', 'private', function (\CostaMateus\Mautic\Testing\RecordedRequest $request) use ($manager) {
            check($request->query() === [ 'page' => '1' ], 'Sensitive query data was retained');
            try {
                $manager->restore();
                throw new RuntimeException('The fake was restored during dispatch');
            } catch (LogicException) {}
            return $manager->failedTimeout();
        });
        try {
            $http->get('private', [ 'page' => 1, 'access_token' => 'private' ]);
            throw new RuntimeException('Simulated timeout was ignored');
        } catch (\CostaMateus\Mautic\Exceptions\TimeoutException) {}
        try {
            $manager->requireRealAuthorization();
            throw new RuntimeException('Simulated OAuth administration was allowed');
        } catch (\CostaMateus\Mautic\Exceptions\MauticException) {}
        $fake->when('GET', 'unauthorized', $manager->sequence([ $manager->response('', 401), $manager->response('next') ]));
        try {
            $http->retry(2)->get('unauthorized');
            throw new RuntimeException('Simulated HTTP 401 replayed or returned success');
        } catch (\CostaMateus\Mautic\Exceptions\AuthenticationException) {}
        check($http->get('unauthorized')->body() === 'next', 'Simulated HTTP 401 consumed the next response');
        $fake->when('GET', 'bad-response', static fn () => null);
        try {
            $http->get('bad-response');
            throw new RuntimeException('An invalid fake callback was accepted');
        } catch (LogicException) {}
        try {
            $http->get('contacts/123');
            throw new RuntimeException('A consumed fake sequence fell back to a wildcard');
        } catch (\CostaMateus\Mautic\Exceptions\ExhaustedFakeSequenceException) {}
        $fake->assertSentCount(10);
        $fake->forConnection('second')->when('*', 'contacts/*', $manager->jsonResponse([ 'id' => 654 ]));
        check($manager->requestOn('second', 'GET', 'contacts/123')[ 'id' ] === 654, 'Connection-specific wildcard precedence changed');
        $fake->forConnection('second')->assertSentCount(1);
        $fake->when('GET', 'overlap/*', $manager->response())->when('GET', 'overlap/a*', $manager->response());
        try {
            $http->get('overlap/abc');
            throw new RuntimeException('Ambiguous rules were silently ordered');
        } catch (LogicException) {}
        $other = new \CostaMateus\Mautic\Mautic($config, $factory);
        $other->fake()->assertNothingSent();
        $manager->fake()->assertNothingSent();
        $manager->restore();
        $routeManager = $app->make('mautic');
        $routeManager->fake();
        try {
            $controller = new \CostaMateus\Mautic\Http\Controllers\MauticController();
            foreach ([ '', '?state=fixture&code=fixture' ] as $query) {
                check($controller->initiateApplication(Request::create('/mautic/application/register'.$query))->getStatusCode() === 400,
                    'The fake allowed OAuth administration through the registration controller');
            }
            $routeManager->assertNothingSent();
        } finally {
            $routeManager->restore();
        }
    };

    $tests[ 'request fakes stream uploads and safely publish fixture downloads' ] = static function () {
        $config = new Repository([ 'mautic' => [
            'default' => 'fixtures',
            'connections' => [ 'fixtures' => [ 'version' => 'BasicAuth' ] ],
        ] ]);
        $manager = new Mautic($config, new MauticFactory());
        $fixture = tempnam(sys_get_temp_dir(), 'mautic-fake-');
        $destination = $fixture.'.download';
        $borrowed = fopen('php://temp', 'w+b');
        fwrite($borrowed, 'skipfixture');
        fseek($borrowed, 4);
        try {
            file_put_contents($fixture, "fixture\x00");
            $manager->fake([
                'POST upload' => function (\CostaMateus\Mautic\Testing\RecordedRequest $request) use ($manager) {
                    check($request->format() === 'multipart' && $request->data() === [ 'name' => 'fixture' ], 'Multipart recording exposed sensitive data');
                    check($request->attachments()[ 0 ][ 'filename' ] === 'fixture.txt', 'Attachment metadata missing');
                    return $manager->jsonResponse([ 'ok' => true ]);
                },
                'GET download' => $manager->fileResponse($fixture),
            ]);
            check($manager->http()->attach('file', $borrowed, 'fixture.txt')
                ->post('upload', [ 'name' => 'fixture', 'token' => 'private' ])->json()->ok, 'Fake upload failed');
            check(is_resource($borrowed) && feof($borrowed), 'The fake did not consume and preserve the borrowed stream');
            check($manager->http()->download('download', $destination, 8)->bytes() === 8
                && file_get_contents($destination) === "fixture\x00", 'Fake download binary content changed');
            try {
                $manager->http()->download('download', $destination, 7, true);
                throw new RuntimeException('Fake download exceeded its byte limit');
            } catch (\CostaMateus\Mautic\Exceptions\ResponseSizeExceededException) {
                check(file_get_contents($destination) === "fixture\x00", 'Failed fake download replaced the destination');
            }
            $manager->assertSentCount(3);
            if (extension_loaded('zip')) {
                $archive = new ZipArchive();
                check($archive->open($fixture, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'Cannot open fake ZIP fixture');
                $archive->addFromString('entry.txt', 'synthetic');
                $archive->close();
                check($manager->http()->validateZip()->download('download', $destination, overwrite: true)->bytes() === filesize($fixture),
                    'Fake ZIP did not pass real archive validation');
            } else {
                try {
                    $manager->http()->validateZip()->download('download', $destination, overwrite: true);
                    throw new RuntimeException('Fake ZIP validation ignored the required extension');
                } catch (\CostaMateus\Mautic\Exceptions\FileTransferException) {
                    $manager->assertSentCount(3);
                }
            }
        } finally {
            fclose($borrowed);
            foreach ([ $fixture, $destination ] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    };

    $tests[ 'simulated file transfers reject HTTP 401 without replay or authentication side effects' ] = static function () {
        $config = new Repository([ 'mautic' => [
            'default' => 'oauth',
            'http' => [ 'retry' => [ 'enabled' => true ] ],
            'connections' => [
                'oauth' => [ 'version' => 'OAuth2' ],
                'service' => [ 'version' => 'OAuth2', 'grant_type' => 'client_credentials' ],
            ],
        ] ]);
        $factory = new class extends MauticFactory {
            public function boundedTransport(): \CostaMateus\Mautic\Contracts\BoundedHttpTransportInterface
            {
                throw new RuntimeException('A simulated transfer requested a physical transport');
            }
            public function latestToken(array $config): ?\CostaMateus\Mautic\Models\MauticConsumer
            {
                throw new RuntimeException('A simulated transfer queried OAuth storage');
            }
            public function renew(array $config): \CostaMateus\Mautic\Models\MauticConsumer|array|null
            {
                throw new RuntimeException('A simulated transfer attempted OAuth renewal');
            }
            public function withClientCredentials(array $config, callable $operation)
            {
                throw new RuntimeException('A simulated transfer attempted token acquisition or invalidation');
            }
            public function forgetClientCredentials(string $name): void
            {
                throw new RuntimeException('A simulated transfer attempted token invalidation');
            }
        };
        $manager = new Mautic($config, $factory);
        $directory = sys_get_temp_dir().'/mautic-401-'.bin2hex(random_bytes(12));
        check(mkdir($directory, 0700), 'Cannot create the transfer fixture directory');
        $source = $directory.'/source.txt';
        $destination = $directory.'/destination.txt';
        $secret = 'synthetic-private-value';
        $borrowed = fopen('php://temp', 'w+b');
        fwrite($borrowed, 'skip'.$secret);
        fseek($borrowed, 4);
        $reject = static function (callable $operation) use ($secret): void {
            try {
                $operation();
                throw new RuntimeException('A simulated 401 was accepted or replayed');
            } catch (\CostaMateus\Mautic\Exceptions\AuthenticationException $failure) {
                check($failure->getStatusCode() === 401 && !str_contains($failure->getMessage(), $secret),
                    'A simulated 401 changed classification or exposed its error body');
            }
        };
        try {
            file_put_contents($source, $secret);
            $next = $manager->response('next fixture');
            $fake = $manager->fake([
                'POST upload' => $manager->sequence([ $manager->response($secret, 401), $next ]),
            ]);
            $upload = $manager->http()->attach('borrowed', $borrowed, 'borrowed.txt')->attachFile('owned', $source);
            $reject(static fn () => $upload->post('upload', [ 'access_token' => $secret ]));
            $fake->assertSentCount(1);
            $record = $fake->recorded()[ 0 ];
            check($record->attempt() === 1 && $record->data() === [] && count($record->attachments()) === 2
                && !str_contains(print_r($record, true), $secret), 'Upload recording exposed credentials or reported a replay');
            check(is_resource($borrowed) && ftell($borrowed) === 4 + strlen($secret) && feof($borrowed),
                'A rejected upload closed or rewound the borrowed stream');
            if (is_dir('/proc/self/fd')) {
                foreach (glob('/proc/self/fd/*') as $descriptor) {
                    check(!is_link($descriptor) || @readlink($descriptor) !== $source, 'The package-owned upload file remained open');
                }
            }
            check(unlink($source), 'The package-owned upload file could not be removed');
            check($manager->http()->asMultipart()->post('upload')->body() === 'next fixture', 'The upload consumed another sequence entry');
            $fake->assertSequencesAreEmpty();

            foreach ([ false, true ] as $overwrite) {
                if ($overwrite) {
                    file_put_contents($destination, 'original fixture');
                }
                $fake = $manager->fake([
                    'GET download' => $manager->sequence([
                        static function () use ($manager, $directory, $secret) {
                            check(count(glob($directory.'/.mautic-*.part')) === 1, 'The download temporary was not opened');
                            return $manager->response($secret, 401);
                        },
                        $next,
                    ]),
                ]);
                $http = $manager->on('service')->http();
                $reject(static fn () => $http->download('download', $destination, overwrite: $overwrite));
                $fake->assertSentCount(1);
                $fake->assertSent(static fn ($record) => $record->isDownload() && $record->attempt() === 1);
                check(glob($directory.'/.mautic-*.part') === [], 'The failed download left a temporary file');
                check($overwrite ? file_get_contents($destination) === 'original fixture' : !file_exists($destination),
                    'A rejected download published its error body or changed the original destination');
                check($http->get('download')->body() === 'next fixture', 'The download consumed another sequence entry');
                $fake->assertSequencesAreEmpty();
            }
        } finally {
            fclose($borrowed);
            foreach ([ $source, $destination ] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
            rmdir($directory);
        }
    };

    $tests[ 'observability catalog exposes only explicitly approved connection aliases' ] = static function () use ($app): void {
        $config = $app[ 'config' ];
        $original = $config->get('mautic');
        try {
            $config->set('mautic', [
                'default' => 'private-name',
                'connections' => [
                    'private-name' => [
                        'version' => 'BasicAuth',
                        'username' => 'CANARY-username',
                        'password' => 'CANARY-password',
                        'baseUrl' => 'https://CANARY-host.invalid',
                    ],
                    'service' => [
                        'version' => 'OAuth2',
                        'grant_type' => 'client_credentials',
                        'clientKey' => 'CANARY-client',
                        'clientSecret' => 'CANARY-secret',
                    ],
                    'hidden' => [ 'version' => 'OAuth2' ],
                    'duplicate-a' => [ 'version' => 'OAuth2' ],
                    'duplicate-b' => [ 'version' => 'BasicAuth' ],
                    'invalid' => [ 'version' => 'OAuth2' ],
                ],
                'observability' => [
                    'enabled' => false,
                    'connections' => [
                        'private-name' => 'primary',
                        'service' => 'automation',
                        'duplicate-a' => 'duplicate',
                        'duplicate-b' => 'duplicate',
                        'invalid' => 'bad/alias',
                    ],
                ],
            ]);
            $catalog = $app->make(\CostaMateus\Mautic\Observability\Contracts\ConnectionCatalogInterface::class);
            check($catalog->connections() === [], 'Disabled observability disclosed connections');
            $config->set('mautic.observability.enabled', true);
            $descriptors = $catalog->connections();
            check(count($descriptors) === 2, 'Invalid, unmapped or duplicate aliases were exposed');
            $byId = [];
            foreach ($descriptors as $descriptor) {
                $item = json_decode(json_encode($descriptor, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
                $byId[ $item[ 'connection_id' ] ] = $item;
            }
            check($byId[ 'primary' ] === [
                'connection_id' => 'primary',
                'authentication_method' => 'basic',
                'is_default' => true,
            ], 'Basic connection descriptor leaked or misclassified fields');
            check($byId[ 'automation' ] === [
                'connection_id' => 'automation',
                'authentication_method' => 'client_credentials',
                'is_default' => false,
            ], 'Client Credentials descriptor leaked or misclassified fields');
            check(!str_contains(serialize($descriptors), 'CANARY') && !str_contains(serialize($descriptors), 'private-name'),
                'Secret or raw connection name escaped the catalog');
        } finally {
            $config->set('mautic', $original);
        }
    };

    $tests[ 'observation events are immutable and isolated from failing or recursive consumers' ] = static function () use ($app): void {
        $config = $app[ 'config' ];
        $original = $config->get('mautic');
        try {
            $config->set('mautic.observability.enabled', true);
            $connection = new \CostaMateus\Mautic\Observability\Data\ConnectionDescriptor(
                'primary', \CostaMateus\Mautic\Observability\Enums\AuthenticationMethod::Basic, true);
            $event = new \CostaMateus\Mautic\Observability\Events\OperationCompleted(
                $connection, '123e4567-e89b-42d3-a456-426614174000',
                \CostaMateus\Mautic\Observability\Enums\Source::Real, 10,
                \CostaMateus\Mautic\Observability\Enums\OperationType::Legacy,
                \CostaMateus\Mautic\Observability\Enums\Resource::Generic,
                \CostaMateus\Mautic\Observability\Enums\HttpMethod::Get,
                \CostaMateus\Mautic\Observability\Enums\Outcome::Success, 200, null, 1);
            $serialized = json_decode(json_encode($event, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
            check(count($serialized) === 15 && $serialized[ 'schema_version' ] === 1
                && $serialized[ 'connection_id' ] === 'primary' && $serialized[ 'http_status' ] === 200
                && $serialized[ 'source' ] === 'real', 'Unexpected observation schema');
            check((new ReflectionClass($event))->isReadOnly(), 'Event is mutable');
            $dispatcher = new \CostaMateus\Mautic\Observability\ObserverDispatcher($app, $config);
            $observer = new class($dispatcher, $event) implements \CostaMateus\Mautic\Observability\Contracts\ObservationObserverInterface {
                public int $count = 0;
                public function __construct(private object $dispatcher, private object $event) {}
                public function observe(\CostaMateus\Mautic\Observability\Events\OperationCompleted|\CostaMateus\Mautic\Observability\Events\TransportAttemptCompleted|\CostaMateus\Mautic\Observability\Events\AuthenticationCompleted $event): void
                {
                    $this->count++;
                    $this->dispatcher->dispatch($this->event);
                    throw new RuntimeException('CANARY-exception');
                }
            };
            $recipient = new class implements \CostaMateus\Mautic\Observability\Contracts\ObservationObserverInterface {
                public int $count = 0;
                public function observe(\CostaMateus\Mautic\Observability\Events\OperationCompleted|\CostaMateus\Mautic\Observability\Events\TransportAttemptCompleted|\CostaMateus\Mautic\Observability\Events\AuthenticationCompleted $event): void
                {
                    $this->count++;
                }
            };
            $app->instance('test.observer.throwing', $observer);
            $app->instance('test.observer.recipient', $recipient);
            $dispatcher->register('test.observer.throwing');
            $dispatcher->register('test.observer.recipient');
            $dispatcher->dispatch($event);
            check($observer->count === 1 && $recipient->count === 1, 'Consumer failure or recursion altered delivery');
            $config->set('mautic.observability.enabled', false);
            $dispatcher->dispatch($event);
            check($recipient->count === 1, 'Disabled observation delivered an event');
        } finally {
            $config->set('mautic', $original);
        }
    };

    $tests[ 'legacy observations report real status without exposing endpoints or interpreting JSON integers' ] = static function () use ($root, $app): void {
        $isolated = new Application($root);
        $isolated->instance('config', new Repository());
        $isolated->instance('files', new Filesystem());
        $transport = new class implements \CostaMateus\Mautic\Contracts\HttpTransportInterface {
            public int $calls = 0;
            public ?Closure $onSend = null;
            public function send(\Psr\Http\Message\RequestInterface $request, \CostaMateus\Mautic\Http\TransportOptions $options): \Psr\Http\Message\ResponseInterface
            {
                $this->calls++;
                ($this->onSend ?? static fn () => null)($request);
                return new \GuzzleHttp\Psr7\Response(200, [], '401');
            }
        };
        $observer = new class implements \CostaMateus\Mautic\Observability\Contracts\ObservationObserverInterface {
            public array $events = [];
            public function observe(\CostaMateus\Mautic\Observability\Events\OperationCompleted|\CostaMateus\Mautic\Observability\Events\TransportAttemptCompleted|\CostaMateus\Mautic\Observability\Events\AuthenticationCompleted $event): void
            {
                $this->events[] = $event;
            }
        };
        try {
            $isolated->instance(\CostaMateus\Mautic\Contracts\HttpTransportInterface::class, $transport);
            $isolated->register(MauticServiceProvider::class);
            $isolated[ 'config' ]->set('mautic.connections.basic', [
                'version' => 'BasicAuth', 'baseUrl' => 'https://example.test',
                'username' => 'CANARY-user', 'password' => 'CANARY-password',
            ]);
            $isolated[ 'config' ]->set('mautic.observability.connections', [ 'basic' => 'public-basic' ]);
            $isolated->instance('test.observer', $observer);
            $isolated->make(\CostaMateus\Mautic\Observability\ObserverDispatcher::class)->register('test.observer');
            $manager = $isolated->make('mautic');
            check($manager->requestOn('basic', 'GET', 'contacts/CANARY-id') === 401, 'Legacy return changed');
            check($observer->events === [], 'Disabled observations were emitted');
            $isolated[ 'config' ]->set('mautic.observability.enabled', true);
            check($manager->requestOn('basic', 'GET', 'contacts/CANARY-id') === 401, 'Legacy return changed');
            check(count($observer->events) === 2, 'Expected one transport attempt and one operation');
            [ $attempt, $operation ] = $observer->events;
            check($attempt instanceof \CostaMateus\Mautic\Observability\Events\TransportAttemptCompleted
                && $operation instanceof \CostaMateus\Mautic\Observability\Events\OperationCompleted
                && $attempt->operationId === $operation->operationId
                && $operation->httpStatus === 200 && $operation->attemptCount === 1
                && $operation->outcome === \CostaMateus\Mautic\Observability\Enums\Outcome::Success,
                'Actual HTTP status or correlation was lost');
            check(!str_contains(json_encode($observer->events, JSON_THROW_ON_ERROR), 'CANARY'), 'Sensitive data escaped observations');
            $manager->fake([ 'GET contacts/private' => $manager->response('401', 200) ]);
            $manager->requestOn('basic', 'GET', 'contacts/private');
            check(count($observer->events) === 2, 'Fake was observed without opt-in');
            $isolated[ 'config' ]->set('mautic.observability.observe_fakes', true);
            $manager->requestOn('basic', 'GET', 'contacts/private');
            check(count($observer->events) === 4
                && $observer->events[ 3 ]->source === \CostaMateus\Mautic\Observability\Enums\Source::Simulated
                && $transport->calls === 2, 'Fake observation called the real transport or lost its source'); 
            $observer->events = [];
            $manager->fake([ 'GET contacts/123' => $manager->jsonResponse([ 'invalid' => true ]) ]);
            try {
                $manager->on('basic')->contacts()->get(123);
                throw new RuntimeException('Malformed typed response was accepted');
            } catch (\CostaMateus\Mautic\Exceptions\InvalidResponseException) {}
            check(count($observer->events) === 2
                && $observer->events[ 0 ]->httpStatus === 200
                && $observer->events[ 1 ]->httpStatus === 200
                && $observer->events[ 1 ]->outcome === \CostaMateus\Mautic\Observability\Enums\Outcome::Failure
                && $observer->events[ 1 ]->errorCategory === \CostaMateus\Mautic\Observability\Enums\ErrorCategory::InvalidResponse,
                'Typed validation was not included in the operation outcome');

            $observer->events = [];
            $manager->fake([
                'GET retry' => $manager->sequence([ $manager->response('', 503), $manager->response('ok', 200) ]),
            ]);
            check($manager->httpFor('basic')->retry(2)->get('retry')->body() === 'ok', 'Retry result changed');
            check(count($observer->events) === 3 && $observer->events[ 0 ]->httpStatus === 503
                && $observer->events[ 1 ]->httpStatus === 200 && $observer->events[ 2 ]->attemptCount === 2
                && $observer->events[ 0 ]->operationId === $observer->events[ 2 ]->operationId
                && $observer->events[ 1 ]->operationId === $observer->events[ 2 ]->operationId,
                'Retries were not correlated to exactly one operation');
            foreach ([ 401 => 'authentication', 403 => 'authorization', 404 => 'not_found', 422 => 'validation', 429 => 'rate_limit', 503 => 'server' ] as $status => $category) {
                $observer->events = [];
                $manager->fake([ 'GET status' => $manager->response('', $status) ]);
                try {
                    $manager->httpFor('basic')->get('status');
                    throw new RuntimeException('Expected a failed HTTP operation');
                } catch (\CostaMateus\Mautic\Exceptions\MauticException) {}
                check(count($observer->events) === 2 && $observer->events[ 0 ]->httpStatus === $status
                    && $observer->events[ 1 ]->httpStatus === $status
                    && $observer->events[ 1 ]->errorCategory?->value === $category, 'HTTP error category was not preserved');
            }
            foreach ([ 'timeout' => $manager->failedTimeout(), 'transport' => $manager->failedConnection() ] as $category => $response) {
                $observer->events = [];
                $manager->fake([ 'GET failure' => $response ]);
                try {
                    $manager->httpFor('basic')->get('failure');
                    throw new RuntimeException('Expected transport failure');
                } catch (\CostaMateus\Mautic\Exceptions\MauticException) {}
                check(count($observer->events) === 2 && $observer->events[ 1 ]->httpStatus === null
                    && $observer->events[ 1 ]->errorCategory?->value === $category, 'Transport failure metadata was not preserved');
            }
            $observer->events = [];
            try {
                $manager->on('basic')->contacts()->get(0);
                throw new RuntimeException('Expected invalid resource input');
            } catch (InvalidArgumentException) {}
            check(count($observer->events) === 1 && $observer->events[ 0 ]->httpStatus === null
                && $observer->events[ 0 ]->outcome === \CostaMateus\Mautic\Observability\Enums\Outcome::Failure,
                'Typed local validation did not emit a terminal observation');

            $observer->events = [];
            $manager->restore();
            $isolated[ 'config' ]->set('mautic.connections.secondary', $isolated[ 'config' ]->get('mautic.connections.basic'));
            $isolated[ 'config' ]->set('mautic.observability.connections', [ 'basic' => 'public-basic', 'secondary' => 'public-secondary' ]);
            $transport->onSend = static function ($request) use ($manager): void {
                if (str_ends_with($request->getUri()->getPath(), '/outer')) {
                    $manager->requestOn('secondary', 'GET', 'inner');
                }
                if (str_ends_with($request->getUri()->getPath(), '/suspend')) {
                    Fiber::suspend();
                }
            };
            $manager->requestOn('basic', 'GET', 'outer');
            check(count($observer->events) === 4 && $observer->events[ 1 ]->connectionId === 'public-secondary'
                && $observer->events[ 3 ]->connectionId === 'public-basic'
                && $observer->events[ 1 ]->operationId !== $observer->events[ 3 ]->operationId,
                'Nested operations mixed observation contexts');
            $observer->events = [];
            $fiber = new Fiber(static fn () => $manager->requestOn('basic', 'GET', 'suspend'));
            $fiber->start();
            $manager->requestOn('secondary', 'GET', 'other');
            $fiber->resume();
            check(count($observer->events) === 4 && $observer->events[ 1 ]->connectionId === 'public-secondary'
                && $observer->events[ 3 ]->connectionId === 'public-basic'
                && $observer->events[ 1 ]->operationId !== $observer->events[ 3 ]->operationId,
                'Concurrent Fiber operations mixed observation contexts');

        } finally {
            Application::setInstance($app);
        }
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
            if ($e instanceof ErrorException) {
                $results[] = '  PHP diagnostic '.$e->getSeverity().' at '.$e->getFile().':'.$e->getLine();
            }
        }
    }
    echo implode(PHP_EOL, $results).PHP_EOL;
    echo count($tests).' checks, '.$failures.' failures; PHP '.PHP_VERSION.'; Laravel '.Application::VERSION.PHP_EOL;
    echo 'Known upstream diagnostics: '.array_sum($upstreamDiagnostics).PHP_EOL;
    foreach ($upstreamDiagnostics as $message => $count) {
        echo '  '.$count.' × '.$message.PHP_EOL;
    }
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
