<?php

namespace CostaMateus\Mautic\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static \CostaMateus\Mautic\MauticConnection on(string $connection)
 * @method static \CostaMateus\Mautic\Resources\Contacts contacts()
 * @method static \CostaMateus\Mautic\Resources\Emails emails()
 * @method static \CostaMateus\Mautic\Http\PendingRequest http()
 * @method static mixed requestOn(string $connection, ?string $method = null, ?string $endpoints = null, ?array $body = null)
 */
class Mautic extends Facade
{
    /**
     * Get Facade Accessor.
     *
     * @return string
     */
    protected static function getFacadeAccessor()
    {
        return "mautic";
    }
}
