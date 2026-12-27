<?php

namespace CostaMateus\Mautic;

use InvalidArgumentException;
use CostaMateus\Mautic\Exceptions as Errors;
use CostaMateus\Mautic\Resources\Contacts;
use CostaMateus\Mautic\Resources\Emails;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use GrahamCampbell\Manager\AbstractManager;
use Illuminate\Contracts\Config\Repository;
use CostaMateus\Mautic\Models\MauticConsumer;
use CostaMateus\Mautic\Factories\MauticFactory;
use CostaMateus\Mautic\Exceptions\MauticException;
use CostaMateus\Mautic\Testing\{FakeResponse, FakeTransport, MauticFake, RecordedRequest, ResponseSequence};
use GuzzleHttp\Psr7\Request;

class Mautic extends AbstractManager
{
    private ?MauticFake $requestFake = null;

    public function fake(#[\SensitiveParameter] array $rules = []): MauticFake
    {
        $this->requestFake?->assertIdle();
        $fake = new MauticFake();
        foreach ($rules as $key => $response) {
            if (!is_string($key) || !preg_match('/^(\S+) (\S+)$/D', $key, $parts)) {
                throw new InvalidArgumentException('Invalid Mautic fake rule key.');
            }
            $fake->when($parts[ 1 ], $parts[ 2 ], $response);
        }
        return $this->requestFake = $fake;
    }

    public function restore(): void
    {
        $this->requestFake?->assertIdle();
        $this->requestFake = null;
    }

    public function response(#[\SensitiveParameter] string $body = '', int $status = 200, array $headers = []): FakeResponse
    {
        return new FakeResponse($body, $status, $headers);
    }

    public function jsonResponse(#[\SensitiveParameter] mixed $body, int $status = 200, array $headers = []): FakeResponse
    {
        if (!array_key_exists('content-type', array_change_key_case($headers))) {
            $headers[ 'Content-Type' ] = 'application/json';
        }
        return $this->response(json_encode($body, JSON_THROW_ON_ERROR), $status, $headers);
    }

    public function fileResponse(#[\SensitiveParameter] string $path, int $status = 200, array $headers = []): FakeResponse
    {
        if (str_contains($path, '://') || str_starts_with(str_replace('\\', '/', $path), '//')) {
            throw new InvalidArgumentException('Mautic response fixtures must be local files.');
        }
        return new FakeResponse($path, $status, $headers, file: true);
    }

    public function failedConnection(): FakeResponse { return new FakeResponse('', errno: 7); }
    public function failedTimeout(): FakeResponse { return new FakeResponse('', errno: 28); }
    public function sequence(#[\SensitiveParameter] array $responses = []): ResponseSequence { return new ResponseSequence(array_values($responses)); }

    private function activeFake(): MauticFake
    {
        return $this->requestFake ?? throw new \LogicException('The Mautic request fake is not active.');
    }

    public function recorded(?callable $predicate = null): array { return $this->activeFake()->recorded($predicate); }
    public function assertSent(callable $predicate): void { $this->activeFake()->assertSent($predicate); }
    public function assertNotSent(callable $predicate): void { $this->activeFake()->assertNotSent($predicate); }
    public function assertSentCount(int $count): void { $this->activeFake()->assertSentCount($count); }
    public function assertNothingSent(): void { $this->activeFake()->assertNothingSent(); }
    public function assertSequencesAreEmpty(): void { $this->activeFake()->assertSequencesAreEmpty(); }

    /** @internal */
    public function requireRealAuthorization(): void
    {
        if ($this->requestFake !== null) {
            throw new MauticException('Mautic OAuth administration is unavailable while a request fake is active.');
        }
    }

    private function simulatedResponse(MauticFake $fake, string $connection, #[\SensitiveParameter] Request $request,
        #[\SensitiveParameter] string $path, #[\SensitiveParameter] mixed $data, string $format,
        string $operation, int $attempt, array $attachments = [], bool $download = false): ResponseInterface
    {
        [ $endpoint, $query ] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($query, $queryData);
        $headers = [];
        foreach ([ 'accept', 'content-type', 'if-match', 'if-none-match' ] as $name) {
            if ($request->hasHeader($name)) {
                $headers[ $name ] = $request->getHeaderLine($name);
            }
        }
        $record = new RecordedRequest($connection, $request->getMethod(), ltrim($endpoint, '/'),
            RecordedRequest::sanitize($queryData), RecordedRequest::sanitize($data), $headers, $format, $operation, $attempt,
            $attachments, $download);
        return $fake->match($record)->create($request);
    }

    /**
     * The factory instance.
     *
     * @var MauticFactory
     */
    protected $factory;

    /**
     * Create a new Mautic manager instance.
     *
     * @param Repository    $config
     * @param MauticFactory $factory
     *
     * @return void
     */
    public function __construct( Repository $config, MauticFactory $factory, private ?\CostaMateus\Mautic\Http\AdvancedHttp $advanced = null, private ?Observability\ObservationRuntime $observability = null )
    {
        parent::__construct( $config );

        $this->factory = $factory;
    }

    /**
     * Get the factory instance.
     *
     * @return MauticFactory
     */
    public function getFactory()
    {
        $this->requireRealAuthorization();
        return $this->factory;
    }

    /**
     * Makes a request to Mautic.
     *
     * @param null|string $method
     * @param null|string $endpoints
     * @param null|array  $body
     *
     * @return mixed
     */
    public function request( ?string $method = null, ?string $endpoints = null, ?array $body = null )
    {
        return $this->requestOn($this->getDefaultConnection(), $method, $endpoints, $body);
    }

    public function requestOn(string $connection, ?string $method = null, ?string $endpoints = null, ?array $body = null)
    {
        $operation = fn () => $this->dispatchRequest($connection, $this->getConnectionConfig($connection), $method, $endpoints, $body);
        return $this->observability === null ? $operation()
            : $this->observability->run($connection, Observability\Enums\OperationType::Legacy,
                Observability\Enums\Resource::Generic, $method, $this->requestFake !== null, $operation);
    }

    private function dispatchRequest(string $connection, #[\SensitiveParameter] array $config, ?string $method, ?string $endpoints,
        #[\SensitiveParameter] ?array $body, #[\SensitiveParameter] ?callable $operation = null)
    {
        if ($this->requestFake !== null && $operation === null) {
            $fake = $this->requestFake;
            $typed = ($config[ '_mautic_response' ] ?? null) === ResponseInterface::class;
            $clientCredentials = ($config[ 'version' ] ?? null) === 'OAuth2'
                && MauticFactory::oauthGrant($config) === 'client_credentials';
            try {
                $send = fn () => $fake->run(fn () => $this->simulatedResponse($fake, $connection,
                    new Request(strtoupper($method ?? 'GET'), 'https://mautic.invalid',
                        $body === null ? [] : [ 'Content-Type' => 'application/x-www-form-urlencoded' ]),
                    $endpoints ?? '', $body, $body === null ? 'none' : 'form', bin2hex(random_bytes(12)), 1));
                $response = $this->observability === null ? $send() : $this->observability->attempt($send);
            } catch (GuzzleException $failure) {
                if (!$typed && $clientCredentials) {
                    throw new MauticException('Mautic Client Credentials API request failed.');
                }
                throw $failure;
            }
            if ($typed) {
                return $response;
            }
            $status = $response->getStatusCode();
            if (!$clientCredentials && $status >= 500) {
                throw new \GuzzleHttp\Exception\ServerException('Simulated Mautic server error.', new Request($method ?? 'GET', 'https://mautic.invalid'), $response);
            }
            try {
                if (($clientCredentials && $status >= 300) || ($status >= 400 && $status < 500)) {
                    return $status;
                }
                $decoded = json_decode((string) $response->getBody(), true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    $this->observability?->invalidResponse();
                }
                return $decoded;
            } finally {
                $response->getBody()->close();
            }
        }
        if ($config[ 'version' ] === 'OAuth2' && MauticFactory::oauthGrant($config) === 'client_credentials') {
            if ($operation !== null) {
                return $this->factory->withClientCredentials($config, $operation);
            }
            return $this->factory->requestWithClientCredentials($config, $method, $endpoints, $body);
        }
        $this->factory->forgetClientCredentials($connection);
        if ($config[ 'version' ] === 'BasicAuth') {
            if ($operation !== null) {
                return $operation(null);
            }
            return $this->factory->callConnection($config, $method, $endpoints, $body, null);
        }

        $consumer = $this->factory->latestToken($config);
        if ($consumer && $this->factory->checkExpirationTime($consumer->expires)) {
            $consumer = $this->factory->renew($config);
        } elseif ($consumer instanceof MauticConsumer) {
            $this->observability?->authentication($connection, Observability\Enums\AuthenticationAction::TokenReused,
                Observability\Enums\Outcome::Success, null, null, hrtime(true));
        }
        if (!$consumer instanceof MauticConsumer) {
            if (($config[ '_mautic_response' ] ?? null) === ResponseInterface::class) {
                throw new MauticException('The Mautic connection requires authorization.');
            }
            $consumer = $this->factory->make($config);
        }

        if ( ! $consumer instanceof MauticConsumer ) {
            throw new MauticException( "Mautic OAuth authorization did not return an access token." );
        }

        return $operation === null
            ? $this->factory->callConnection($config, $method, $endpoints, $body, $consumer->access_token)
            : $operation($consumer->access_token);
    }

    public function http(): \CostaMateus\Mautic\Http\PendingRequest
    {
        return $this->httpFor($this->getDefaultConnection());
    }

    /** @internal */
    public function httpFor(string $connection): \CostaMateus\Mautic\Http\PendingRequest
    {
        return new \CostaMateus\Mautic\Http\PendingRequest($connection, $this->advancedHttp(...), observe:
            fn (Observability\Enums\OperationType $type, string $method, callable $operation) =>
                $this->observability === null ? $operation() : $this->observability->run($connection, $type,
                    Observability\Enums\Resource::Generic, $method, $this->requestFake !== null, $operation));
    }

    private function advancedHttp(string $connection, string $method, #[\SensitiveParameter] string $endpoint,
        #[\SensitiveParameter] string $path, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] string|\CostaMateus\Mautic\Http\MultipartUpload|null $body,
        #[\SensitiveParameter] array $options, #[\SensitiveParameter] ?\CostaMateus\Mautic\Http\DownloadTransfer $download = null
    ): \CostaMateus\Mautic\Http\MauticHttpResponse|\CostaMateus\Mautic\Http\MauticDownloadResponse
    {
        $upload = $body instanceof \CostaMateus\Mautic\Http\MultipartUpload ? $body : null;
        $operation = function () use ($connection, $method, $endpoint, $path, $headers, $body, $options, $download, $upload) {
            try {
                $result = $this->executeAdvanced($connection, $method, $endpoint, $path, $headers, $body, $options, $download);
                $upload?->assertComplete($result->status(), $connection, $endpoint, $method);
                return $result;
            } finally {
                $upload?->close();
                $download?->close();
            }
        };
        return $this->requestFake === null ? $operation() : $this->requestFake->run($operation);
    }

    private function executeAdvanced(string $connection, string $method, #[\SensitiveParameter] string $endpoint,
        #[\SensitiveParameter] string $path, #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] string|\CostaMateus\Mautic\Http\MultipartUpload|null $body,
        #[\SensitiveParameter] array $options, #[\SensitiveParameter] ?\CostaMateus\Mautic\Http\DownloadTransfer $download
    ): \CostaMateus\Mautic\Http\MauticHttpResponse|\CostaMateus\Mautic\Http\MauticDownloadResponse
    {
        try {
            $config = $this->getConnectionConfig($connection);
            $fake = $this->requestFake;
            $transport = $fake === null ? $this->factory->boundedTransport() : null;
            $executor = $this->advanced ??= new \CostaMateus\Mautic\Http\AdvancedHttp();
            $settings = $executor->settings($this->config->get('mautic.http', []), $config[ 'http' ] ?? [], $options, $method);
            [ $url, $proxy ] = $fake === null ? $executor->destination($config) : [ 'https://mautic.invalid', true ];
            $upload = $body instanceof \CostaMateus\Mautic\Http\MultipartUpload;
            $attachments = $upload && $fake !== null ? $body->recordedAttachments() : [];
            $data = $fake === null ? null : ($upload ? $body->recordedFields() : $body);
            if ($upload || $download !== null) {
                if (($fake === null && !$transport instanceof \CostaMateus\Mautic\Contracts\FileTransferTransportInterface)
                    || ($options[ 'retry' ][ 'enabled' ] ?? false)) {
                    throw new InvalidArgumentException();
                }
                $kind = $upload ? 'upload' : 'download';
                $limits = $settings[ $kind ];
                if (!is_array($limits) || !is_int($limits[ 'max_bytes' ] ?? null) || $limits[ 'max_bytes' ] < 1
                    || $limits[ 'max_bytes' ] > 104857600) {
                    throw new InvalidArgumentException();
                }
                $limit = ($upload ? ($options[ 'upload_max' ] ?? null) : $download->maxBytes) ?? $limits[ 'max_bytes' ];
                $timeout = $options[ 'timeout' ] ?? $limits[ 'timeout' ] ?? null;
                if ($limit < 1 || $limit > 104857600 || (!is_float($timeout) && !is_int($timeout))
                    || !is_finite((float) $timeout) || $timeout < 0.001 || $timeout > PHP_INT_MAX / 1000) {
                    throw new InvalidArgumentException();
                }
                $settings[ 'timeout' ] = $timeout;
                $settings[ 'retry' ][ 'enabled' ] = false;
                if ($upload) {
                    [ $body, $headers[ 'content-type' ] ] = $body->requestBody($limit);
                } else {
                    $settings[ 'download_sink' ] = $download->open();
                    $settings[ 'download_error_bytes' ] = $settings[ 'max_response_bytes' ];
                    $settings[ 'max_response_bytes' ] = $limit;
                }
            }
            $request = new \GuzzleHttp\Psr7\Request($method, $url.'/api/'.$path, $headers, $body);
        } catch (InvalidArgumentException) {
            throw Errors\ConfigurationException::forOperation('Invalid advanced HTTP configuration or unsupported transport.', $connection, $endpoint, $method);
        }
        if ($fake !== null) {
            $elapsed = 0;
            $wallTime = time();
            $operation = bin2hex(random_bytes(12));
            $attempt = 0;
            $format = $upload ? 'multipart' : ($download !== null ? 'download'
                : (str_contains($request->getHeaderLine('Content-Type'), 'json') ? 'json' : ($data === null ? 'none' : 'form')));
            if ($format === 'json' && is_string($data)) {
                $data = json_decode($data, true);
            } elseif ($format === 'form' && is_string($data)) {
                parse_str($data, $data);
            }
            $transport = new FakeTransport(function (Request $request) use ($fake, $connection, $path, $data, $format, $operation, &$attempt, $attachments, $download) {
                return $this->simulatedResponse($fake, $connection, $request, $path, $data, $format, $operation, ++$attempt, $attachments, $download !== null);
            }, $upload);
            $executor = new \CostaMateus\Mautic\Http\AdvancedHttp(
                static function () use (&$elapsed) { return $elapsed; },
                static function (int $delay) use (&$elapsed) { $elapsed += $delay; },
                static fn (int $minimum, int $maximum) => $maximum,
                static fn () => $wallTime,
            );
            $response = $executor->send($transport, $request, $settings, $proxy, $connection, $endpoint, $this->observability);
            return $download === null
                ? $executor->response($response, $connection, $method, $endpoint, $settings[ 'max_response_bytes' ])
                : $executor->completeDownload($response, $download, $connection, $endpoint);
        }
        $config[ '_mautic_response' ] = ResponseInterface::class;
        $observation = $this->observability;
        try {
            $response = $this->dispatchRequest($connection, $config, $method, $endpoint, null,
                static function (#[\SensitiveParameter] ?string $token) use ($executor, $transport, $request, $config, $settings, $proxy, $connection, $endpoint, $observation) {
                    $authorization = $token === null
                        ? 'Basic '.base64_encode($config[ 'username' ].':'.$config[ 'password' ])
                        : 'Bearer '.$token;
                    return $executor->send($transport, $request->withHeader('Authorization', $authorization), $settings, $proxy, $connection, $endpoint, $observation);
                });
        } catch (Errors\ConfigurationException|Errors\TransportException|Errors\ResponseSizeExceededException|Errors\AuthenticationException|Errors\AuthorizationException|Errors\FileTransferException $error) {
            throw $error;
        } catch (MauticException|InvalidArgumentException) {
            throw Errors\AuthenticationException::forOperation('Mautic authentication failed.', $connection, $endpoint, $method);
        }
        return $download === null
            ? $executor->response($response, $connection, $method, $endpoint, $settings[ 'max_response_bytes' ])
            : $executor->completeDownload($response, $download, $connection, $endpoint);
    }

    public function on(string $connection): MauticConnection
    {
        try {
            $this->getConnectionConfig($connection);
        } catch (InvalidArgumentException) {
            throw Errors\ConfigurationException::forOperation('Mautic connection is not configured.', $connection, '', 'on');
        }

        return new MauticConnection($this, $connection);
    }

    public function contacts(): Contacts
    {
        return $this->on($this->getDefaultConnection())->contacts();
    }

    public function emails(): Emails
    {
        return $this->on($this->getDefaultConnection())->emails();
    }

    /** @internal */
    public function observeResourceOperation(string $connection, string $resource, string $method, #[\SensitiveParameter] callable $operation): mixed
    {
        return $this->observability === null ? $operation()
            : $this->observability->run($connection, Observability\Enums\OperationType::TypedResource,
                Observability\Enums\Resource::tryFrom($resource) ?? Observability\Enums\Resource::Generic,
                $method, $this->requestFake !== null, $operation);
    }

    /** @internal */
    public function resourceRequest(string $connection, string $resource, string $operation, string $method, #[\SensitiveParameter] string $path,
        #[\SensitiveParameter] ?array $body, array $expected): array
    {
        return $this->guardedResourceRequest($connection, $resource, $operation, $method, $path, $body, $expected, null);
    }

    /** @internal */
    public function guardedResourceRequest(string $connection, string $resource, string $operation, string $method,
        #[\SensitiveParameter] string $path, #[\SensitiveParameter] ?array $body, array $expected,
        #[\SensitiveParameter] ?\Closure $beforeSend): array
    {
        try {
            $config = $this->getConnectionConfig($connection);
            if (!in_array($config[ 'version' ] ?? null, [ 'OAuth2', 'BasicAuth' ], true)) {
                throw new InvalidArgumentException();
            }
            if ($this->requestFake === null && $config[ 'version' ] === 'BasicAuth'
                && (!is_string($config[ 'username' ] ?? null) || !is_string($config[ 'password' ] ?? null)
                    || !is_string($config[ 'baseUrl' ] ?? null) || !filter_var($config[ 'baseUrl' ], FILTER_VALIDATE_URL)
                    || array_intersect([ 'user', 'pass', 'query', 'fragment' ], array_keys(parse_url($config[ 'baseUrl' ]) ?: []))
                    || !in_array(strtolower(parse_url($config[ 'baseUrl' ], PHP_URL_SCHEME) ?? ''), [ 'http', 'https' ], true))) {
                throw new InvalidArgumentException();
            }
            $config[ '_mautic_response' ] = ResponseInterface::class;
            $send = null;
            if ($beforeSend !== null) {
                if ($this->requestFake !== null) {
                    $beforeSend();
                } else {
                    $send = function (#[\SensitiveParameter] ?string $token) use ($beforeSend, $config, $method, $path, $body) {
                        $beforeSend();
                        return $this->factory->callConnection($config, $method, $path, $body, $token);
                    };
                }
            }
            $response = $this->dispatchRequest($connection, $config, $method, $path, $body, $send);
        } catch (InvalidArgumentException) {
            throw Errors\ConfigurationException::forOperation('Invalid Mautic connection configuration.', $connection, $resource, $operation);
        } catch (GuzzleException $e) {
            $timeout = ($e instanceof ConnectException || $e instanceof RequestException)
                && ($e->getHandlerContext()[ 'errno' ] ?? null) === 28;
            $exception = $timeout ? Errors\TimeoutException::class : Errors\TransportException::class;
            throw $exception::forOperation('Mautic API communication failed.', $connection, $resource, $operation);
        } catch (Errors\ContactSyncException $failure) {
            throw $failure;
        } catch (MauticException) {
            throw Errors\AuthenticationException::forOperation('Mautic authentication failed.', $connection, $resource, $operation);
        }

        if (!$response instanceof ResponseInterface) {
            throw Errors\InvalidResponseException::forOperation('The Mautic transport did not provide an HTTP response.', $connection, $resource, $operation);
        }

        $status = $response->getStatusCode();
        $this->observability?->responseStatus($status);
        $payload = (string) $response->getBody();
        $raw = json_decode($payload, true);
        if (!in_array($status, $expected, true) || (is_array($raw) && !empty($raw[ 'errors' ]))) {
            $details = $raw[ 'errors' ][ 0 ][ 'details' ] ?? null;
            $formError = in_array($operation, [ 'create', 'update', 'replace' ], true) && is_array($details) && $details !== [];
            if ($formError) {
                foreach ($details as $field => $messages) {
                    if (!is_string($field) || !is_array($messages) || $messages === []) {
                        $formError = false;
                        break;
                    }
                }
            }
            $validation = $formError || !empty($raw[ 'violations' ]) || (($raw[ 'errors' ][ 0 ][ 'type' ] ?? null) === 'validation_failed');
            $exception = match (true) {
                $status === 401 => Errors\AuthenticationException::class,
                $status === 403 => Errors\AuthorizationException::class,
                $status === 404 && $operation !== 'getList' => Errors\ResourceNotFoundException::class,
                $status === 422 || ($status === 400 && $validation) => Errors\ValidationException::class,
                $status === 429 => Errors\RateLimitException::class,
                $status >= 500 => Errors\ServerException::class,
                default => Errors\ApiException::class,
            };
            $retry = $response->getHeaderLine('Retry-After');
            $seconds = ctype_digit($retry) ? filter_var(ltrim($retry, '0') ?: '0', FILTER_VALIDATE_INT) : false;
            if ($status === 429 && $seconds === false && preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $retry)) {
                $deadline = strtotime($retry);
                $seconds = $deadline === false ? false : max(0, $deadline - time());
            }
            $errors = isset($raw[ 'errors' ]) ? [ [ 'status' => $status ] ] : [];
            throw $exception::forOperation("Mautic API operation failed (HTTP $status).", $connection, $resource, $operation,
                $status, $errors, $seconds === false ? null : $seconds);
        }

        if (trim($payload) === '' && $operation === 'delete') {
            return [ [], $status ];
        }
        if (!is_array($raw)) {
            throw Errors\InvalidResponseException::forOperation('Invalid Mautic JSON response.', $connection, $resource, $operation, $status);
        }

        return [ $raw, $status ];
    }


    public function getConnectionConfig(?string $name = null): array
    {
        $name ??= $this->getDefaultConnection();
        $config = $this->config->get('mautic.connections', [])[ $name ] ?? null;
        if ($name === '' || !is_array($config)) {
            throw new InvalidArgumentException('The named Mautic connection is not configured.');
        }

        return [ 'name' => $name ] + $config;
    }

    public function connection(?string $name = null): object
    {
        $this->requireRealAuthorization();
        return parent::connection($name);
    }

    public function reconnect(?string $name = null): object
    {
        $this->requireRealAuthorization();
        return parent::reconnect($name);
    }

    /**
     * Create the connection instance.
     *
     * @param array $config
     *
     * @return object
     */
    protected function createConnection( array $config ) : object
    {
        $this->requireRealAuthorization();
        return $this->factory->make( $config );
    }

    /**
     * Get the configuration name.
     *
     * @return string
     */
    protected function getConfigName() : string
    {
        return "mautic";
    }
}
