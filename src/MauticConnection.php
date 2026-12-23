<?php
namespace CostaMateus\Mautic;

use CostaMateus\Mautic\Resources\Contacts;
use CostaMateus\Mautic\Resources\Emails;

final readonly class MauticConnection
{
    /** @internal */
    public function __construct(private Mautic $manager, private string $name) {}

    public function contacts(): Contacts { return new Contacts($this->manager, $this->name); }
    public function emails(): Emails { return new Emails($this->manager, $this->name); }
    public function http(): \CostaMateus\Mautic\Http\PendingRequest { return $this->manager->httpFor($this->name); }
    public function getConnectionName(): string { return $this->name; }

    public function __serialize(): array
    {
        throw new \LogicException('Mautic runtime handles cannot be serialized.');
    }

    public function __debugInfo(): array
    {
        return [ 'connection' => $this->name ];
    }
}
