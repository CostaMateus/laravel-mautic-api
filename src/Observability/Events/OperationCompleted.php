<?php

namespace CostaMateus\Mautic\Observability\Events;

use CostaMateus\Mautic\Observability\Data\ConnectionDescriptor;
use CostaMateus\Mautic\Observability\Enums\{Source, OperationType, Resource, HttpMethod, Outcome, ErrorCategory};

final readonly class OperationCompleted extends ObservationEvent
{
    public function __construct(
        ConnectionDescriptor $connection,
        string $operationId,
        Source $source,
        ?int $durationMs,
        public OperationType $operationType,
        public Resource $resource,
        public HttpMethod $method,
        public Outcome $outcome,
        public ?int $httpStatus,
        public ?ErrorCategory $errorCategory,
        public ?int $attemptCount,
    ) {
        parent::__construct($connection, $operationId, $source, $durationMs);
        self::validateStatus($httpStatus);
        if ($attemptCount !== null && $attemptCount < 0) {
            throw new \InvalidArgumentException('Invalid observation attempt count.');
        }
    }

    public function jsonSerialize(): array
    {
        return [
            ...$this->commonFields(),
            'operation_type' => $this->operationType->value,
            'resource' => $this->resource->value,
            'method' => $this->method->value,
            'outcome' => $this->outcome->value,
            'http_status' => $this->httpStatus,
            'error_category' => $this->errorCategory?->value,
            'attempt_count' => $this->attemptCount,
        ];
    }
}
