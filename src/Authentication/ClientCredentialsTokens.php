<?php

namespace CostaMateus\Mautic\Authentication;

use CostaMateus\Mautic\Contracts\HttpTransportInterface;
use CostaMateus\Mautic\Http\Transport\GuzzleTransport;
use CostaMateus\Mautic\Http\TransportOptions;
use GuzzleHttp\ClientInterface;
use InvalidArgumentException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Request;
use CostaMateus\Mautic\Exceptions\MauticException;
use CostaMateus\Mautic\Observability\ObservationRuntime;
use CostaMateus\Mautic\Observability\Enums\{AuthenticationAction, ErrorCategory, Outcome};

/** @internal */
class ClientCredentialsTokens
{
    private array $tokens = [];
    private array $invalidated = [];
    private ?HttpTransportInterface $transport;

    public function __construct(
        private readonly ?ClientInterface $http = null,
        private readonly ?\Closure $clock = null,
        ?HttpTransportInterface $transport = null,
        private readonly ?ObservationRuntime $observability = null,
    ) {
        $this->transport = $transport;
    }

    public function get(#[\SensitiveParameter] array $config): string
    {
        $observedAt = hrtime(true);
        $status = null;
        $name = null;
        $action = null;
        $category = null;
        $outcome = Outcome::Failure;
        try {
            foreach ([ 'name', 'baseUrl', 'clientKey', 'clientSecret' ] as $field) {
                if (!is_string($config[ $field ] ?? null) || trim($config[ $field ]) === '') {
                    throw new InvalidArgumentException('Mautic Client Credentials requires a connection name, base URL, client ID, and secret.');
                }
            }
            [ $baseUrl, $options ] = self::transport($config);
            $name = $config[ 'name' ];
            $identity = hash('sha256', serialize([ $baseUrl, $config[ 'clientKey' ], $config[ 'clientSecret' ], 'client_credentials' ]));
            $store = $config[ 'client_credentials_cache_store' ] ?? null;
            if ($store !== null) {
                $action = isset($this->invalidated[ $name ]) ? AuthenticationAction::TokenReissued : AuthenticationAction::TokenAcquired;
                try {
                    $shared = app(SharedClientCredentialsCache::class);
                    $key = $shared->key($name, $identity);
                    $token = $shared->locked($store, $key, function ($cache, int $deadline) use (
                        $shared, $key, $config, $baseUrl, $options, &$status, &$category, &$action
                    ): string {
                        $token = $shared->read($cache, $key);
                        if ($token !== null) {
                            $action = AuthenticationAction::TokenReused;
                            return $token;
                        }
                        $started = $this->now();
                        $wall = microtime(true);
                        [ $token, $expiry ] = $this->issue($config, $baseUrl, $options, $started, $status, $category);
                        if (hrtime(true) >= $deadline) {
                            throw new MauticException('The Mautic token cache lease expired.');
                        }
                        $shared->write($cache, $key, $token, (int) floor($wall + ($expiry - $started)));
                        return $token;
                    });
                } catch (\Throwable) {
                    throw new MauticException('Mautic Client Credentials shared token acquisition failed.');
                }
                unset($this->invalidated[ $name ]);
                $outcome = Outcome::Success;
                return $token;
            }
            $started = $this->now();
            $entry = $this->tokens[ $name ] ?? null;
            $action = $entry || isset($this->invalidated[ $name ]) ? AuthenticationAction::TokenReissued : AuthenticationAction::TokenAcquired;
            if ($entry && $entry[ 'identity' ] === $identity && $started < $entry[ 'expires' ]) {
                $action = AuthenticationAction::TokenReused;
                $outcome = Outcome::Success;
                return $entry[ 'token' ];
            }
            if ($entry) {
                $this->markInvalidated($name);
            }
            unset($this->tokens[ $name ]);

            [ $token, $expires ] = $this->issue($config, $baseUrl, $options, $started, $status, $category);
            $this->tokens[ $name ] = [ 'identity' => $identity, 'expires' => $expires, 'token' => $token ];

            unset($this->invalidated[ $name ]);
            $outcome = Outcome::Success;
            return $token;
        } finally {
            if ($name !== null && $action !== null) {
                $this->observability?->authentication($name, $action, $outcome, $status, $category, $observedAt);
            }
        }
    }

    public function forget(string $name, #[\SensitiveParameter] ?string $token = null): void
    {
        if ($token === null || ($this->tokens[ $name ][ 'token' ] ?? null) === $token) {
            $present = isset($this->tokens[ $name ]);
            unset($this->tokens[ $name ]);
            if ($token === null) {
                unset($this->invalidated[ $name ]);
            } elseif ($present) {
                $this->markInvalidated($name);
                $this->observability?->authentication($name, AuthenticationAction::TokenInvalidated, Outcome::Success, null, null, hrtime(true));
            }
        }
    }

    /** @internal */
    public function forgetForConfig(#[\SensitiveParameter] array $config, #[\SensitiveParameter] string $token): void
    {
        $store = $config[ 'client_credentials_cache_store' ] ?? null;
        $name = $config[ 'name' ];
        if ($store === null) {
            $this->forget($name, $token);
            return;
        }

        try {
            [ $url ] = self::transport($config);
            $identity = hash('sha256', serialize([ $url, $config[ 'clientKey' ], $config[ 'clientSecret' ], 'client_credentials' ]));
            $shared = app(SharedClientCredentialsCache::class);
            $key = $shared->key($name, $identity);
            $removed = $shared->locked($store, $key, function ($cache) use ($shared, $key, $token): bool {
                if ($shared->read($cache, $key) !== $token) {
                    return false;
                }
                if (!$cache->forget($key)) {
                    throw new MauticException('Could not invalidate the cached Mautic token.');
                }
                return true;
            });
        } catch (\Throwable) {
            throw new MauticException('Mautic Client Credentials shared token invalidation failed.');
        }
        if ($removed) {
            $this->markInvalidated($name);
            $this->observability?->authentication($name, AuthenticationAction::TokenInvalidated, Outcome::Success, null, null, hrtime(true));
        }
    }

    /** @return array{string, float} */
    private function issue(#[\SensitiveParameter] array $config, string $baseUrl, array $options, float $started,
        ?int &$status, ?ErrorCategory &$category): array
    {
        try {
            $body = [
                'grant_type' => 'client_credentials',
                'client_id' => $config[ 'clientKey' ],
                'client_secret' => $config[ 'clientSecret' ],
            ];
            $url = $baseUrl.'/oauth/v2/token';
            // Preserve request() for explicitly injected clients with their own implementation.
            if ($this->http !== null) {
                $response = $this->http->request('POST', $url, [ 'form_params' => $body, 'http_errors' => false ] + $options);
            } else {
                $response = ($this->transport ??= new GuzzleTransport())->send(
                    new Request('POST', $url, [ 'Content-Type' => 'application/x-www-form-urlencoded' ], http_build_query($body, '', '&')),
                    new TransportOptions(connectTimeout: $options[ 'connect_timeout' ], timeout: $options[ 'timeout' ],
                        allowRedirects: $options[ 'allow_redirects' ], httpErrors: false, verifyTls: $options[ 'verify' ],
                        disableProxy: isset($options[ 'proxy' ])),
                );
            }
        } catch (GuzzleException $failure) {
            $status = ObservationRuntime::errorStatus($failure);
            $category = ObservationRuntime::errorCategory($failure);
            throw new MauticException('Mautic Client Credentials token endpoint could not be reached.');
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new MauticException("Mautic Client Credentials token request failed (HTTP $status).");
        }

        $data = json_decode((string) $response->getBody(), true);
        $token = $data[ 'access_token' ] ?? null;
        $type = $data[ 'token_type' ] ?? null;
        $lifetime = $data[ 'expires_in' ] ?? null;
        if (is_string($lifetime) && ctype_digit($lifetime)) {
            $lifetime = filter_var($lifetime, FILTER_VALIDATE_INT);
        }
        if (!is_string($token) || !preg_match('~^[A-Za-z0-9._+/\~-]+=*$~D', $token)
            || !is_string($type) || strcasecmp($type, 'Bearer') !== 0
            || !is_int($lifetime) || $lifetime < 1 || isset($data[ 'error' ])) {
            $category = ErrorCategory::InvalidResponse;
            throw new MauticException('Mautic returned an invalid Client Credentials token response.');
        }

        $expires = $started + $lifetime - min(30.0, $lifetime / 10);
        if ($this->now() >= $expires) {
            throw new MauticException('Mautic returned a Client Credentials token with insufficient remaining lifetime.');
        }
        return [ $token, $expires ];
    }

    private function markInvalidated(string $name): void
    {
        if ($this->observability === null) {
            return;
        }
        if (count($this->invalidated) >= 128 && !isset($this->invalidated[ $name ])) {
            array_shift($this->invalidated);
        }
        $this->invalidated[ $name ] = true;
    }

    /** @return array{string, array<string, mixed>} */
    public static function transport(#[\SensitiveParameter] array $config): array
    {
        $baseUrl = rtrim(is_string($config[ 'baseUrl' ] ?? null) ? $config[ 'baseUrl' ] : '', '/');
        $url = parse_url($baseUrl);
        if (!filter_var($baseUrl, FILTER_VALIDATE_URL)
            || !in_array(strtolower($url[ 'scheme' ] ?? ''), [ 'http', 'https' ], true)
            || isset($url[ 'user' ]) || isset($url[ 'query' ]) || isset($url[ 'fragment' ])) {
            throw new InvalidArgumentException('Mautic Client Credentials requires an HTTP(S) base URL without credentials, a query, or a fragment.');
        }

        $allowInsecureHttp = array_key_exists('allow_insecure_http', $config) ? $config[ 'allow_insecure_http' ] : false;
        if (!is_bool($allowInsecureHttp)) {
            throw new InvalidArgumentException('Mautic allow_insecure_http must be a boolean.');
        }
        if (strtolower($url[ 'scheme' ]) === 'http'
            && (!$allowInsecureHttp || !in_array($url[ 'host' ], [ '127.0.0.1', '[::1]' ], true))) {
            throw new InvalidArgumentException('Mautic Client Credentials requires HTTPS. Plain HTTP is opt-in for literal loopback addresses only.');
        }

        $options = [ 'allow_redirects' => false, 'verify' => true, 'connect_timeout' => 5, 'timeout' => 10 ];
        if (strtolower($url[ 'scheme' ]) === 'http') {
            $options[ 'proxy' ] = '';
        }

        return [ $baseUrl, $options ];
    }

    private function now(): float
    {
        return $this->clock ? ($this->clock)() : hrtime(true) / 1e9;
    }
}
