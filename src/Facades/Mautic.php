<?php

namespace CostaMateus\Mautic\Facades;

use Illuminate\Support\Facades\Facade;

/**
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
