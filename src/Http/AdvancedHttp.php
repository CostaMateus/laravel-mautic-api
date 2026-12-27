<?php

namespace CostaMateus\Mautic\Http;

use Closure;
use CostaMateus\Mautic\Authentication\ClientCredentialsTokens;
use CostaMateus\Mautic\Contracts\BoundedHttpTransportInterface;
use CostaMateus\Mautic\Exceptions as Errors;
use CostaMateus\Mautic\Factories\MauticFactory;
use GuzzleHttp\Exception\GuzzleException;
use InvalidArgumentException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** @internal */
final class AdvancedHttp
{
    public const DEFAULTS = [
        'upload' => [ 'max_bytes' => 104857600, 'timeout' => 120 ],
        'download' => [ 'max_bytes' => 104857600, 'timeout' => 120 ],
        'connect_timeout' => 5.0, 'timeout' => 30.0, 'max_response_bytes' => 10485760,
        'retry' => [
            'enabled' => false, 'max_attempts' => 3, 'initial_delay_ms' => 250, 'max_delay_ms' => 2000,
            'max_elapsed_ms' => 30000, 'backoff' => 'exponential', 'jitter' => true, 'respect_retry_after' => true,
        ],
    ];

    public function __construct(
        private readonly ?Closure $clock = null,
        private readonly ?Closure $sleep = null,
        private readonly ?Closure $jitter = null,
        private readonly ?Closure $wallClock = null,
    ) {}

    public function settings(mixed $global, mixed $connection, array $explicit, string $method): array
    {
        foreach ([ $global, $connection, $explicit ] as $layer) {
            if (!is_array($layer) || (array_key_exists('retry', $layer) && !is_array($layer[ 'retry' ]))) {
                throw new InvalidArgumentException('Invalid HTTP settings.');
            }
        }
        $settings = array_replace_recursive(self::DEFAULTS, $global, $connection, $explicit);
        $retry = &$settings[ 'retry' ];
        foreach ([ 'timeout', 'connect_timeout' ] as $key) {
            $value = $settings[ $key ];
            if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0.001 || $value > PHP_INT_MAX / 1000) {
                throw new InvalidArgumentException('Invalid HTTP timeout.');
            }
        }
        foreach ([ 'max_attempts', 'initial_delay_ms', 'max_delay_ms', 'max_elapsed_ms' ] as $key) {
            if (!is_int($retry[ $key ]) || $retry[ $key ] < 1) {
                throw new InvalidArgumentException('Invalid HTTP retry settings.');
            }
        }
        if (!is_int($settings[ 'max_response_bytes' ]) || $settings[ 'max_response_bytes' ] < 1
            || $retry[ 'max_attempts' ] > 5 || $retry[ 'max_delay_ms' ] > 2000 || $retry[ 'initial_delay_ms' ] > $retry[ 'max_delay_ms' ]
            || $retry[ 'backoff' ] !== 'exponential' || !is_bool($retry[ 'enabled' ]) || !is_bool($retry[ 'jitter' ])
            || !is_bool($retry[ 'respect_retry_after' ])) {
            throw new InvalidArgumentException('Invalid HTTP limits or retry policy.');
        }
        if (!in_array($method, [ 'GET', 'HEAD' ], true)) {
            if (($explicit[ 'retry' ][ 'enabled' ] ?? false) === true) {
                throw new InvalidArgumentException('Retries are restricted to GET and HEAD.');
            }
            $retry[ 'enabled' ] = false;
        }
        return $settings;
    }

    public function destination(#[\SensitiveParameter] array $config): array
    {
        if (($config[ 'version' ] ?? null) === 'OAuth2' && MauticFactory::oauthGrant($config) === 'client_credentials') {
            [ $base, $options ] = ClientCredentialsTokens::transport($config);
            return [ $base, isset($options[ 'proxy' ]) ];
        }
        $base = $config[ 'baseUrl' ] ?? '';
        $parts = is_string($base) ? parse_url($base) : false;
        if (!$parts || !filter_var($base, FILTER_VALIDATE_URL)
            || !in_array(strtolower($parts[ 'scheme' ] ?? ''), [ 'https', 'http' ], true)
            || array_intersect(array_keys($parts), [ 'user', 'pass', 'query', 'fragment' ])
            || preg_match('/[\x00-\x20\x7f\\\\]/', $base)
            || !in_array($config[ 'version' ] ?? null, [ 'BasicAuth', 'OAuth2' ], true)
            || ($config[ 'version' ] === 'BasicAuth' && (!is_string($config[ 'username' ] ?? null) || !is_string($config[ 'password' ] ?? null)))) {
            throw new InvalidArgumentException('Invalid HTTP connection.');
        }
        return [ rtrim($base, '/'), false ];
    }

    public function send(BoundedHttpTransportInterface $transport, #[\SensitiveParameter] RequestInterface $request,
        #[\SensitiveParameter] array $settings, bool $noProxy, string $connection, string $endpoint,
        ?\CostaMateus\Mautic\Observability\ObservationRuntime $observation = null): ResponseInterface
    {
        $method = $request->getMethod();
        $policy = $settings[ 'retry' ];
        $attempts = $policy[ 'enabled' ] ? $policy[ 'max_attempts' ] : 1;
        $deadline = $this->now() + $policy[ 'max_elapsed_ms' ];
        $remaining = $policy[ 'max_elapsed_ms' ];
        for ($attempt = 1; ; $attempt++) {
            $response = null;
            $error = null;
            $retryAfter = null;
            $timeout = $settings[ 'timeout' ];
            if ($policy[ 'enabled' ]) {
                $timeout = min($timeout, $remaining / 1000);
            }
            try {
                $send = fn () => $transport->send($request, new TransportOptions(
                    connectTimeout: min($timeout, $settings[ 'connect_timeout' ]), timeout: $timeout,
                    allowRedirects: false, httpErrors: false, verifyTls: true, disableProxy: $noProxy,
                    maxResponseBytes: $settings[ 'max_response_bytes' ],
                    downloadSink: $settings[ 'download_sink' ] ?? null,
                    downloadErrorBytes: $settings[ 'download_error_bytes' ] ?? null,
                ));
                $response = $observation === null ? $send() : $observation->attempt($send);
                $eligible = in_array($response->getStatusCode(), [ 429, 502, 503, 504 ], true);
                $retryAfter = $this->retryAfter($response);
            } catch (Errors\FileTransferException $failure) {
                throw $failure::forOperation($failure->getMessage(), $connection, $endpoint, $method, $failure->getStatusCode());
            } catch (Errors\ResponseSizeExceededException $failure) {
                throw Errors\ResponseSizeExceededException::forOperation('Mautic response exceeded its size limit.', $connection, $endpoint, $method,
                    $failure->getStatusCode() ?? ($failure->getCode() ?: null));
            } catch (GuzzleException $failure) {
                $context = method_exists($failure, 'getHandlerContext') ? $failure->getHandlerContext() : [];
                $received = $failure instanceof \GuzzleHttp\Exception\RequestException ? $failure->getResponse() : null;
                $status = $received?->getStatusCode() ?? (int) ($context[ 'http_code' ] ?? 0);
                $retryAfter = $this->retryAfter($received);
                $received?->getBody()->close();
                $errno = $context[ 'errno' ] ?? null;
                $eligible = in_array($errno, [ 7, 18, 28, 52, 55, 56 ], true)
                    && ($status === 0 || in_array($status, [ 429, 502, 503, 504 ], true));
                $class = match (true) {
                    $status === 401 => Errors\AuthenticationException::class,
                    $status === 403 => Errors\AuthorizationException::class,
                    $errno === 28 => Errors\TimeoutException::class,
                    default => Errors\TransportException::class,
                };
                $error = $class::forOperation('Mautic API communication failed.', $connection, $endpoint, $method, $status ?: null);
            } catch (\Throwable $failure) {
                if ($transport instanceof \CostaMateus\Mautic\Testing\FakeTransport) {
                    throw $failure;
                }
                throw Errors\TransportException::forOperation('Mautic API transport failed.', $connection, $endpoint, $method);
            }
            if (!$eligible || $attempt >= $attempts) {
                return $response ?? throw $error;
            }

            $backoff = (int) min($policy[ 'max_delay_ms' ], $policy[ 'initial_delay_ms' ] * (2 ** ($attempt - 1)));
            try {
                $delay = $policy[ 'jitter' ] ? ($this->jitter ?? random_int(...))(0, $backoff) : $backoff;
                if ($policy[ 'respect_retry_after' ]) {
                    $delay = max($delay, 1000 * ($retryAfter ?? 0));
                }
                if ($delay + 1 > $deadline - $this->now()) {
                    return $response ?? throw $error;
                }
                ($this->sleep ?? static fn (int $milliseconds) => usleep($milliseconds * 1000))((int) $delay);
            } catch (\Throwable $retryFailure) {
                if ($retryFailure !== $error) {
                    $response?->getBody()->close();
                }
                throw $retryFailure;
            }
            $remaining = floor($deadline - $this->now());
            if ($remaining < 1) {
                return $response ?? throw $error;
            }
            $response?->getBody()->close();
            $remaining = floor($deadline - $this->now());
            if ($remaining < 1) {
                if ($response !== null) {
                    $this->throwHttpFailure($response, $connection, $method, $endpoint);
                }
                throw $error;
            }
        }
    }

    public function response(#[\SensitiveParameter] ResponseInterface $response, string $connection, string $method, string $endpoint, int $limit): MauticHttpResponse
    {
        $status = $response->getStatusCode();
        $stream = $response->getBody();
        try {
            if ($status < 200 || $status >= 300) {
                $this->throwHttpFailure($response, $connection, $method, $endpoint);
            }
            $content = '';
            if ($method !== 'HEAD' && !in_array($status, [ 204, 205 ], true)) {
                while (!$stream->eof()) {
                    try {
                        $chunk = $stream->read(min(8192, max(1, $limit - strlen($content))));
                    } catch (\Throwable) {
                        throw Errors\TransportException::forOperation('Mautic response could not be read.', $connection, $endpoint, $method, $status);
                    }
                    if ($chunk === '' && !$stream->eof()) {
                        throw Errors\InvalidResponseException::forOperation('Mautic response stream made no progress.', $connection, $endpoint, $method, $status);
                    }
                    if (strlen($chunk) > $limit - strlen($content)) {
                        throw Errors\ResponseSizeExceededException::forOperation('Mautic response exceeded its size limit.', $connection, $endpoint, $method, $status);
                    }
                    $content .= $chunk;
                }
            }
            return new MauticHttpResponse($status, $connection, $method, $endpoint, $content, $response->getHeaders());
        } finally {
            $stream->close();
        }
    }

    public function completeDownload(#[\SensitiveParameter] ResponseInterface $response, #[\SensitiveParameter] DownloadTransfer $download,
        string $connection, string $endpoint): MauticDownloadResponse
    {
        try {
            if ($response->getStatusCode() !== 200) {
                $this->throwHttpFailure($response, $connection, 'GET', $endpoint);
            }
            return $download->publish($response, $connection, $endpoint);
        } finally {
            $response->getBody()->close();
        }
    }

    private function throwHttpFailure(#[\SensitiveParameter] ResponseInterface $response, string $connection, string $method, string $endpoint): never
    {
        $status = $response->getStatusCode();
        $class = match (true) {
            $status === 401 => Errors\AuthenticationException::class,
            $status === 403 => Errors\AuthorizationException::class,
            $status === 404 => Errors\ResourceNotFoundException::class,
            $status === 422 => Errors\ValidationException::class,
            $status === 429 => Errors\RateLimitException::class,
            $status >= 500 => Errors\ServerException::class,
            default => Errors\ApiException::class,
        };
        throw $class::forOperation("Mautic API operation failed (HTTP $status).", $connection, $endpoint, $method, $status, [], $this->retryAfter($response));
    }

    private function retryAfter(#[\SensitiveParameter] ?ResponseInterface $response): ?int
    {
        $value = trim($response?->getHeaderLine('Retry-After') ?? '');
        if (ctype_digit($value)) {
            return (int) $value;
        }
        if (!preg_match('/^[A-Z][a-z]{2}, \d{2} [A-Z][a-z]{2} \d{4} \d{2}:\d{2}:\d{2} GMT$/D', $value)) {
            return null;
        }
        $date = strtotime($value);
        return $date === false || gmdate('D, d M Y H:i:s \G\M\T', $date) !== $value
            ? null : max(0, $date - ($this->wallClock ?? time(...))());
    }

    private function now(): float
    {
        return $this->clock ? ($this->clock)() : hrtime(true) / 1000000;
    }
}
