<?php

namespace CostaMateus\Mautic\Observability;

use CostaMateus\Mautic\Observability\Contracts\ObservationObserverInterface;
use CostaMateus\Mautic\Observability\Events\{OperationCompleted, TransportAttemptCompleted, AuthenticationCompleted};
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;

final class ObserverDispatcher
{
    private array $services = [];
    private array $active = [];

    public function __construct(private Container $container, private Repository $config)
    {
    }

    /** Register a container service that implements the observation interface. */
    public function register(string $service): void
    {
        $this->services[ $service ] = true;
    }

    /** @internal */
    public function delivering(): bool
    {
        $fiber = \Fiber::getCurrent();
        $key = $fiber === null ? 0 : spl_object_id($fiber);
        return isset($this->active[ $key ]);
    }

    /** @internal */
    public function dispatch(OperationCompleted|TransportAttemptCompleted|AuthenticationCompleted $event): void
    {
        $fiber = \Fiber::getCurrent();
        $key = $fiber === null ? 0 : spl_object_id($fiber);
        if ($this->config->get('mautic.observability.enabled') !== true || isset($this->active[ $key ])) {
            return;
        }

        $this->active[ $key ] = true;
        try {
            foreach (array_keys($this->services) as $service) {
                try {
                    $observer = $this->container->make($service);
                    if ($observer instanceof ObservationObserverInterface) {
                        $observer->observe($event);
                    }
                } catch (\Throwable) {
                    // Never expose raw exceptions or interrupt another consumer.
                }
            }
        } finally {
            unset($this->active[ $key ]);
        }
    }
}
