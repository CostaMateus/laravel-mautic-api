<?php
namespace CostaMateus\Mautic\Resources;

use CostaMateus\Mautic\Mautic;
use CostaMateus\Mautic\Responses\MauticResponse;
use CostaMateus\Mautic\Responses\MauticCollectionResponse;
use CostaMateus\Mautic\Exceptions\InvalidResponseException;
use InvalidArgumentException;

/** @internal */
abstract class Resource
{
    protected const NAME = '';
    protected const ENTITY = '';

    public function __construct(private readonly Mautic $manager, protected readonly string $connection,
        #[\SensitiveParameter] private readonly ?\Closure $beforeSend = null) {}

    public function get(int $id): MauticResponse
    {
        return $this->observe('GET', fn () => $this->entity('get', 'GET', static::NAME.'/'.$this->id($id), null, [ 200 ]));
    }

    public function getList(
        #[\SensitiveParameter] ?string $search = null,
        int $start = 0,
        ?int $limit = null,
        ?string $orderBy = null,
        ?string $orderByDir = null,
        ?bool $publishedOnly = null,
        ?bool $minimal = null,
    ): MauticCollectionResponse {
        return $this->observe('GET', function () use ($search, $start, $limit, $orderBy, $orderByDir, $publishedOnly, $minimal): MauticCollectionResponse {
            $orderByDir = $orderByDir === null ? null : strtolower($orderByDir);
            if ($start < 0 || ($limit !== null && $limit < 1)
                || ($orderByDir !== null && !in_array($orderByDir, [ 'asc', 'desc' ], true))) {
                throw new InvalidArgumentException('Invalid Mautic pagination or sort direction.');
            }
            $published = $publishedOnly;
            $query = array_filter(
                compact('search', 'start', 'limit', 'orderBy', 'orderByDir', 'published', 'minimal'),
                static fn ($value) => $value !== null,
            );
            [ $raw, $status ] = $this->exchange('getList', 'GET', static::NAME.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986), null, [ 200 ]);
            $items = $raw[ static::NAME ] ?? null;
            $total = $raw[ 'total' ] ?? null;
            if (is_string($total) && ctype_digit($total)) {
                $digits = ltrim($total, '0') ?: '0';
                $total = filter_var($digits, FILTER_VALIDATE_INT);
            }
            if (!is_array($items) || !is_int($total) || $total < 0) {
                throw $this->invalid('getList', $status);
            }
            foreach ($items as $item) {
                if (!is_array($item) || array_is_list($item)) {
                    throw $this->invalid('getList', $status);
                }
            }

            return new MauticCollectionResponse(array_values($items), $total, $start, $limit, $raw, $status, $this->connection, static::NAME, 'getList');
        });
    }

    public function create(#[\SensitiveParameter] array $data): MauticResponse
    {
        return $this->observe('POST', fn () => $this->entity('create', 'POST', static::NAME.'/new', $this->payload($data), [ 201 ]));
    }

    public function update(int $id, #[\SensitiveParameter] array $data): MauticResponse
    {
        return $this->observe('PATCH', fn () => $this->entity('update', 'PATCH', static::NAME.'/'.$this->id($id).'/edit', $this->payload($data), [ 200 ]));
    }

    public function replace(int $id, #[\SensitiveParameter] array $data): MauticResponse
    {
        return $this->observe('PUT', fn () => $this->entity('replace', 'PUT', static::NAME.'/'.$this->id($id).'/edit', $this->payload($data), [ 200, 201 ]));
    }

    public function delete(int $id): MauticResponse
    {
        return $this->observe('DELETE', fn () => $this->entity('delete', 'DELETE', static::NAME.'/'.$this->id($id).'/delete', null, [ 200, 204 ]));
    }

    protected function id(int $id): int
    {
        if ($id < 1) {
            throw new InvalidArgumentException('Mautic IDs must be positive.');
        }

        return $id;
    }

    private function payload(#[\SensitiveParameter] array $data): array
    {
        if ($data === []) {
            throw new InvalidArgumentException('The Mautic payload cannot be empty.');
        }

        return $data;
    }

    private function entity(string $operation, string $method, #[\SensitiveParameter] string $path, #[\SensitiveParameter] ?array $body, array $expected): MauticResponse
    {
        [ $raw, $status ] = $this->exchange($operation, $method, $path, $body, $expected);
        $data = $raw[ static::ENTITY ] ?? null;
        if ($operation === 'delete' && !array_key_exists(static::ENTITY, $raw)) {
            $data = $raw;
        }
        if (!is_array($data) || (array_is_list($data) && $operation !== 'delete')) {
            throw $this->invalid($operation, $status);
        }

        return $this->response($data, $raw, $status, $operation);
    }

    protected function observe(string $method, #[\SensitiveParameter] callable $operation): mixed
    {
        return $this->manager->observeResourceOperation($this->connection, static::NAME, $method, $operation);
    }

    protected function exchange(string $operation, string $method, #[\SensitiveParameter] string $path, #[\SensitiveParameter] ?array $body, array $expected): array
    {
        if ($this->beforeSend !== null) {
            return $this->manager->guardedResourceRequest($this->connection, static::NAME, $operation, $method, $path, $body,
                $expected, $this->beforeSend);
        }
        return $this->manager->resourceRequest($this->connection, static::NAME, $operation, $method, $path, $body, $expected);
    }

    protected function response(#[\SensitiveParameter] array $data, array $raw, int $status, string $operation): MauticResponse
    {
        return new MauticResponse($data, $raw, $status, $this->connection, static::NAME, $operation);
    }

    protected function invalid(string $operation, int $status): InvalidResponseException
    {
        return InvalidResponseException::forOperation('Unexpected Mautic response.', $this->connection, static::NAME, $operation, $status);
    }

    public function __serialize(): array
    {
        throw new \LogicException('Mautic runtime handles cannot be serialized.');
    }

    public function __debugInfo(): array
    {
        return [ 'connection' => $this->connection ];
    }
}
