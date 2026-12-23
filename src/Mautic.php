<?php

namespace CostaMateus\Mautic;

use InvalidArgumentException;
use GrahamCampbell\Manager\AbstractManager;
use Illuminate\Contracts\Config\Repository;
use CostaMateus\Mautic\Models\MauticConsumer;
use CostaMateus\Mautic\Factories\MauticFactory;
use CostaMateus\Mautic\Exceptions\MauticException;

class Mautic extends AbstractManager
{
    /**
     * The factory instance.
     *
     * @var MauticFactory
     */
    protected $factory;

    /**
     * Create a new Mautic manager instance.
     *
     * @param Repository    $config
     * @param MauticFactory $factory
     *
     * @return void
     */
    public function __construct( Repository $config, MauticFactory $factory )
    {
        parent::__construct( $config );

        $this->factory = $factory;
    }

    /**
     * Get the factory instance.
     *
     * @return MauticFactory
     */
    public function getFactory()
    {
        return $this->factory;
    }

    /**
     * Makes a request to Mautic.
     *
     * @param null|string $method
     * @param null|string $endpoints
     * @param null|array  $body
     *
     * @return mixed
     */
    public function request( ?string $method = null, ?string $endpoints = null, ?array $body = null )
    {
        return $this->requestOn($this->getDefaultConnection(), $method, $endpoints, $body);
    }

    public function requestOn(string $connection, ?string $method = null, ?string $endpoints = null, ?array $body = null)
    {
        $config = $this->getConnectionConfig($connection);
        if ($config[ 'version' ] === 'OAuth2' && MauticFactory::oauthGrant($config) === 'client_credentials') {
            return $this->factory->requestWithClientCredentials($config, $method, $endpoints, $body);
        }
        $this->factory->forgetClientCredentials($connection);
        if ($config[ 'version' ] === 'BasicAuth') {
            return $this->factory->callConnection($config, $method, $endpoints, $body, null);
        }

        $consumer = $this->factory->latestToken($config);
        if ($consumer && $this->factory->checkExpirationTime($consumer->expires)) {
            $consumer = $this->factory->renew($config);
        }
        if (!$consumer instanceof MauticConsumer) {
            $consumer = $this->factory->make($config);
        }

        if ( ! $consumer instanceof MauticConsumer ) {
            throw new MauticException( "Mautic OAuth authorization did not return an access token." );
        }

        return $this->factory->callConnection($config, $method, $endpoints, $body, $consumer->access_token);
    }

    public function getConnectionConfig(?string $name = null): array
    {
        $name ??= $this->getDefaultConnection();
        $config = $this->config->get('mautic.connections', [])[ $name ] ?? null;
        if ($name === '' || !is_array($config)) {
            throw new InvalidArgumentException('The named Mautic connection is not configured.');
        }

        return [ 'name' => $name ] + $config;
    }

    /**
     * Create the connection instance.
     *
     * @param array $config
     *
     * @return object
     */
    protected function createConnection( array $config ) : object
    {
        return $this->factory->make( $config );
    }

    /**
     * Get the configuration name.
     *
     * @return string
     */
    protected function getConfigName() : string
    {
        return "mautic";
    }
}
