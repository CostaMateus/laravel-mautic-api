<?php

namespace CostaMateus\Mautic\Exceptions;

final class ContactSyncException extends MauticException
{
    public readonly string $errorCode;

    /** @internal */
    public function __construct(#[\SensitiveParameter] string $errorCode)
    {
        $this->errorCode = match ($errorCode) {
            'creation_not_authorizable',
            'creation_not_authorized',
            'database_identity_changed',
            'delete_not_authorized',
            'empty_creation',
            'identity_changed',
            'intent_changed_before_dispatch',
            'invalid_field_map',
            'invalid_field_value',
            'invalid_link_id',
            'invalid_lock_store',
            'invalid_model_identity',
            'invalid_queue_budget',
            'invalid_remote_destination',
            'invalid_remote_id',
            'link_busy',
            'link_not_found',
            'local_identity_conflict',
            'open_transaction',
            'operation_budget_exhausted',
            'persistence_failure',
            'reconciliation_required',
            'reconciliation_unavailable',
            'remote_destination_changed',
            'remote_identity_conflict',
            'remote_identity_unconfirmed',
            'required_field_missing',
            'retry_not_ready',
            'retry_unavailable',
            'state_conflict',
            'transaction_callback_unavailable',
            'unauthorized_database',
            'unauthorized_model',
            'unresolved_incarnation',
            'worker_active' => $errorCode,
            default => 'local_sync_failure',
        };
        parent::__construct('Mautic contact synchronization failed ('.$this->errorCode.').');
    }
}
