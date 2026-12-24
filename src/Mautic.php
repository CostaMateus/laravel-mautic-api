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

class Mautic extends AbstractManager
{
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
    public function __construct( Repository $config, MauticFactory $factory, private ?\CostaMateus\Mautic\Http\AdvancedHttp $advanced = null )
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
        return $this->dispatchRequest($connection, $this->getConnectionConfig($connection), $method, $endpoints, $body);
    }

    private function dispatchRequest(string $connection, #[\SensitiveParameter] array $config, ?string $method, ?string $endpoints,
        #[\SensitiveParameter] ?array $body, #[\SensitiveParameter] ?callable $operation = null)
    {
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
        return new \CostaMateus\Mautic\Http\PendingRequest($connection, $this->advancedHttp(...));
    }

    private function advancedHttp(string $connection, string $method, #[\SensitiveParameter] string $endpoint,
        #[\SensitiveParameter] string $path, #[\SensitiveParameter] array $headers, #[\SensitiveParameter] string|\CostaMateus\Mautic\Http\MultipartUpload|null $body,
        #[\SensitiveParameter] array $options, #[\SensitiveParameter] ?\CostaMateus\Mautic\Http\DownloadTransfer $download = null
    ): \CostaMateus\Mautic\Http\MauticHttpResponse|\CostaMateus\Mautic\Http\MauticDownloadResponse
    {
        $upload = $body instanceof \CostaMateus\Mautic\Http\MultipartUpload ? $body : null;
        try {
            $result = $this->executeAdvanced($connection, $method, $endpoint, $path, $headers, $body, $options, $download);
            $upload?->assertComplete($result->status(), $connection, $endpoint, $method);
            return $result;
        } finally {
            $upload?->close();
            $download?->close();
        }
    }

    private function executeAdvanced(string $connection, string $method, #[\SensitiveParameter] string $endpoint,
        #[\SensitiveParameter] string $path, #[\SensitiveParameter] array $headers,
        #[\SensitiveParameter] string|\CostaMateus\Mautic\Http\MultipartUpload|null $body,
        #[\SensitiveParameter] array $options, #[\SensitiveParameter] ?\CostaMateus\Mautic\Http\DownloadTransfer $download
    ): \CostaMateus\Mautic\Http\MauticHttpResponse|\CostaMateus\Mautic\Http\MauticDownloadResponse
    {
        try {
            $config = $this->getConnectionConfig($connection);
            $transport = $this->factory->boundedTransport();
            $executor = $this->advanced ??= new \CostaMateus\Mautic\Http\AdvancedHttp();
            $settings = $executor->settings($this->config->get('mautic.http', []), $config[ 'http' ] ?? [], $options, $method);
            [ $url, $proxy ] = $executor->destination($config);
            $upload = $body instanceof \CostaMateus\Mautic\Http\MultipartUpload;
            if ($upload || $download !== null) {
                if (!$transport instanceof \CostaMateus\Mautic\Contracts\FileTransferTransportInterface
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
        $config[ '_mautic_response' ] = ResponseInterface::class;
        try {
            $response = $this->dispatchRequest($connection, $config, $method, $endpoint, null,
                static function (#[\SensitiveParameter] ?string $token) use ($executor, $transport, $request, $config, $settings, $proxy, $connection, $endpoint) {
                    $authorization = $token === null
                        ? 'Basic '.base64_encode($config[ 'username' ].':'.$config[ 'password' ])
                        : 'Bearer '.$token;
                    return $executor->send($transport, $request->withHeader('Authorization', $authorization), $settings, $proxy, $connection, $endpoint);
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
    public function resourceRequest(string $connection, string $resource, string $operation, string $method, #[\SensitiveParameter] string $path,
        #[\SensitiveParameter] ?array $body, array $expected): array
    {
        try {
            $config = $this->getConnectionConfig($connection);
            if (!in_array($config[ 'version' ] ?? null, [ 'OAuth2', 'BasicAuth' ], true)) {
                throw new InvalidArgumentException();
            }
            if ($config[ 'version' ] === 'BasicAuth'
                && (!is_string($config[ 'username' ] ?? null) || !is_string($config[ 'password' ] ?? null)
                    || !is_string($config[ 'baseUrl' ] ?? null) || !filter_var($config[ 'baseUrl' ], FILTER_VALIDATE_URL)
                    || array_intersect([ 'user', 'pass', 'query', 'fragment' ], array_keys(parse_url($config[ 'baseUrl' ]) ?: []))
                    || !in_array(strtolower(parse_url($config[ 'baseUrl' ], PHP_URL_SCHEME) ?? ''), [ 'http', 'https' ], true))) {
                throw new InvalidArgumentException();
            }
            $config[ '_mautic_response' ] = ResponseInterface::class;
            $response = $this->dispatchRequest($connection, $config, $method, $path, $body);
        } catch (InvalidArgumentException) {
            throw Errors\ConfigurationException::forOperation('Invalid Mautic connection configuration.', $connection, $resource, $operation);
        } catch (GuzzleException $e) {
            $timeout = ($e instanceof ConnectException || $e instanceof RequestException)
                && ($e->getHandlerContext()[ 'errno' ] ?? null) === 28;
            $exception = $timeout ? Errors\TimeoutException::class : Errors\TransportException::class;
            throw $exception::forOperation('Mautic API communication failed.', $connection, $resource, $operation);
        } catch (MauticException) {
            throw Errors\AuthenticationException::forOperation('Mautic authentication failed.', $connection, $resource, $operation);
        }

        if (!$response instanceof ResponseInterface) {
            throw Errors\InvalidResponseException::forOperation('The Mautic transport did not provide an HTTP response.', $connection, $resource, $operation);
        }

        $status = $response->getStatusCode();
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

    /**
     * Create the connection instance.
     *
     * @param array $config
     *
     * @return object
     */
    protected function createConnection( array $config ) : object
    {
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
