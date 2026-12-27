<?php

namespace CostaMateus\Mautic\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $access_token
 * @property string|null $refresh_token
 * @property int $expires
 * @method static \Illuminate\Database\Eloquent\Builder<static> where(array|string $column, mixed $operator = null, mixed $value = null, string $boolean = 'and')
 * @method static \Illuminate\Database\Eloquent\Builder<static> whereKey(mixed $id)
 * @method static static create(array<string, mixed> $attributes)
 */
class MauticConsumer extends Model
{
    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = "mautic_consumer";

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        "access_token",
        "expires",
        "token_type",
        "refresh_token",
        "connection",
        "connection_identity",
    ];
}
