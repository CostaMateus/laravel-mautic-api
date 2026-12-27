<?php

namespace CostaMateus\Mautic\Contracts;

use CostaMateus\Mautic\Eloquent\FieldValue;

interface SynchronizesMauticContact
{
    public function mauticSyncModelType(): string;
    public function mauticSyncConnection(): string;
    public function mauticSyncIncarnation(): string;
    public function mauticSyncFieldMap(): array;
    public function mauticSyncRequiredFields(): array;
    public function transformMauticSyncField(string $alias, #[\SensitiveParameter] mixed $value): string|int|float|bool|null|FieldValue;
    public function shouldDeleteMauticContact(): bool;
}
