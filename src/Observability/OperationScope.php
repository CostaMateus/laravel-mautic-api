<?php

namespace CostaMateus\Mautic\Observability;

use CostaMateus\Mautic\Observability\Data\ConnectionDescriptor;
use CostaMateus\Mautic\Observability\Enums\{ErrorCategory, HttpMethod, OperationType, Outcome, Resource, Source};

/** @internal */
final class OperationScope
{
    public int $attempts = 0;
    public array $events = [];
    public ?int $status = null;
    public ?ErrorCategory $error = null;
    public Outcome $outcome = Outcome::Unknown;

    public function __construct(
        public readonly ConnectionDescriptor $connection,
        public readonly string $id,
        public readonly Source $source,
        public readonly OperationType $type,
        public readonly Resource $resource,
        public readonly HttpMethod $method,
        public readonly int $started,
    ) {
    }
}
