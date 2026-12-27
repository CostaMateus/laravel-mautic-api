# Eloquent contact synchronization

Contact synchronization is opt-in and sends Laravel model changes to a named Mautic connection. A model must implement the synchronization contract, use the trait, and appear in the configured alias registry. Installing the package does not register models or run migrations.

```sh
php artisan vendor:publish --tag=mautic-contact-sync-migrations
php artisan migrate
```

Run the migration on every participating model write connection. Keep the OAuth and synchronization tables separate.

```php
use CostaMateus\Mautic\Contracts\SynchronizesMauticContact;
use CostaMateus\Mautic\Eloquent\SyncsMauticContact;
use Illuminate\Database\Eloquent\Model;

final class Customer extends Model implements SynchronizesMauticContact
{
    use SyncsMauticContact;

    public function mauticSyncModelType(): string { return 'customer'; }
    public function mauticSyncConnection(): string { return 'marketing'; }
    public function mauticSyncIncarnation(): string { return $this->registration_uuid; }
    public function mauticSyncFieldMap(): array
    {
        return ['firstname' => 'given_name', 'email' => 'marketing_email'];
    }
}
```

Register the model in `mautic.sync.models` with the key `customer`. Set `sync_instance_id` on `mautic.connections.marketing`. Treat the primary key and incarnation as immutable. Give each new row a fresh persisted incarnation when local keys can be reused. Connections to the same instance should use the same canonical base URL and instance identifier. Change the identifier when replacing an instance at the same URL.

Only the mapped fields are sent. Missing values, null, and empty strings are omitted. Zero and booleans are sent as form scalars. Return `FieldValue::Clear` from `transformMauticSyncField()` to request clearing a field. A create requires an eligible payload and any aliases declared by `mauticSyncRequiredFields()`. Updates with an empty eligible payload skip HTTP.

Keep mapping hooks deterministic and free of I/O. Transform the supplied persisted value explicitly when a model uses casts or accessors. Avoid implicit reads of other attributes and exclude credentials and sensitive fields from the map. Check each custom field's accepted type and format on the target instance. After changing a map, request synchronization manually for existing records that need the new mapping.

## Queues and recovery

Use `requestMauticSync()` to schedule an existing record and `mauticSyncStatus()` to inspect its state. Jobs reload the persistent record using the write connection. Model events do not cover bulk updates, silent operations, or SQL outside Eloquent. Call the manual API for affected records when applicable.

The job is dispatched after the model's transaction commits. For a distributed deployment, use a shared atomic cache store and a queue retry interval of at least 90 seconds. The job timeout is 60 seconds and the lock TTL is 180 seconds. When queue delivery fails after commit, the persisted intention is available for manual recovery. The database and queue do not commit atomically.

The worker attempts to acquire its lock without waiting. It checks its 60-second budget after authentication and reserves 12 seconds before dispatching a remote write. A custom transport must honor the request timeouts and dispatch guard. Set the queue's retry interval before enabling synchronization. The package checks the configured interval on the database, Redis, and Beanstalkd drivers. The sync driver runs in the calling process. The distributed laboratory used the database queue and an atomic database cache on Windows and WSL 2 backed by MariaDB.

The package uses typed Contacts requests with redirects disabled and connect and request timeouts of 5 and 10 seconds. When supplying a transport or a Guzzle client for synchronization, also disable retry middleware for contact writes. The package cannot count or prevent additional sends performed inside a custom transport.

A write with an uncertain outcome blocks further writes. Before calling `confirmRemoteContact()` or `confirmRemoteAbsence()`, verify the real outcome, ensure all previous workers are incapable of resuming, and read the current `stateVersion`. A GET verifies the contact ID and existence. The operator must verify that it belongs to the local entity. A successful POST can still have affected a pre-existing contact under Mautic's unique-field configuration. Review ownership and unique-field policies across all writers to the instance. The package cannot prevent external merges.

Remote deletion is disabled by default. A physical deletion can request it only when `shouldDeleteMauticContact()` authorizes it at deletion time and the worker can confirm authorization and the established target afterwards. Soft deletion pauses new operations. Restore does not release an indeterminate write.

## Testing

Use the same named connection under `Mautic::fake()`. For example, configure `POST contacts/new` to return status 201 with `['contact' => ['id' => 123]]`. Verify calls after a transaction commit and compare the recorded fields with your allowlist. A fake exercises local state and dispatch rules. Use an isolated real Mautic instance to check field semantics, deduplication, and infrastructure behavior.

## Operating states

- **Pending** means the desired revision remains to be sent or is being processed.
- **Synchronized** means the applied revision matches the desired revision.
- **RetryableFailure** requires an explicit retry once its preconditions are satisfied.
- **PermanentFailure** requires local correction or an operator decision.
- **Indeterminate** blocks automatic writes while delivery or remote effects remain uncertain.
- **DeletionPending** marks an authorized physical-deletion intent.
- **RemoteRemoved** records confirmed remote absence.
- **Detached** ends local synchronization for that link.

For an existing contact, `linkMauticContact($remoteId, $expectedStateVersion)` verifies the remote ID in the configured instance. An operator must establish ownership of the contact. `detachMauticContact($expectedStateVersion)` leaves the remote contact intact. To allow another creation after reconciliation, call `allowMauticContactCreation($expectedStateVersion)` and then `requestMauticSync()`. The authorization is consumed by a single attempt.

Use `ContactSynchronization::status()` with the database connection and link ID to inspect a tombstone. `retry()` accepts a recoverable intention. `confirmRemoteContact()` and `confirmRemoteAbsence()` require the current state version. Confirming absence requires independent evidence when a proxy or route may have returned the 404.

Synchronization diagnostics expose a stable error code and, when available, HTTP status. Application logs, custom transports and framework-level reporting need their own redaction policy. Avoid logging models, request bodies or authentication responses. A rejected or lost request can still have modified Mautic. Check the remote outcome before authorizing a subsequent write.

`mauticSyncStatus()` returns `?ContactSyncStatus`. The readonly snapshot contains an opaque string `id`, a `ContactSyncState` enum, integer `stateVersion`, `desiredRevision` and `appliedRevision`, nullable string `errorCode`, nullable integer `httpStatus`, nullable `DateTimeImmutable` `retryNotBefore`, and a `DateTimeImmutable` `updatedAt`. Use the state version from a fresh snapshot for a manual change. The revision counters track synchronization intent and progress.

An authentication configuration failure before dispatch can enter `RetryableFailure`. After fixing the configuration, call `ContactSynchronization::retry()` with the database connection and link ID. A local error such as `required_field_missing` requires correcting the model or field map before requesting synchronization again. HTTP 401, 403, 429, 400 or 422 alone cannot establish that a dispatched write had no effect. An indeterminate write requires explicit reconciliation. A rejected operation can report `retry_unavailable`, `state_conflict` or `remote_identity_unconfirmed`; use the stable code instead of parsing the exception message.
