<?php

namespace CostaMateus\Mautic\Factories;

use GuzzleHttp\Psr7\Request as HttpRequest;
use CostaMateus\Mautic\Contracts\HttpTransportInterface;
use CostaMateus\Mautic\Http\Transport\GuzzleTransport;
use CostaMateus\Mautic\Http\TransportOptions;
use Psr\Http\Message\ResponseInterface;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Illuminate\Support\Facades\Cache;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Exception\GuzzleException;
use CostaMateus\Mautic\Models\MauticConsumer;
use CostaMateus\Mautic\Exceptions\MauticException;
use Illuminate\Contracts\Cache\LockTimeoutException;
use CostaMateus\Mautic\Authentication\ClientCredentialsTokens;
use CostaMateus\Mautic\Observability\Enums\{AuthenticationAction, ErrorCategory, Outcome};
use CostaMateus\Mautic\Observability\ObservationRuntime;

class MauticFactory
{
    private ?ClientCredentialsTokens $clientCredentials = null;

    public function __construct(private ?HttpTransportInterface $transport = null, private ?\CostaMateus\Mautic\Observability\ObservationRuntime $observability = null) {}

    private function sendObservedRequest(HttpRequest $request, TransportOptions $options): ResponseInterface
    {
        $send = fn () => $this->transport()->send($request, $options);
        return $this->observability === null ? $send() : $this->observability->attempt($send);
    }

    private function transport(): HttpTransportInterface
    {
        return $this->transport ??= new GuzzleTransport();
    }

    /** @internal */
    public static function oauthGrant(array $config): string
    {
        $grant = array_key_exists('grant_type', $config) ? $config[ 'grant_type' ] : 'authorization_code';
        if (!in_array($grant, [ 'authorization_code', 'client_credentials' ], true)) {
            throw new InvalidArgumentException('Unsupported Mautic OAuth grant.');
        }

        return $grant;
    }

    /** @internal */
    public function requestWithClientCredentials(#[\SensitiveParameter] array $config, $method, $endpoint, $body)
    {
        return $this->withClientCredentials($config, fn (#[\SensitiveParameter] $token) => $this->callConnection($config, $method, $endpoint, $body, $token));
    }

    /** @internal */
    public function withClientCredentials(#[\SensitiveParameter] array $config, #[\SensitiveParameter] callable $operation)
    {
        $tokens = $this->clientCredentials ??= $this->createClientCredentialsTokens();
        $token = $tokens->get($config);
        try {
            $result = $operation($token);
        } catch (\CostaMateus\Mautic\Exceptions\ResponseSizeExceededException|\CostaMateus\Mautic\Exceptions\AuthenticationException|\CostaMateus\Mautic\Exceptions\FileTransferException $error) {
            if ($error->getStatusCode() === 401) {
                $tokens->forget($config[ 'name' ], $token);
            }
            throw $error;
        } catch (GuzzleException $e) {
            if (($config[ '_mautic_response' ] ?? null) === ResponseInterface::class) {
                throw $e;
            }
            throw new MauticException('Mautic Client Credentials API request failed.');
        }
        if ($result === 401 || ($result instanceof ResponseInterface && $result->getStatusCode() === 401)) {
            $tokens->forget($config[ 'name' ], $token);
        }

        return $result;
    }

    /** @internal */
    public function boundedTransport(): \CostaMateus\Mautic\Contracts\BoundedHttpTransportInterface
    {
        $transport = $this->transport();
        if (!$transport instanceof \CostaMateus\Mautic\Contracts\BoundedHttpTransportInterface
            || ($transport instanceof GuzzleTransport && !$transport->supportsBoundedResponses())) {
            throw new InvalidArgumentException('The configured transport does not support bounded responses.');
        }
        return $transport;
    }

    /** @internal */
    public function forgetClientCredentials(string $name): void
    {
        $this->clientCredentials?->forget($name);
    }

    protected function createClientCredentialsTokens(): ClientCredentialsTokens
    {
        return new ClientCredentialsTokens(transport: $this->transport(), observability: $this->observability);
    }

    public function getDefaultConnection()
    {
        return config('mautic.connections')[ config('mautic.default') ];
    }

    public function checkExpirationTime(int $expireTimestamp)
    {
        return time() >= $expireTimestamp;
    }

    public function make(array $config)
    {
        return $this->getClient($this->getConfig($config));
    }

    protected function getClient(array $config)
    {
        if (isset($_GET[ 'state' ]) || isset($_GET[ 'code' ]) || isset($_GET[ 'error' ])) {
            return $this->completeAuthorization($_GET, $config[ 'name' ]);
        }
        if (PHP_SAPI === 'cli' || headers_sent()) {
            throw new MauticException('Authorize this Mautic connection in a browser before making requests.');
        }

        header('Location: '.$this->beginAuthorization($config));
        exit;
    }

    public function callMautic($method, $endpoints, #[\SensitiveParameter] $body, #[\SensitiveParameter] $token)
    {
        return $this->sendRequest($this->getDefaultConnection(), $method, $this->getMauticUrl('api/'.$endpoints), $body, $token);
    }

    public function callConnection(#[\SensitiveParameter] array $config, $method, $endpoint, #[\SensitiveParameter] $body, #[\SensitiveParameter] $token)
    {
        return $this->sendRequest($config, $method, $this->url($config, 'api/'.$endpoint), $body, $token);
    }

    private function sendRequest(#[\SensitiveParameter] array $config, $method, string $url, #[\SensitiveParameter] $body, #[\SensitiveParameter] $token)
    {
        $authorization = $config[ 'version' ] === 'BasicAuth'
            ? 'Basic '.base64_encode($config[ 'username' ].':'.$config[ 'password' ])
            : 'Bearer '.$token;
        $headers = [ 'Authorization' => $authorization ];
        $clientCredentials = $config[ 'version' ] === 'OAuth2' && self::oauthGrant($config) === 'client_credentials';
        if ($clientCredentials) {
            [ $baseUrl, $transport ] = ClientCredentialsTokens::transport($config);
            if (!str_starts_with($url, $baseUrl.'/api/')) {
                throw new InvalidArgumentException('Mautic Client Credentials requests must use the configured API base URL.');
            }
        }
        if (!empty($body)) {
            $headers[ 'Content-Type' ] = 'application/x-www-form-urlencoded';
        }

        $typed = ($config[ '_mautic_response' ] ?? null) === ResponseInterface::class;
        $options = new TransportOptions(
            connectTimeout: $transport[ 'connect_timeout' ] ?? ($typed ? 5 : null),
            timeout: $transport[ 'timeout' ] ?? ($typed ? 10 : null),
            allowRedirects: $transport[ 'allow_redirects' ] ?? ($typed ? false : null),
            httpErrors: $typed ? false : null,
            verifyTls: $transport[ 'verify' ] ?? null,
            disableProxy: isset($transport[ 'proxy' ]),
        );
        $request = new HttpRequest($method === null ? null : strtoupper($method), $url, $headers,
            empty($body) ? null : http_build_query($body, '', '&'));
        if ($typed) {
            return $this->sendObservedRequest($request, $options);
        }

        try {
            $response = $this->sendObservedRequest($request, $options);

            if ($clientCredentials && $response->getStatusCode() >= 300) {
                return $response->getStatusCode();
            }

            $decoded = json_decode($response->getBody(), true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->observability?->invalidResponse();
            }
            return $decoded;
        } catch (ClientException $e) {
            return $e->getResponse()->getStatusCode();
        } catch (GuzzleException $e) {
            if ($clientCredentials) {
                throw new MauticException('Mautic Client Credentials API request failed.');
            }

            throw $e;
        }
    }

    public function latestToken(array $config): ?MauticConsumer
    {
        return MauticConsumer::where($this->tokenScope($this->getConfig($config)))->latest('id')->first();
    }

    public function refreshToken(string $refreshToken)
    {
        $config = $this->getConfig($this->getDefaultConnectionWithName());

        return $this->withTokenLock($config, function () use ($config, $refreshToken) {
            $consumer = $this->latestToken($config);
            if (!$consumer || !hash_equals($consumer->refresh_token, $refreshToken)) {
                return [ 'error' => 'invalid_grant' ];
            }

            return $this->exchangeToken($config, [ 'grant_type' => 'refresh_token', 'refresh_token' => $refreshToken ]);
        });
    }

    public function renew(array $config): MauticConsumer|array|null
    {
        if (($config[ 'version' ] ?? null) === 'OAuth2' && self::oauthGrant($config) === 'client_credentials') {
            throw new InvalidArgumentException('Use request() or requestOn() with Mautic Client Credentials.');
        }

        $action = null;
        $status = null;
        $category = null;
        $started = hrtime(true);
        $outcome = Outcome::Failure;
        try {
            $result = $this->withTokenLock($config, function () use ($config, &$action, &$status, &$category) {
                $consumer = $this->latestToken($config);
                if (!$consumer || !$this->checkExpirationTime($consumer->expires)) {
                    if ($consumer) {
                        $action = AuthenticationAction::TokenReused;
                    }
                    return $consumer;
                }
                if (!$consumer->refresh_token) {
                    return null;
                }

                $action = AuthenticationAction::TokenRefreshed;
                return $this->exchangeToken($config, [ 'grant_type' => 'refresh_token', 'refresh_token' => $consumer->refresh_token ], $status, $category);
            });
            $outcome = $result instanceof MauticConsumer ? Outcome::Success : Outcome::Failure;
            return $result;
        } finally {
            if ($action !== null && is_string($config[ 'name' ] ?? null)) {
                // Laravel's lock callback has returned and released the lock before delivery.
                $this->observability?->authentication($config[ 'name' ], $action, $outcome, $status, $category, $started);
            }
        }
    }

    public function beginAuthorization(array $config): string
    {
        $started = hrtime(true);
        $config = $this->getConfig($config);
        $this->startSession();
        $state = bin2hex(random_bytes(32));
        $pending = array_filter($_SESSION[ 'mautic_authorization' ] ?? [], static fn (array $item) => $item[ 'expires' ] > time());
        $pending[ $config[ 'name' ] ] = [
            'state' => $state,
            'browser' => $this->authorizationBrowser(),
            'scope' => $this->tokenScope($config),
            'callback' => $config[ 'callback' ],
            'expires' => time() + 600,
        ];
        $_SESSION[ 'mautic_authorization' ] = $pending;

        $redirect = $this->url($config, 'oauth/v2/authorize').'?'.http_build_query([
            'grant_type' => 'authorization_code',
            'client_id' => $config[ 'clientKey' ],
            'redirect_uri' => $config[ 'callback' ],
            'state' => $state,
            'response_type' => 'code',
        ], '', '&', PHP_QUERY_RFC3986);
        $this->observability?->authentication($config[ 'name' ], AuthenticationAction::AuthorizationInitiated, Outcome::Success, null, null, $started);
        return $redirect;
    }

    public function completeAuthorization(array $query, ?string $expectedConnection = null): MauticConsumer
    {
        $state = $query[ 'state' ] ?? null;
        $code = $query[ 'code' ] ?? null;
        if (!is_string($state) || $state === '' || !is_string($code) || $code === '' || isset($query[ 'error' ])) {
            throw new MauticException('Invalid Mautic authorization callback.');
        }

        $this->startSession();
        foreach ($_SESSION[ 'mautic_authorization' ] ?? [] as $name => $pending) {
            if (!hash_equals($pending[ 'state' ], $state)) {
                continue;
            }
            $name = (string) $name;
            if (($pending[ 'browser' ] ?? null) !== $this->authorizationBrowser()
                || ($expectedConnection !== null && $expectedConnection !== $name)) {
                break;
            }

            unset($_SESSION[ 'mautic_authorization' ][ $name ]);
            $config = $this->getConfig([ 'name' => $name ] + (config('mautic.connections')[ $name ] ?? []));
            if ($pending[ 'expires' ] <= time() || $pending[ 'scope' ] !== $this->tokenScope($config)
                || $pending[ 'callback' ] !== $config[ 'callback' ]) {
                break;
            }

            $status = null;
            $category = null;
            $attempted = false;
            $outcome = Outcome::Failure;
            $started = hrtime(true);
            try {
                $consumer = $this->withTokenLock($config, function () use ($config, $code, &$attempted, &$status, &$category) {
                    $attempted = true;
                    return $this->exchangeToken($config, [ 'grant_type' => 'authorization_code', 'code' => $code ], $status, $category);
                });
                $outcome = $consumer instanceof MauticConsumer ? Outcome::Success : Outcome::Failure;
            } finally {
                if ($attempted) {
                    $this->observability?->authentication($name, AuthenticationAction::TokenExchange, $outcome, $status, $category, $started);
                }
            }
            if ($consumer instanceof MauticConsumer) {
                return $consumer;
            }
            break;
        }

        throw new MauticException('Invalid or expired Mautic authorization. Start registration again.');
    }

    /**
     * Use only after independently confirming the origin of this specific record.
     */
    public function associateLegacyToken(int $id, string $connection): bool
    {
        $config = $this->getConfig([ 'name' => $connection ] + (config('mautic.connections')[ $connection ] ?? []));

        return $this->withTokenLock($config, fn () => MauticConsumer::whereKey($id)
            ->whereNull('connection')->whereNull('connection_identity')->update($this->tokenScope($config)) === 1);
    }

    protected function getMauticUrl(?string $endpoints = null)
    {
        return $this->url($this->getDefaultConnection(), $endpoints ?? '');
    }

    protected function getConfig(array $config)
    {
        if (($config[ 'version' ] ?? null) === 'OAuth2' && self::oauthGrant($config) === 'client_credentials') {
            throw new InvalidArgumentException('Use request() or requestOn() with Mautic Client Credentials.');
        }
        foreach ([ 'baseUrl', 'version', 'clientKey', 'clientSecret', 'callback' ] as $key) {
            if (!is_string($config[ $key ] ?? null) || $config[ $key ] === '') {
                throw new InvalidArgumentException('The Mautic OAuth connection requires configuration.');
            }
        }
        if ($config[ 'version' ] !== 'OAuth2') {
            throw new InvalidArgumentException('The Mautic authorization route requires an OAuth2 connection.');
        }
        $url = parse_url($config[ 'baseUrl' ]);
        if (!in_array(strtolower($url[ 'scheme' ] ?? ''), [ 'http', 'https' ], true) || empty($url[ 'host' ])
            || isset($url[ 'query' ]) || isset($url[ 'fragment' ]) || isset($url[ 'user' ])) {
            throw new InvalidArgumentException('The Mautic OAuth connection requires an HTTP base URL.');
        }

        if (!isset($config[ 'name' ])) {
            $matches = array_filter(config('mautic.connections', []), static fn (array $candidate) => $candidate === $config);
            if (count($matches) !== 1) {
                throw new InvalidArgumentException('The Mautic OAuth connection must have an unambiguous configured name.');
            }
            $config[ 'name' ] = (string) array_key_first($matches);
        }
        if (!is_string($config[ 'name' ]) || $config[ 'name' ] === '' || mb_strlen($config[ 'name' ]) > 191) {
            throw new InvalidArgumentException('The Mautic OAuth connection name is invalid.');
        }

        return $config;
    }

    private function getDefaultConnectionWithName(): array
    {
        return [ 'name' => config('mautic.default') ] + $this->getDefaultConnection();
    }

    private function tokenScope(array $config): array
    {
        return [
            'connection' => $config[ 'name' ],
            'connection_identity' => hash('sha256', json_encode([
                $config[ 'name' ], rtrim($config[ 'baseUrl' ], '/'), $config[ 'clientKey' ],
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    private function url(array $config, string $endpoint): string
    {
        return rtrim($config[ 'baseUrl' ], '/').'/'.$endpoint;
    }

    private function authorizationBrowser(): ?array
    {
        if (!app()->bound('request')) {
            return null;
        }
        $request = app('request');
        if (!$request instanceof Request || !$request->hasSession()) {
            return null;
        }

        return [ $request->session()->getId(), $request->user()?->getAuthIdentifier() ];
    }

    private function startSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_name('mauticOAuth');
            if (!session_start()) {
                throw new MauticException('Could not start the Mautic authorization session.');
            }
        }
    }

    private function withTokenLock(array $config, callable $operation)
    {
        // ponytail: the default file lock covers one host; use a shared atomic cache store for multiple hosts.
        try {
            return Cache::store(config('mautic.token_lock_store', 'file'))
                ->lock('mautic:token:'.$this->tokenScope($config)[ 'connection_identity' ], 60) // @phpstan-ignore method.notFound (Laravel cache repositories forward lock calls to their configured atomic store.)
                ->block(15, $operation);
        } catch (LockTimeoutException) {
            throw new MauticException('Mautic token storage is busy. Try again shortly.');
        }
    }

    private function exchangeToken(array $config, array $grant, ?int &$status = null, ?ErrorCategory &$category = null): MauticConsumer|array|null
    {
        try {
            $body = $grant + [
                'client_id' => $config[ 'clientKey' ],
                'client_secret' => $config[ 'clientSecret' ],
                'redirect_uri' => $config[ 'callback' ],
            ];
            $response = $this->transport()->send(
                new HttpRequest('POST', $this->url($config, 'oauth/v2/token'),
                    [ 'Content-Type' => 'application/x-www-form-urlencoded' ], http_build_query($body, '', '&')),
                new TransportOptions(connectTimeout: 5, timeout: 10, allowRedirects: false),
            );
        } catch (ClientException $e) {
            try {
                $status = $e->getResponse()->getStatusCode();
            } catch (\Throwable) {
                // Preserve the original token exchange behavior if metadata is unavailable.
            }
            $error = json_decode($e->getResponse()->getBody(), true);

            return is_array($error) ? $error : null;
        } catch (TransferException $failure) {
            $status = ObservationRuntime::errorStatus($failure);
            $category = ObservationRuntime::errorCategory($failure);
            throw new MauticException('Mautic token exchange did not complete.');
        }

        $data = json_decode($response->getBody(), true);
        $now = time();
        $lifetime = filter_var($data[ 'expires_in' ] ?? null, FILTER_VALIDATE_INT, [
            'options' => [ 'min_range' => 1, 'max_range' => PHP_INT_MAX - $now ],
        ]);
        $status = $response->getStatusCode();
        if ($status >= 300 || $lifetime === false
            || !is_string($data[ 'access_token' ] ?? null) || $data[ 'access_token' ] === ''
            || !is_string($data[ 'refresh_token' ] ?? null) || $data[ 'refresh_token' ] === ''
            || !is_string($data[ 'token_type' ] ?? null) || strcasecmp($data[ 'token_type' ], 'bearer') !== 0) {
            $category = $status >= 200 && $status < 300 ? ErrorCategory::InvalidResponse : null;
            throw new MauticException('Mautic did not return a valid OAuth token pair.');
        }

        return MauticConsumer::create($this->tokenScope($config) + [
            'access_token' => $data[ 'access_token' ],
            'refresh_token' => $data[ 'refresh_token' ],
            'token_type' => $data[ 'token_type' ],
            'expires' => $now + $lifetime,
        ]);
    }
}
