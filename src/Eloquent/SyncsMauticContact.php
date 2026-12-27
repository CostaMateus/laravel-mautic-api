<?php

namespace CostaMateus\Mautic\Eloquent;

use CostaMateus\Mautic\Contracts\SynchronizesMauticContact;
use CostaMateus\Mautic\Exceptions\ContactSyncException;
use Illuminate\Database\Eloquent\Model;

trait SyncsMauticContact
{
    public static function bootSyncsMauticContact(): void
    {
        if (!is_a(static::class, SynchronizesMauticContact::class, true)) {
            return;
        }

        static::saving(static function (#[\SensitiveParameter] Model $model): void {
            if ($model->exists) {
                self::runMauticSyncOperation(static fn () => app(ContactSynchronization::class)->verifyIdentity($model));
            }
        });
        static::created(static fn (#[\SensitiveParameter] Model $model) => self::runMauticSyncOperation(
            static fn () => app(ContactSynchronization::class)->schedule($model, automatic: true),
        ));
        static::updated(static function (#[\SensitiveParameter] Model $model): void {
            $changes = $model->getChanges();
            if (method_exists($model, 'getDeletedAtColumn') && array_key_exists($model->getDeletedAtColumn(), $changes)) {
                return;
            }
            self::runMauticSyncOperation(static function () use ($model): void {
                if ($model->wasChanged(array_values($model->mauticSyncFieldMap()))) {
                    app(ContactSynchronization::class)->schedule($model, automatic: true);
                }
            });
        });
        static::deleted(static fn (#[\SensitiveParameter] Model $model) => self::runMauticSyncOperation(
            static fn () => app(ContactSynchronization::class)->deleted($model),
        ));
        if (method_exists(static::class, 'restored')) {
            static::restored(static fn (#[\SensitiveParameter] Model $model) => self::runMauticSyncOperation(
                static fn () => app(ContactSynchronization::class)->schedule($model, automatic: true),
            ));
        }
    }

    public function mauticSyncRequiredFields(): array { return []; }
    public function shouldDeleteMauticContact(): bool { return false; }

    public function transformMauticSyncField(string $alias, #[\SensitiveParameter] mixed $value): string|int|float|bool|null|FieldValue
    {
        if ($value !== null && !is_scalar($value) && !$value instanceof FieldValue) {
            throw new ContactSyncException('invalid_field_value');
        }
        return $value;
    }

    public function requestMauticSync(): string
    {
        return self::runMauticSyncOperation(fn () => app(ContactSynchronization::class)->schedule($this));
    }

    public function mauticSyncStatus(): ?ContactSyncStatus
    {
        return self::runMauticSyncOperation(fn () => app(ContactSynchronization::class)->modelStatus($this));
    }

    public function linkMauticContact(int $remoteId, ?int $expectedStateVersion = null): void
    {
        self::runMauticSyncOperation(fn () => app(ContactSynchronization::class)->changeModelLink($this, 'link', $expectedStateVersion, $remoteId));
    }

    public function detachMauticContact(int $expectedStateVersion): void
    {
        self::runMauticSyncOperation(fn () => app(ContactSynchronization::class)->changeModelLink($this, 'detach', $expectedStateVersion));
    }

    public function allowMauticContactCreation(int $expectedStateVersion): void
    {
        self::runMauticSyncOperation(fn () => app(ContactSynchronization::class)->changeModelLink($this, 'authorize_creation', $expectedStateVersion));
    }

    private static function runMauticSyncOperation(#[\SensitiveParameter] \Closure $operation): mixed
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
}
