<?php

namespace CostaMateus\Mautic\Facades;

use Illuminate\Support\Facades\Facade;

/**
 * @method static void requireRealAuthorization()
 * @method static \CostaMateus\Mautic\Factories\MauticFactory getFactory()
 * @method static array getConnectionConfig(?string $name = null)
 * @method static \CostaMateus\Mautic\MauticConnection on(string $connection)
 * @method static \CostaMateus\Mautic\Resources\Contacts contacts()
 * @method static \CostaMateus\Mautic\Resources\Emails emails()
 * @method static \CostaMateus\Mautic\Http\PendingRequest http()
 * @method static \CostaMateus\Mautic\Testing\MauticFake fake(array $rules = [])
 * @method static void restore()
 * @method static \CostaMateus\Mautic\Testing\FakeResponse response(string $body = '', int $status = 200, array $headers = [])
 * @method static \CostaMateus\Mautic\Testing\FakeResponse jsonResponse(mixed $body, int $status = 200, array $headers = [])
 * @method static \CostaMateus\Mautic\Testing\FakeResponse fileResponse(string $path, int $status = 200, array $headers = [])
 * @method static \CostaMateus\Mautic\Testing\FakeResponse failedConnection()
 * @method static \CostaMateus\Mautic\Testing\FakeResponse failedTimeout()
 * @method static \CostaMateus\Mautic\Testing\ResponseSequence sequence(array $responses = [])
 * @method static \CostaMateus\Mautic\Testing\RecordedRequest[] recorded(?callable $predicate = null)
 * @method static void assertSent(callable $predicate)
 * @method static void assertNotSent(callable $predicate)
 * @method static void assertSentCount(int $count)
 * @method static void assertNothingSent()
 * @method static void assertSequencesAreEmpty()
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
