<?php

namespace CostaMateus\Mautic\Observability\Events;

use CostaMateus\Mautic\Observability\Data\ConnectionDescriptor;
use CostaMateus\Mautic\Observability\Enums\{Source, AuthenticationAction, Outcome, ErrorCategory};

final readonly class AuthenticationCompleted extends ObservationEvent
{
    public function __construct(
        ConnectionDescriptor $connection,
        ?string $operationId,
        Source $source,
        ?int $durationMs,
        public AuthenticationAction $authenticationAction,
        public Outcome $outcome,
        public ?int $httpStatus,
        public ?ErrorCategory $errorCategory,
    ) {
        parent::__construct($connection, $operationId, $source, $durationMs);
        self::validateStatus($httpStatus);
        if ($source !== Source::Real) {
            throw new \InvalidArgumentException('Authentication observations must be real.');
        }
    }

    public function jsonSerialize(): array
    {
        return [
            ...$this->commonFields(),
            'authentication_action' => $this->authenticationAction->value,
            'outcome' => $this->outcome->value,
            'http_status' => $this->httpStatus,
            'error_category' => $this->errorCategory?->value,
        ];
    }
}
