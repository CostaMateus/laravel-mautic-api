<?php

namespace CostaMateus\Mautic\Http;

use Closure;
use CostaMateus\Mautic\Exceptions\ConfigurationException;
use LogicException;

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
        #[\SensitiveParameter] private array $state = []) {}

    private function with(#[\SensitiveParameter] array $state): self
    {
        return new self($this->connection, $this->dispatch, $state + $this->state);
    }

    public function asForm(): self { return $this->with([ 'format' => 'form' ]); }
    public function asJson(): self { return $this->with([ 'format' => 'json' ]); }

    public function withQueryParameters(#[\SensitiveParameter] array $query): self
    {
        return $this->with([ 'query' => $this->queryParts($query) + ($this->state[ 'query' ] ?? []) ]);
    }

    public function withJsonBody(#[\SensitiveParameter] mixed $value): self
    {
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
        $method = strtoupper($method);
        if (!in_array($method, [ 'GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE' ], true)
            || !preg_match('#^[A-Za-z0-9._~-]+(?:/[A-Za-z0-9._~-]+)*$#D', $endpoint)
            || array_intersect(explode('/', $endpoint), [ '.', '..' ])) {
            throw $this->invalid('Invalid HTTP method or relative Mautic endpoint.');
        }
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
        if (!$read && ($data !== [] || $explicit !== null || $format === 'json')) {
            try {
                $body = $format === 'json' ? ($explicit ?? json_encode($data, JSON_THROW_ON_ERROR)) : http_build_query($data, '', '&');
            } catch (\Throwable) {
                throw $this->invalid('Cannot encode the HTTP request as JSON.');
            }
            $headers[ 'content-type' ] = $format === 'json' ? 'application/json' : 'application/x-www-form-urlencoded';
        }
        return ($this->dispatch)($this->connection, $method, $endpoint, $endpoint.($query === '' ? '' : '?'.$query), $headers, $body,
            array_intersect_key($this->state, array_flip([ 'timeout', 'connect_timeout', 'retry' ])));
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
