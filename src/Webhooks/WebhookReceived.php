<?php

namespace CostaMateus\Mautic\Webhooks;

final readonly class WebhookReceived
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public string $receiver,
        public string $connection,
        public string $type,
        #[\SensitiveParameter] public array $payload,
        public string $deliveryKey,
    ) {}
}
