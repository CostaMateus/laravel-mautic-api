<?php

namespace CostaMateus\Mautic\Observability\Contracts;

use CostaMateus\Mautic\Observability\Data\ConnectionDescriptor;

interface ConnectionCatalogInterface
{
    /** @return list<ConnectionDescriptor> */
    public function connections(): array;
}
