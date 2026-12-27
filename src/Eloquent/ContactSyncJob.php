<?php

namespace CostaMateus\Mautic\Eloquent;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/** @internal */
final class ContactSyncJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $timeout = 60;

    public function __construct(
        private readonly string $databaseConnection,
        private readonly string $linkId,
    ) {}

    public function handle(#[\SensitiveParameter] ContactSynchronization $sync): void
    {
        try {
            $sync->execute($this->databaseConnection, $this->linkId);
        } catch (\Illuminate\Database\QueryException) {
            throw new \CostaMateus\Mautic\Exceptions\ContactSyncException('persistence_failure');
        } catch (\CostaMateus\Mautic\Exceptions\ContactSyncException $failure) {
            throw new \CostaMateus\Mautic\Exceptions\ContactSyncException($failure->errorCode);
        } catch (\Throwable) {
            throw new \CostaMateus\Mautic\Exceptions\ContactSyncException('local_sync_failure');
        }
    }
}
