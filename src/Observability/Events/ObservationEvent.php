<?php

namespace CostaMateus\Mautic\Observability\Events;

use CostaMateus\Mautic\Observability\Data\ConnectionDescriptor;
use CostaMateus\Mautic\Observability\Enums\AuthenticationMethod;
use CostaMateus\Mautic\Observability\Enums\Source;

abstract readonly class ObservationEvent implements \JsonSerializable
{
    public int $schemaVersion;
    public string $eventId;
    public string $occurredAt;
    public string $connectionId;
    public AuthenticationMethod $authenticationMethod;

    protected function __construct(
        ConnectionDescriptor $connection,
        public ?string $operationId,
        public Source $source,
        public ?int $durationMs,
    ) {
        if ($operationId !== null && !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $operationId)) {
            throw new \InvalidArgumentException('Invalid observation operation identifier.');
        }
        if ($durationMs !== null && $durationMs < 0) {
            throw new \InvalidArgumentException('Invalid observation duration.');
        }

        $this->schemaVersion = 1;
        $this->eventId = self::identifier();
        $this->occurredAt = gmdate('Y-m-d\\TH:i:s\\Z');
        $this->connectionId = $connection->connectionId;
        $this->authenticationMethod = $connection->authenticationMethod;
    }

    /** @internal */
    public static function identifier(): string
    {
        $bytes = random_bytes(16);
        $bytes[ 6 ] = chr((ord($bytes[ 6 ]) & 0x0f) | 0x40);
        $bytes[ 8 ] = chr((ord($bytes[ 8 ]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    protected static function validateStatus(?int $status): void
    {
        if ($status !== null && ($status < 100 || $status > 599)) {
            throw new \InvalidArgumentException('Invalid observation HTTP status.');
        }
    }

    protected function commonFields(): array
    {
        return [
            'schema_version' => $this->schemaVersion,
            'event_id' => $this->eventId,
            'operation_id' => $this->operationId,
            'occurred_at' => $this->occurredAt,
            'connection_id' => $this->connectionId,
            'authentication_method' => $this->authenticationMethod->value,
            'source' => $this->source->value,
            'duration_ms' => $this->durationMs,
        ];
    }
}
