<?php

namespace CostaMateus\Mautic\Observability\Events;

use CostaMateus\Mautic\Observability\Data\ConnectionDescriptor;
use CostaMateus\Mautic\Observability\Enums\{Source, HttpMethod, Outcome, ErrorCategory};

final readonly class TransportAttemptCompleted extends ObservationEvent
{
    public function __construct(
        ConnectionDescriptor $connection,
        string $operationId,
        Source $source,
        ?int $durationMs,
        public HttpMethod $method,
        public int $attemptNumber,
        public Outcome $outcome,
        public ?int $httpStatus,
        public ?ErrorCategory $errorCategory,
    ) {
        parent::__construct($connection, $operationId, $source, $durationMs);
        self::validateStatus($httpStatus);
        if ($attemptNumber < 1) {
            throw new \InvalidArgumentException('Invalid observation attempt number.');
        }
    }

    public function jsonSerialize(): array
    {
        return [
            ...$this->commonFields(),
            'method' => $this->method->value,
            'attempt_number' => $this->attemptNumber,
            'outcome' => $this->outcome->value,
            'http_status' => $this->httpStatus,
            'error_category' => $this->errorCategory?->value,
        ];
    }
}
