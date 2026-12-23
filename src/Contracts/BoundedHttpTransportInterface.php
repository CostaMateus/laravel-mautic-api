<?php

namespace CostaMateus\Mautic\Contracts;

/** Implementations must enforce maxResponseBytes during transfer, on decoded bytes. */
interface BoundedHttpTransportInterface extends HttpTransportInterface {}
