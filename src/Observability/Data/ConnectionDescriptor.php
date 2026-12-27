<?php

namespace CostaMateus\Mautic\Observability\Data;

use CostaMateus\Mautic\Observability\Enums\AuthenticationMethod;

final readonly class ConnectionDescriptor implements \JsonSerializable
{
    public function __construct(
        public string $connectionId,
        public AuthenticationMethod $authenticationMethod,
        public bool $isDefault,
    ) {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_-]{0,63}$/D', $connectionId)) {
            throw new \InvalidArgumentException('Invalid observation connection alias.');
        }
    }

    public function jsonSerialize(): array
    {
        return [
            'connection_id' => $this->connectionId,
            'authentication_method' => $this->authenticationMethod->value,
            'is_default' => $this->isDefault,
        ];
    }
}
