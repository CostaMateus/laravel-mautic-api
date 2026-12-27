<?php

namespace CostaMateus\Mautic\Eloquent;

use CostaMateus\Mautic\Contracts\SynchronizesMauticContact;
use CostaMateus\Mautic\Exceptions\ContactSyncException;
use CostaMateus\Mautic\Exceptions\MauticException;
use CostaMateus\Mautic\Mautic;
use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use stdClass;

final class ContactSynchronization
{
    public function __construct(
        private readonly Container $app,
        private readonly Repository $config,
        private readonly DatabaseManager $databases,
        private readonly Mautic $mautic,
    ) {}

    public function status(string $databaseConnection, string $linkId): ?ContactSyncStatus
    {
        return $this->safePersistence(function () use ($databaseConnection, $linkId): ?ContactSyncStatus {
            $row = $this->find($this->database($databaseConnection), $linkId);
            return $row === null ? null : $this->snapshot($row);
        });
    }

    public function retry(string $databaseConnection, string $linkId): void
    {
        $this->safePersistence(fn () => $this->retryLink($databaseConnection, $linkId));
    }

    private function retryLink(string $databaseConnection, string $linkId): void
    {
        $db = $this->database($databaseConnection);
        $row = $this->requireRow($db, $linkId);
        $this->outsideTransaction($db);
        $this->locked($row->scope, function () use ($db, $linkId): void {
            $row = $this->requireRow($db, $linkId);
            $this->assertTarget($row);
            if ($row->attempt !== null || !in_array($row->state, [ 'pending', 'retryable_failure', 'deletion_pending' ], true)
                || ($row->retry_not_before !== null && new DateTimeImmutable($row->retry_not_before) > new DateTimeImmutable())) {
                throw new ContactSyncException('retry_unavailable');
            }
            if ($row->state === 'retryable_failure') {
                $this->change($db, $row, [ 'state' => $row->delete_authorized ? 'deletion_pending' : 'pending' ]);
            }
        });
        $this->dispatch($db, $linkId);
    }

    public function confirmRemoteContact(string $databaseConnection, string $linkId, int $remoteId, int $expectedStateVersion): void
    {
        $this->safePersistence(fn () => $this->resolve($this->database($databaseConnection), $linkId, $expectedStateVersion, $remoteId));
    }

    public function confirmRemoteAbsence(string $databaseConnection, string $linkId, int $expectedStateVersion): void
    {
        $this->safePersistence(fn () => $this->resolve($this->database($databaseConnection), $linkId, $expectedStateVersion, null));
    }

    /** @internal */
    public function modelStatus(#[\SensitiveParameter] Model&SynchronizesMauticContact $model): ?ContactSyncStatus
    {
        [ $db, $identity ] = $this->identity($model);
        $row = $this->modelRow($db, $identity);
        return $row === null ? null : $this->snapshot($row);
    }

    /** @internal */
    public function verifyIdentity(#[\SensitiveParameter] Model&SynchronizesMauticContact $model): void
    {
        if (!$model->isDirty()) {
            return;
        }
        $original = $model->newInstance([], true);
        $original->setRawAttributes($model->getRawOriginal(), true);
        $original->setConnection($model->getConnectionName());
        [ $db, $prior ] = $this->identity($original);
        $row = $this->modelRow($db, $prior);
        if ($row !== null && $prior !== $this->identity($model)[ 1 ]) {
            throw new ContactSyncException('identity_changed');
        }
    }

    /** @internal */
    public function schedule(#[\SensitiveParameter] Model&SynchronizesMauticContact $model, bool $automatic = false): string
    {
        [ $db, $identity ] = $this->identity($model);
        $this->validateQueue();
        $id = $db->transaction(function () use ($db, $identity, $automatic): string {
            $row = $this->modelRow($db, $identity) ?? $this->insert($db, $identity);
            $this->assertTarget($row);
            $this->assertModelTarget($row, $identity);
            if (in_array($row->state, [ 'detached', 'remote_removed', 'deletion_pending', 'indeterminate' ], true)) {
                if ($automatic) {
                    return $row->id;
                }
                throw new ContactSyncException('reconciliation_required');
            }
            if (!$automatic && $row->attempt !== null) {
                throw new ContactSyncException('reconciliation_required');
            }
            if ($row->state === 'retryable_failure' && $row->retry_not_before !== null
                && new DateTimeImmutable($row->retry_not_before) > new DateTimeImmutable()) {
                if ($automatic) {
                    return $row->id;
                }
                throw new ContactSyncException('retry_not_ready');
            }
            $this->change($db, $row, [
                'state' => $automatic && in_array($row->state, [ 'retryable_failure', 'permanent_failure' ], true) ? $row->state : 'pending',
                'desired_revision' => $row->desired_revision + 1, 'paused' => false,
            ]);
            $this->dispatch($db, $row->id);
            return $row->id;
        });
        return $id;
    }

    /** @internal */
    public function deleted(#[\SensitiveParameter] Model&SynchronizesMauticContact $model): void
    {
        [ $db, $identity ] = $this->identity($model);
        $row = $this->modelRow($db, $identity);
        if ($row === null) {
            return;
        }
        $soft = $this->trashed($model) && !(method_exists($model, 'isForceDeleting') && $model->isForceDeleting());
        $sameTarget = $row->mautic_connection === $identity[ 'mautic_connection' ] && $row->instance === $identity[ 'instance' ];
        $delete = !$soft && $sameTarget && $model->shouldDeleteMauticContact();
        $state = $row->state;
        if (!$soft && $row->attempt === null && $state !== 'indeterminate') {
            $state = $delete && $row->remote_id !== null ? 'deletion_pending' : 'detached';
        }
        $this->change($db, $row, [
            'paused' => $soft, 'removed_locally' => !$soft, 'delete_authorized' => $delete,
            'state' => $state, 'desired_revision' => $row->desired_revision + 1,
        ]);
        if ($state === 'deletion_pending') {
            $this->dispatch($db, $row->id);
        }
    }

    /** @internal */
    public function changeModelLink(#[\SensitiveParameter] Model&SynchronizesMauticContact $model,
        string $action, ?int $expectedStateVersion, ?int $remoteId = null): void
    {
        [ $db, $identity ] = $this->identity($model);
        $this->outsideTransaction($db);
        $this->locked($identity[ 'scope' ], function () use ($db, $identity, $action, $expectedStateVersion, $remoteId): void {
            $row = $this->modelRow($db, $identity);
            if ($row === null) {
                if ($action !== 'link' || $expectedStateVersion !== null || $remoteId === null) {
                    throw new ContactSyncException('state_conflict');
                }
                $this->noUnresolvedIncarnation($db, $identity[ 'scope' ]);
                $this->validateRemote($identity, $remoteId);
                $this->persistBinding($db, fn () => $this->insert($db, $identity, [
                    'remote_id' => $remoteId, 'state' => 'synchronized',
                ]));
                return;
            }

            $this->version($row, $expectedStateVersion);
            if ($row->attempt !== null || $row->state === 'indeterminate') {
                throw new ContactSyncException('reconciliation_required');
            }
            if ($action === 'detach') {
                $this->change($db, $row, [ 'state' => 'detached', 'creation_authorized' => false, 'delete_authorized' => false ]);
                return;
            }
            if ($action === 'authorize_creation') {
                if (!in_array($row->state, [ 'detached', 'remote_removed' ], true) || $row->creation_authorized) {
                    throw new ContactSyncException('creation_not_authorizable');
                }
                $this->noUnresolvedIncarnation($db, $identity[ 'scope' ]);
                $db->transaction(function () use ($db, $row, $identity): void {
                    $this->change($db, $row, [
                        'identity' => hash('sha256', 'history:'.$row->id),
                        'creation_authorized' => false,
                    ]);
                    $this->insert($db, $identity, [ 'creation_authorized' => true ]);
                });
                return;
            }
            if ($remoteId === null || ($row->remote_id !== null && (int) $row->remote_id !== $remoteId)) {
                throw new ContactSyncException('remote_identity_conflict');
            }
            $this->assertTarget($row);
            $this->assertModelTarget($row, $identity);
            $this->validateRemote((array) $row, $remoteId);
            $this->persistBinding($db, fn () => $this->change($db, $row, [
                'remote_id' => $remoteId, 'state' => 'pending', 'creation_authorized' => false,
            ]));
        });
    }

    /** @internal */
    public function execute(string $databaseConnection, string $linkId): void
    {
        $db = $this->database($databaseConnection);
        $this->outsideTransaction($db);
        $deadline = hrtime(true) + 60_000_000_000;
        $initial = $this->requireRow($db, $linkId);
        $followUp = false;
        $this->locked($initial->scope, function () use ($db, $linkId, $deadline, &$followUp): void {
            $row = $this->requireRow($db, $linkId);
            if ($row->attempt !== null || $row->paused || !in_array($row->state, [ 'pending', 'deletion_pending' ], true)) {
                return;
            }
            $delete = $row->state === 'deletion_pending';
            $operation = $delete ? 'delete' : ($row->remote_id === null ? 'create' : 'update');
            try {
                $this->assertTarget($row);
                $this->noUnresolvedIncarnation($db, $row->scope, $row->id);
                $class = $this->modelClass($row->model_type);
                $prototype = (new $class())->setConnection($db->getName());
                $key = $row->integer_key ? (int) $row->local_key : $row->local_key;
                $model = $prototype->newQueryWithoutScopes()->useWritePdo()->find($key);
                if ($delete) {
                    if ($model !== null || !$row->delete_authorized || !$prototype->shouldDeleteMauticContact() || $row->remote_id === null) {
                        throw new ContactSyncException('delete_not_authorized');
                    }
                    $payload = [];
                } else {
                    if ($model === null || $this->trashed($model)) {
                        return;
                    }
                    $currentIdentity = $this->identity($model)[ 1 ];
                    if ($currentIdentity[ 'identity' ] !== $row->identity) {
                        throw new ContactSyncException('identity_changed');
                    }
                    $this->assertModelTarget($row, $currentIdentity);
                    if ($operation === 'create' && !$row->creation_authorized
                        && $this->table($db)->where('scope', $row->scope)->where('id', '!=', $row->id)->exists()) {
                        throw new ContactSyncException('creation_not_authorized');
                    }
                    $payload = $this->payload($model, $operation === 'create');
                    if ($payload === []) {
                        $this->change($db, $row, [ 'state' => 'synchronized', 'applied_revision' => $row->desired_revision ]);
                        return;
                    }
                }
            } catch (\Throwable $failure) {
                $this->change($db, $row, [
                    'state' => 'permanent_failure',
                    'error_code' => $this->safeErrorCode($failure, 'local_validation_failed'),
                ]);
                return;
            }

            $attempt = (string) Str::uuid();
            $db->transaction(function () use ($db, $row, $attempt, $operation): void {
                $this->table($db)->where('scope', $row->scope)->orderBy('id')->lockForUpdate()->get([ 'id' ]);
                $this->noUnresolvedIncarnation($db, $row->scope, $row->id);
                $this->change($db, $row, [
                    'attempt' => $attempt, 'attempt_operation' => $operation, 'attempt_revision' => $row->desired_revision,
                    'attempt_version' => $row->state_version + 1, 'attempt_started_at' => $this->now(), 'creation_authorized' => false,
                ]);
            });
            $result = [];
            $dispatched = false;
            try {
                $this->assertTarget($row);
                $contacts = new \CostaMateus\Mautic\Resources\Contacts($this->mautic, $row->mautic_connection,
                    function () use ($db, $row, $attempt, $operation, $deadline, &$dispatched): void {
                        if (hrtime(true) > $deadline - 12_000_000_000) {
                            throw new ContactSyncException('operation_budget_exhausted');
                        }
                        $current = $this->requireRow($db, $row->id);
                        if ($current->attempt !== $attempt || $current->desired_revision !== $row->desired_revision
                            || $current->paused || ($operation !== 'delete' && $current->removed_locally)) {
                            throw new ContactSyncException('intent_changed_before_dispatch');
                        }
                        $this->assertTarget($row);
                        $dispatched = true;
                    });
                if ($delete) {
                    $contacts->delete((int) $row->remote_id);
                    $result = [ 'state' => 'remote_removed', 'delete_authorized' => false ];
                } else {
                    $response = $operation === 'create' ? $contacts->create($payload) : $contacts->update((int) $row->remote_id, $payload);
                    $remoteId = $this->remoteId($response->data('id'));
                    if ($operation === 'update' && $remoteId !== (int) $row->remote_id) {
                        throw new ContactSyncException('remote_identity_conflict');
                    }
                    $result = [ 'state' => 'synchronized', 'remote_id' => $remoteId ];
                }
            } catch (\Throwable $failure) {
                $revised = !$dispatched && $failure instanceof ContactSyncException
                    && $failure->errorCode === 'intent_changed_before_dispatch';
                $result = [
                    'state' => $dispatched ? 'indeterminate' : ($revised ? 'pending' : 'retryable_failure'),
                    'error_code' => $this->safeErrorCode($failure, 'remote_outcome_unknown'),
                    'http_status' => $failure instanceof MauticException ? $failure->getStatusCode() : null,
                ];
            }
            $followUp = $this->finish($db, $row, $attempt, $result);
        }, skipBusy: true);
        if ($followUp) {
            $this->dispatch($db, $linkId);
        }
    }

    private function finish(#[\SensitiveParameter] Connection $db, #[\SensitiveParameter] stdClass $original,
        string $attempt, #[\SensitiveParameter] array $result): bool
    {
        $latest = $this->requireRow($db, $original->id);
        if ($latest->attempt !== $attempt) {
            throw new ContactSyncException('state_conflict');
        }
        if ($result[ 'state' ] === 'pending' && $latest->removed_locally) {
            $result[ 'state' ] = $latest->delete_authorized && $latest->remote_id !== null ? 'deletion_pending' : 'detached';
        }
        if (in_array($result[ 'state' ], [ 'synchronized', 'remote_removed' ], true)) {
            $result += [ 'error_code' => null, 'http_status' => null, 'retry_not_before' => null ];
            $result[ 'applied_revision' ] = $original->desired_revision;
            if ($result[ 'state' ] === 'synchronized' && $latest->desired_revision > $original->desired_revision) {
                $result[ 'state' ] = $latest->removed_locally ? ($latest->delete_authorized ? 'deletion_pending' : 'detached') : 'pending';
            }
        }

        try {
            $this->change($db, $latest, $result + [ 'attempt' => null, 'attempt_started_at' => null ]);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            $this->change($db, $latest, [ 'state' => 'indeterminate', 'error_code' => 'remote_identity_conflict' ]);
            return false;
        }
        return $result[ 'state' ] === 'deletion_pending' || ($result[ 'state' ] === 'pending' && !$latest->paused);
    }

    private function resolve(#[\SensitiveParameter] Connection $db, string $id, int $version, ?int $remoteId): void
    {
        $this->outsideTransaction($db);
        $initial = $this->requireRow($db, $id);
        $this->locked($initial->scope, function () use ($db, $id, $version, $remoteId): void {
            $row = $this->requireRow($db, $id);
            $this->version($row, $version);
            if ($row->attempt !== null && $row->state !== 'indeterminate'
                && new DateTimeImmutable($row->attempt_started_at) > (new DateTimeImmutable())->modify('-'.(int) $this->settings('lock_ttl').' seconds')) {
                throw new ContactSyncException('worker_active');
            }
            if (!in_array($row->state, [ 'indeterminate', 'deletion_pending', 'pending' ], true)) {
                throw new ContactSyncException('reconciliation_unavailable');
            }
            $this->assertTarget($row);
            if ($remoteId !== null) {
                $this->validateRemote((array) $row, $remoteId);
            }
            $this->assertTarget($row);
            $this->persistBinding($db, fn () => $this->change($db, $row, [
                'remote_id' => $remoteId ?? $row->remote_id,
                'state' => $remoteId !== null ? 'pending' : ($row->delete_authorized ? 'remote_removed' : 'detached'),
                'attempt' => null, 'attempt_started_at' => null, 'error_code' => null, 'http_status' => null,
                'creation_authorized' => false,
            ]));
        });
    }

    private function validateRemote(#[\SensitiveParameter] array $identity, int $remoteId): void
    {
        try {
            $result = $this->mautic->on($identity[ 'mautic_connection' ])->contacts()->get($remoteId);
            if ($this->remoteId($result->data('id')) !== $remoteId || $this->instance($identity[ 'mautic_connection' ]) !== $identity[ 'instance' ]) {
                throw new ContactSyncException('remote_identity_conflict');
            }
        } catch (\Throwable) {
            throw new ContactSyncException('remote_identity_unconfirmed');
        }
    }

    private function remoteId(#[\SensitiveParameter] mixed $value): int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = filter_var($value, FILTER_VALIDATE_INT);
        }
        if (!is_int($value) || $value < 1) {
            throw new ContactSyncException('invalid_remote_id');
        }
        return $value;
    }

    private function payload(#[\SensitiveParameter] Model&SynchronizesMauticContact $model, bool $create): array
    {
        $fields = [];
        $clear = false;
        foreach ($model->mauticSyncFieldMap() as $alias => $attribute) {
            if (!is_string($alias) || !preg_match('/^[a-z][a-z0-9_]*$/D', $alias)
                || in_array($alias, [ 'id', 'owner', 'tags', 'companies', 'stage', 'overwritewithblank', 'createdby', 'modifiedby', 'dateidentified', 'lastactive', 'ipaddress', 'donotcontact', 'frequencyrules', 'company', 'points' ], true)
                || !is_string($attribute) || $attribute === '') {
                throw new ContactSyncException('invalid_field_map');
            }
            if (!array_key_exists($attribute, $model->getAttributes())) {
                continue;
            }
            $value = $model->transformMauticSyncField($alias, $model->getAttributeValue($attribute));
            if ($value === null || $value === '') {
                continue;
            }
            if ($value === FieldValue::Clear) {
                $fields[ $alias ] = '';
                $clear = true;
            } elseif (is_float($value) && !is_finite($value)) {
                throw new ContactSyncException('invalid_field_value');
            } else {
                $fields[ $alias ] = is_bool($value) ? (int) $value : $value;
            }
        }
        if ($create) {
            foreach ($model->mauticSyncRequiredFields() as $required) {
                if (!is_string($required) || !isset($fields[ $required ]) || $fields[ $required ] === '') {
                    throw new ContactSyncException('required_field_missing');
                }
            }
            if ($fields === []) {
                throw new ContactSyncException('empty_creation');
            }
        }
        if ($clear) {
            $fields[ 'overwriteWithBlank' ] = 1;
        }
        return $fields;
    }

    private function identity(#[\SensitiveParameter] Model&SynchronizesMauticContact $model): array
    {
        $db = $model->getConnection();
        $alias = $model->mauticSyncModelType();
        $connection = $model->mauticSyncConnection();
        $key = $model->getKey();
        $incarnation = $model->mauticSyncIncarnation();
        if ($this->modelClass($alias) !== $model::class || !(is_int($key) || is_string($key))
            || (string) $key === '' || strlen((string) $key) > 255 || $incarnation === '' || strlen($incarnation) > 255
            || strlen($alias) > 100 || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $connection)
            || $this->database($db->getName()) !== $db) {
            throw new ContactSyncException('invalid_model_identity');
        }
        $databaseIdentity = $this->databaseIdentity($db);
        $scope = hash('sha256', serialize([ $databaseIdentity, $alias, $key ]));
        return [ $db, [
            'scope' => $scope, 'identity' => hash('sha256', serialize([ $scope, $incarnation ])),
            'database_identity' => $databaseIdentity, 'model_type' => $alias, 'local_key' => (string) $key,
            'integer_key' => is_int($key), 'incarnation' => $incarnation,
            'mautic_connection' => $connection, 'instance' => $this->instance($connection),
        ] ];
    }

    private function databaseIdentity(#[\SensitiveParameter] Connection $db): string
    {
        return hash('sha256', serialize([
            $db->getName(), $db->getDriverName(), $db->getDatabaseName(), $db->getTablePrefix(),
            $db->getConfig('host'), $db->getConfig('port'), $db->getConfig('unix_socket'),
        ]));
    }

    private function modelClass(string $alias): string
    {
        $models = $this->settings('models', []);
        $class = is_array($models) ? ($models[ $alias ] ?? null) : null;
        if (!is_string($class) || !is_subclass_of($class, Model::class)
            || !is_subclass_of($class, SynchronizesMauticContact::class)
            || !in_array(SyncsMauticContact::class, class_uses_recursive($class), true)) {
            throw new ContactSyncException('unauthorized_model');
        }
        return $class;
    }

    private function database(string $name): Connection
    {
        if ($name === '' || !array_key_exists($name, $this->config->get('database.connections', []))) {
            throw new ContactSyncException('unauthorized_database');
        }
        return $this->databases->connection($name);
    }

    private function instance(string $name): string
    {
        try {
            $config = $this->mautic->getConnectionConfig($name);
            $id = $config[ 'sync_instance_id' ] ?? null;
            $url = $config[ 'baseUrl' ] ?? null;
            $parts = is_string($url) ? parse_url($url) : false;
            if (!is_string($id) || !preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id)
                || !$parts || !in_array(strtolower($parts[ 'scheme' ] ?? ''), [ 'http', 'https' ], true)
                || empty($parts[ 'host' ]) || array_intersect(array_keys($parts), [ 'user', 'pass', 'query', 'fragment' ])
                || ($config[ 'allow_redirects' ] ?? false)) {
                throw new ContactSyncException('invalid_remote_destination');
            }
            $scheme = strtolower($parts[ 'scheme' ]);
            $port = $parts[ 'port' ] ?? ($scheme === 'https' ? 443 : 80);
            return hash('sha256', serialize([ $id, $scheme, strtolower($parts[ 'host' ]), $port, rtrim($parts[ 'path' ] ?? '', '/') ]));
        } catch (\InvalidArgumentException) {
            throw new ContactSyncException('invalid_remote_destination');
        }
    }

    private function assertTarget(#[\SensitiveParameter] stdClass $row): void
    {
        if ($row->instance !== $this->instance($row->mautic_connection)) {
            throw new ContactSyncException('remote_destination_changed');
        }
    }

    private function assertModelTarget(#[\SensitiveParameter] stdClass $row, #[\SensitiveParameter] array $identity): void
    {
        if ($row->mautic_connection !== $identity[ 'mautic_connection' ] || $row->instance !== $identity[ 'instance' ]) {
            throw new ContactSyncException('remote_destination_changed');
        }
    }

    private function modelRow(#[\SensitiveParameter] Connection $db, #[\SensitiveParameter] array $identity): ?stdClass
    {
        $row = $this->table($db)->where('identity', $identity[ 'identity' ])->first();
        if ($row !== null && ($row->scope !== $identity[ 'scope' ] || $row->incarnation !== $identity[ 'incarnation' ]
            || $row->database_identity !== $identity[ 'database_identity' ] || $row->local_key !== $identity[ 'local_key' ]
            || (bool) $row->integer_key !== $identity[ 'integer_key' ] || $row->model_type !== $identity[ 'model_type' ])) {
            throw new ContactSyncException('local_identity_conflict');
        }
        return $row;
    }

    private function insert(#[\SensitiveParameter] Connection $db, #[\SensitiveParameter] array $identity,
        #[\SensitiveParameter] array $extra = []): stdClass
    {
        $row = $identity + $extra + [
            'id' => (string) Str::uuid(), 'state' => 'pending', 'created_at' => $this->now(), 'updated_at' => $this->now(),
        ];
        $this->table($db)->insert($row);
        return $this->requireRow($db, $row[ 'id' ]);
    }

    private function noUnresolvedIncarnation(#[\SensitiveParameter] Connection $db, string $scope, ?string $except = null): void
    {
        $query = $this->table($db)->where('scope', $scope);
        if ($except !== null) {
            $query->where('id', '!=', $except);
        }
        if ($query->where(fn (Builder $query) => $query->whereNotNull('attempt')
            ->orWhereIn('state', [ 'indeterminate', 'deletion_pending' ]))->exists()) {
            throw new ContactSyncException('unresolved_incarnation');
        }
    }

    private function table(#[\SensitiveParameter] Connection $db): Builder
    {
        return $db->table('mautic_contact_syncs')->useWritePdo();
    }

    private function find(#[\SensitiveParameter] Connection $db, string $id): ?stdClass
    {
        if (!Str::isUuid($id)) {
            throw new ContactSyncException('invalid_link_id');
        }
        $row = $this->table($db)->where('id', $id)->first();
        if ($row !== null && $row->database_identity !== $this->databaseIdentity($db)) {
            throw new ContactSyncException('database_identity_changed');
        }
        return $row;
    }

    private function requireRow(#[\SensitiveParameter] Connection $db, string $id): stdClass
    {
        return $this->find($db, $id) ?? throw new ContactSyncException('link_not_found');
    }

    private function change(#[\SensitiveParameter] Connection $db, #[\SensitiveParameter] stdClass $row,
        #[\SensitiveParameter] array $values): void
    {
        $count = $this->table($db)->where('id', $row->id)->where('state_version', $row->state_version)
            ->update($values + [ 'state_version' => $row->state_version + 1, 'updated_at' => $this->now() ]);
        if ($count !== 1) {
            throw new ContactSyncException('state_conflict');
        }
    }

    private function persistBinding(#[\SensitiveParameter] Connection $db, #[\SensitiveParameter] callable $operation): void
    {
        try {
            $db->transaction($operation);
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            throw new ContactSyncException('remote_identity_conflict');
        } catch (\Illuminate\Database\QueryException) {
            throw new ContactSyncException('persistence_failure');
        }
    }

    private function version(#[\SensitiveParameter] stdClass $row, ?int $version): void
    {
        if ($version !== (int) $row->state_version) {
            throw new ContactSyncException('state_conflict');
        }
    }

    private function snapshot(#[\SensitiveParameter] stdClass $row): ContactSyncStatus
    {
        $state = $row->state;
        if ($row->attempt !== null && new DateTimeImmutable($row->attempt_started_at)
            <= (new DateTimeImmutable())->modify('-'.(int) $this->settings('lock_ttl').' seconds')) {
            $state = 'indeterminate';
        }
        return new ContactSyncStatus($row->id, ContactSyncState::from($state),
            (int) $row->state_version, (int) $row->desired_revision, (int) $row->applied_revision,
            $row->error_code, $row->http_status === null ? null : (int) $row->http_status,
            $row->retry_not_before === null ? null : new DateTimeImmutable($row->retry_not_before), new DateTimeImmutable($row->updated_at));
    }

    private function trashed(#[\SensitiveParameter] Model $model): bool
    {
        return method_exists($model, 'trashed') && $model->trashed();
    }

    private function outsideTransaction(#[\SensitiveParameter] Connection $db): void
    {
        if ($db->transactionLevel() > 0) {
            throw new ContactSyncException('open_transaction');
        }
    }

    private function dispatch(#[\SensitiveParameter] Connection $db, string $id): void
    {
        $submit = function () use ($db, $id): void {
            try {
                $job = (new ContactSyncJob($db->getName(), $id))->beforeCommit()->onConnection($this->settings('queue_connection'))
                    ->onQueue($this->settings('queue'));
                $this->app->make(Dispatcher::class)->dispatch($job);
            } catch (\Throwable) {
                // The committed intention remains available for explicit recovery.
            }
        };
        if ($db->transactionLevel() === 0) {
            $submit();
            return;
        }

        // Laravel's generic callback API targets the last transaction across connections.
        $transaction = $this->app->make('db.transactions')->getPendingTransactions()->last(
            static fn ($record): bool => $record->connection === $db->getName() && $record->level === $db->transactionLevel(),
        );
        if ($transaction === null) {
            throw new ContactSyncException('transaction_callback_unavailable');
        }
        $transaction->addCallback($submit);
    }

    private function validateQueue(): void
    {
        $queue = $this->settings('queue_connection') ?? $this->config->get('queue.default', 'sync');
        $driver = $this->config->get('queue.connections.'.$queue.'.driver', $queue === 'sync' ? 'sync' : null);
        if ($this->settings('job_timeout', 60) !== 60 || $this->settings('lock_ttl', 180) !== 180
            || ($driver !== 'sync' && (!in_array($driver, [ 'database', 'redis', 'beanstalkd' ], true)
                || (int) $this->config->get('queue.connections.'.$queue.'.retry_after') < 90))) {
            throw new ContactSyncException('invalid_queue_budget');
        }
    }

    private function locked(string $scope, #[\SensitiveParameter] callable $operation, bool $skipBusy = false): void
    {
        $this->validateQueue();
        $store = $this->app->make('cache')->store($this->settings('lock_store'))->getStore();
        if (!$store instanceof LockProvider) {
            throw new ContactSyncException('invalid_lock_store');
        }
        $lock = $store->lock('mautic-contact-sync:'.$scope, 180);
        if (!$lock->get()) {
            if ($skipBusy) {
                return;
            }
            throw new ContactSyncException('link_busy');
        }
        try {
            $operation();
        } finally {
            $lock->release();
        }
    }

    private function settings(string $key, mixed $default = null): mixed
    {
        return $this->config->get('mautic.sync.'.$key, $default);
    }

    private function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    private function safePersistence(#[\SensitiveParameter] \Closure $operation): mixed
    {
        try {
            return $operation();
        } catch (\Illuminate\Database\QueryException) {
            throw new ContactSyncException('persistence_failure');
        } catch (ContactSyncException $failure) {
            throw new ContactSyncException($failure->errorCode);
        } catch (\Throwable) {
            throw new ContactSyncException('local_sync_failure');
        }
    }

    private function safeErrorCode(#[\SensitiveParameter] \Throwable $failure, string $fallback): string
    {
        if ($failure instanceof ContactSyncException && in_array($failure->errorCode, [
            'creation_not_authorized', 'delete_not_authorized', 'empty_creation', 'identity_changed',
            'intent_changed_before_dispatch', 'invalid_field_map', 'invalid_field_value', 'invalid_model_identity',
            'invalid_remote_destination', 'invalid_remote_id', 'operation_budget_exhausted',
            'remote_destination_changed', 'remote_identity_conflict', 'required_field_missing',
            'unauthorized_model', 'unresolved_incarnation',
        ], true)) {
            return $failure->errorCode;
        }
        return $fallback;
    }
}
