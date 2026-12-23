<?php
namespace CostaMateus\Mautic\Responses;

use Illuminate\Support\Arr;

final readonly class MauticResponse extends ResponseMetadata
{
    /** @internal */
    public function __construct(private array $normalized, array $raw, int $status, string $connection, string $resource, string $operation)
    {
        parent::__construct($raw, $status, $connection, $resource, $operation);
    }

    public function data(?string $key = null, mixed $default = null): mixed
    {
        return $key === null ? $this->normalized : Arr::get($this->normalized, $key, $default);
    }

    public function has(string $key): bool { return Arr::has($this->normalized, $key); }
    public function toArray(): array { return $this->normalized; }
}
