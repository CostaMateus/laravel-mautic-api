<?php

namespace CostaMateus\Mautic;

use CostaMateus\Mautic\Contracts\HttpTransportInterface;
use CostaMateus\Mautic\Http\Transport\GuzzleTransport;
use Illuminate\Support\ServiceProvider;
use Illuminate\Contracts\Foundation\Application;

class MauticServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap the application services.
     *
     * @return void
     */
    public function boot() : void
    {
        // Publish Configuration File to base Path.
        $this->publishes( [
            __DIR__."/config/mautic.php" => base_path( "config/mautic.php" ),
            __DIR__."/migrations" => $this->app->databasePath()."/migrations",
        ] );
        $migration = '2026_12_24_000000_create_mautic_contact_syncs_table.php';
        $this->publishes([
            __DIR__.'/sync-migrations/'.$migration => $this->app->databasePath().'/migrations/'.$migration,
        ], 'mautic-contact-sync-migrations');
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register() : void
    {
        $this->mergeConfigFrom( __DIR__."/config/mautic.php", "mautic" );
        $this->app->singletonIf(HttpTransportInterface::class, GuzzleTransport::class);
        $this->app->singleton(Observability\ConnectionCatalog::class);
        $this->app->singleton(Observability\ObserverDispatcher::class);
        $this->app->singleton(Observability\ObservationRuntime::class);
        $this->app->alias(Observability\ConnectionCatalog::class, Observability\Contracts\ConnectionCatalogInterface::class);
        $this->registerFactory( $this->app );
        $this->registerManager( $this->app );
        $this->registerRoutes( $this->app );
    }

    /**
     * Get the services provided by the provider.
     *
     * @return array
     */
    public function provides()
    {
        return [
            "mautic",
            "mautic.factory",
            HttpTransportInterface::class,
        ];
    }

    /**
     * Register the factory class.
     *
     * @param Application $app
     *
     * @return void
     */
    protected function registerFactory( Application $app ) : void
    {
        $app->singleton( "mautic.factory", static function ($app)
        {
            return new Factories\MauticFactory($app->make(HttpTransportInterface::class), $app->make(Observability\ObservationRuntime::class));
        } );

        $app->alias( "mautic.factory", "CostaMateus\Mautic\Factories\MauticFactory" );
    }

    /**
     * Register the manager class.
     *
     * @param Application $app
     *
     * @return void
     */
    protected function registerManager( Application $app ) : void
    {
        $app->singleton( "mautic", static function ( $app )
        {
            $config = $app[ "config" ];
            $factory = $app[ "mautic.factory" ];

            return new Mautic( $config, $factory, $app->make(Http\AdvancedHttp::class), $app->make(Observability\ObservationRuntime::class) );
        } );

        $app->alias( "mautic", "CostaMateus\Mautic\Mautic" );
    }

    /**
     * Get the routes services provided by the provider.
     *
     * @param Application $app
     *
     * @return void
     */
    protected function registerRoutes( Application $app ) : void
    {
        if ($app->routesAreCached()) { // @phpstan-ignore method.notFound (The Laravel application provides route caching beyond its container contract.)
            return;
        }

        $app[ "router" ]->group(
            [
                "namespace" => "CostaMateus\Mautic\Http\Controllers",
                "prefix" => "mautic",
            ], function () : void
            {
                require __DIR__."/Http/routes.php";
            }
        );
    }
}
