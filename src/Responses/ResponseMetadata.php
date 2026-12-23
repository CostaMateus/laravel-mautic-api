<?php
namespace CostaMateus\Mautic\Responses;

use CostaMateus\Mautic\Contracts\MauticResponseInterface;

/** @internal */
abstract readonly class ResponseMetadata implements MauticResponseInterface
{
    public function __construct(
        private array $original,
        private int $httpStatus,
        private string $connectionName,
        private string $resourceName,
        private string $operationName,
    ) {}

    public function raw(): array { return $this->original; }
    public function status(): int { return $this->httpStatus; }
    public function connection(): string { return $this->connectionName; }
    public function resource(): string { return $this->resourceName; }
    public function operation(): string { return $this->operationName; }

    public function toJson($options = 0): string
    {
        return json_encode($this->toArray(), $options | JSON_THROW_ON_ERROR);
    }

    public function jsonSerialize(): array { return $this->toArray(); }
}
