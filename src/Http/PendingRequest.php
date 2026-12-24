<?php

namespace CostaMateus\Mautic\Http;

use Closure;
use CostaMateus\Mautic\Exceptions\ConfigurationException;
use LogicException;
use CostaMateus\Mautic\Observability\Enums\OperationType;

final readonly class PendingRequest
{
    private const RESERVED = [
        'authorization', 'proxy-authorization', 'cookie', 'cookie2', 'host', 'content-length', 'transfer-encoding',
        'content-type', 'content-encoding', 'connection', 'proxy-connection', 'te', 'trailer', 'upgrade', 'expect',
        'x-http-method', 'x-http-method-override', 'x-method-override', 'forwarded', 'x-original-url', 'x-rewrite-url',
        'x-original-method', 'x-forwarded-method', 'x-original-uri', 'x-rewrite-uri', 'x-host', 'via',
    ];

    /** @internal */
    public function __construct(private string $connection, private Closure $dispatch,
        #[\SensitiveParameter] private array $state = [], private ?Closure $observe = null) {}

    private function with(#[\SensitiveParameter] array $state): self
    {
        return new self($this->connection, $this->dispatch, $state + $this->state, $this->observe);
    }

    public function asForm(): self { return $this->format('form'); }
    public function asJson(): self { return $this->format('json'); }
    public function asMultipart(): self { return $this->format('multipart'); }

    private function format(string $format): self
    {
        $previous = $this->state[ 'format' ] ?? null;
        if (($format === 'multipart' && (($previous !== null && $previous !== 'multipart') || isset($this->state[ 'body' ])))
            || ($previous === 'multipart' && $format !== 'multipart')) {
            throw $this->invalid('Conflicting multipart body format.');
        }
        return $this->with([ 'format' => $format ]);
    }

    public function attach(#[\SensitiveParameter] string $name, #[\SensitiveParameter] mixed $contents,
        #[\SensitiveParameter] ?string $filename = null, ?string $contentType = null): self
    {
        if (!is_string($contents) && !(is_resource($contents) && get_resource_type($contents) === 'stream')
            && !$contents instanceof \Psr\Http\Message\StreamInterface) {
            throw $this->invalid('Invalid multipart source.');
        }
        return $this->attachment($name, $contents, $filename, $contentType, false);
    }

    public function attachFile(#[\SensitiveParameter] string $name, #[\SensitiveParameter] string $path,
        #[\SensitiveParameter] ?string $filename = null, ?string $contentType = null): self
    {
        if ($path === '' || str_contains($path, '://') || preg_match('/[\x00-\x1f\x7f]/', $path)
            || (PHP_OS_FAMILY === 'Windows' && str_starts_with(str_replace('\\', '/', $path), '//'))) {
            throw $this->invalid('Invalid local multipart source.');
        }
        return $this->attachment($name, $path, $filename ?? basename($path), $contentType, true);
    }

    private function attachment(#[\SensitiveParameter] string $name, #[\SensitiveParameter] mixed $source,
        #[\SensitiveParameter] ?string $filename, ?string $contentType, bool $file): self
    {
        MultipartUpload::validateName($name);
        if ($filename !== null) {
            MultipartUpload::validateName($filename);
        }
        if ($contentType !== null && !preg_match('~^[a-zA-Z0-9!#$%&^_.+-]+/[a-zA-Z0-9!#$%&^_.+-]+$~D', $contentType)) {
            throw $this->invalid('Invalid multipart content type.');
        }
        return $this->asMultipart()->with([
            'attachments' => [ ...($this->state[ 'attachments' ] ?? []), [ $name, $source, $filename, $contentType, $file ] ],
        ]);
    }

    public function maxUploadBytes(int $bytes): self
    {
        if ($bytes < 1 || $bytes > 104857600) {
            throw $this->invalid('Invalid upload byte limit.');
        }
        return $this->with([ 'upload_max' => $bytes ]);
    }

    public function allowJson(bool $allow = true): self { return $this->with([ 'download_json' => $allow ]); }
    public function validateZip(bool $validate = true): self { return $this->with([ 'download_zip' => $validate ]); }

    public function download(#[\SensitiveParameter] string $endpoint, #[\SensitiveParameter] string $destination,
        ?int $maxBytes = null, bool $overwrite = false): MauticDownloadResponse
    {
        $operation = function () use ($endpoint, $destination, $maxBytes, $overwrite): MauticDownloadResponse {
            $this->validateEndpoint('GET', $endpoint);
            if (($this->state[ 'format' ] ?? null) === 'multipart' || isset($this->state[ 'body' ])
                || ($this->state[ 'retry' ][ 'enabled' ] ?? false)) {
                throw $this->invalid('Conflicting download options.');
            }
            $headers = $this->state[ 'headers' ] ?? [];
            $query = implode('&', array_filter($this->state[ 'query' ] ?? [], static fn (string $part): bool => $part !== ''));
            $transfer = new DownloadTransfer($destination, $overwrite, $this->state[ 'download_json' ] ?? false,
                in_array('text/html', array_map('strtolower', $headers[ 'accept' ] ?? []), true),
                $this->state[ 'download_zip' ] ?? false, $maxBytes);
            return ($this->dispatch)($this->connection, 'GET', $endpoint, $endpoint.($query === '' ? '' : '?'.$query), $headers, null,
                array_intersect_key($this->state, array_flip([ 'timeout', 'connect_timeout' ])), $transfer);
        };
        return $this->observe === null ? $operation() : ($this->observe)(OperationType::Download, 'GET', $operation);
    }

    public function withQueryParameters(#[\SensitiveParameter] array $query): self
    {
        return $this->with([ 'query' => $this->queryParts($query) + ($this->state[ 'query' ] ?? []) ]);
    }

    public function withJsonBody(#[\SensitiveParameter] mixed $value): self
    {
        $this->asJson();
        try {
            return $this->with([ 'format' => 'json', 'body' => json_encode($value, JSON_THROW_ON_ERROR) ]);
        } catch (\Throwable) {
            throw $this->invalid('Cannot encode the HTTP request as JSON.');
        }
    }

    public function withHeaders(#[\SensitiveParameter] array $headers): self
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            if (!is_string($name) || !preg_match("/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/D", $name)) {
                throw $this->invalid('Invalid HTTP header name.');
            }
            $name = strtolower($name);
            if (in_array($name, self::RESERVED, true) || str_starts_with($name, 'x-forwarded-') || str_starts_with($name, 'proxy-')) {
                throw $this->invalid('Reserved HTTP header.');
            }
            $values = is_array($value) ? array_values($value) : [ $value ];
            if ($values === []) {
                throw $this->invalid('An HTTP header requires a value.');
            }
            $snapshot = [];
            foreach ($values as $item) {
                if (!is_string($item) || preg_match('/[\x00-\x1f\x7f]/', $item)) {
                    throw $this->invalid('Invalid HTTP header value.');
                }
                $snapshot[] = $item;
            }
            $normalized[ $name ] = $snapshot;
        }
        return $this->with([ 'headers' => $normalized + ($this->state[ 'headers' ] ?? []) ]);
    }

    public function accept(#[\SensitiveParameter] string $contentType): self { return $this->withHeaders([ 'accept' => $contentType ]); }
    public function acceptJson(): self { return $this->accept('application/json'); }
    public function timeout(float $seconds): self { return $this->with([ 'timeout' => $seconds ]); }
    public function connectTimeout(float $seconds): self { return $this->with([ 'connect_timeout' => $seconds ]); }
    public function retry(int $maxAttempts, int $delayMilliseconds = 250): self
    {
        return $this->with([ 'retry' => [ 'enabled' => true, 'max_attempts' => $maxAttempts, 'initial_delay_ms' => $delayMilliseconds ] ]);
    }
    public function withoutRetries(): self { return $this->with([ 'retry' => [ 'enabled' => false ] ]); }

    public function get(#[\SensitiveParameter] string $endpoint, #[\SensitiveParameter] array $query = []): MauticHttpResponse { return $this->send('GET', $endpoint, $query); }
    public function head(#[\SensitiveParameter] string $endpoint, #[\SensitiveParameter] array $query = []): MauticHttpResponse { return $this->send('HEAD', $endpoint, $query); }
    public function post(#[\SensitiveParameter] string $endpoint, #[\SensitiveParameter] array $data = []): MauticHttpResponse { return $this->send('POST', $endpoint, $data); }
    public function put(#[\SensitiveParameter] string $endpoint, #[\SensitiveParameter] array $data = []): MauticHttpResponse { return $this->send('PUT', $endpoint, $data); }
    public function patch(#[\SensitiveParameter] string $endpoint, #[\SensitiveParameter] array $data = []): MauticHttpResponse { return $this->send('PATCH', $endpoint, $data); }
    public function delete(#[\SensitiveParameter] string $endpoint, #[\SensitiveParameter] array $data = []): MauticHttpResponse { return $this->send('DELETE', $endpoint, $data); }

    public function send(string $method, #[\SensitiveParameter] string $endpoint, #[\SensitiveParameter] array $data = []): MauticHttpResponse
    {
        $operation = function () use ($method, $endpoint, $data): MauticHttpResponse {
            $method = strtoupper($method);
            $this->validateEndpoint($method, $endpoint);
            $read = $method === 'GET' || $method === 'HEAD';
            $format = $this->state[ 'format' ] ?? 'form';
            $explicit = $this->state[ 'body' ] ?? null;
            if ($explicit !== null && ($read || $data !== [] || $format !== 'json')) {
                throw $this->invalid('Conflicting HTTP request body options.');
            }

            $headers = $this->state[ 'headers' ] ?? [];
            $query = implode('&', array_filter(($read ? $this->queryParts($data) : []) + ($this->state[ 'query' ] ?? []),
                static fn (string $part): bool => $part !== ''));
            $body = null;
            if ($format === 'multipart') {
                if (!in_array($method, [ 'POST', 'PUT', 'PATCH' ], true) || ($this->state[ 'retry' ][ 'enabled' ] ?? false)) {
                    throw $this->invalid('Conflicting multipart method or retry policy.');
                }
                $body = new MultipartUpload($this->state[ 'attachments' ] ?? [], $data);
            } elseif (!$read && ($data !== [] || $explicit !== null || $format === 'json')) {
                try {
                    $body = $format === 'json' ? ($explicit ?? json_encode($data, JSON_THROW_ON_ERROR)) : http_build_query($data, '', '&');
                } catch (\Throwable) {
                    throw $this->invalid('Cannot encode the HTTP request as JSON.');
                }
                $headers[ 'content-type' ] = $format === 'json' ? 'application/json' : 'application/x-www-form-urlencoded';
            }
            return ($this->dispatch)($this->connection, $method, $endpoint, $endpoint.($query === '' ? '' : '?'.$query), $headers, $body,
                array_intersect_key($this->state, array_flip([ 'timeout', 'connect_timeout', 'retry', 'upload_max' ])));
        };
        $type = ($this->state[ 'format' ] ?? null) === 'multipart' ? OperationType::Upload : OperationType::AdvancedHttp;
        return $this->observe === null ? $operation() : ($this->observe)($type, $method, $operation);
    }

    private function validateEndpoint(string $method, #[\SensitiveParameter] string $endpoint): void
    {
        if (!in_array($method, [ 'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE' ], true)
            || !preg_match('#^[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*$#D', $endpoint)
            || array_intersect(explode('/', $endpoint), [ '.', '..' ])) {
            throw $this->invalid('Invalid HTTP method or relative Mautic endpoint.');
        }
    }

    private function queryParts(#[\SensitiveParameter] array $query): array
    {
        try {
            array_walk_recursive($query, function (#[\SensitiveParameter] mixed $value): void {
                if ($value !== null && !is_scalar($value)) {
                    throw $this->invalid('HTTP query values must be scalars, null, or arrays.');
                }
            });
        } catch (\Error) {
            throw $this->invalid('HTTP query values cannot be recursive.');
        }
        $parts = [];
        foreach ($query as $key => $value) {
            $parts[ $key ] = http_build_query([ $key => $value ], '', '&', PHP_QUERY_RFC3986);
        }
        return $parts;
    }

    private function invalid(string $message): ConfigurationException
    {
        return ConfigurationException::forOperation($message, $this->connection, '', 'http');
    }

    public function __debugInfo(): array { return [ 'connection' => $this->connection ]; }
    public function __serialize(): array { throw new LogicException('Pending HTTP requests cannot be serialized.'); }
}
