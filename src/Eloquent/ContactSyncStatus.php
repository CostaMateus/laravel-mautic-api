<?php

namespace CostaMateus\Mautic\Eloquent;

use DateTimeImmutable;

final readonly class ContactSyncStatus
{
    public function __construct(
        public string $id,
        public ContactSyncState $state,
        public int $stateVersion,
        public int $desiredRevision,
        public int $appliedRevision,
        public ?string $errorCode,
        public ?int $httpStatus,
        public ?DateTimeImmutable $retryNotBefore,
        public DateTimeImmutable $updatedAt,
    ) {}
}
