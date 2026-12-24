<?php

namespace CostaMateus\Mautic\Observability\Contracts;

use CostaMateus\Mautic\Observability\Events\{OperationCompleted, TransportAttemptCompleted, AuthenticationCompleted};

interface ObservationObserverInterface
{
    public function observe(OperationCompleted|TransportAttemptCompleted|AuthenticationCompleted $event): void;
}
