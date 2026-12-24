<?php

namespace CostaMateus\Mautic\Contracts;

/**
 * Consume the request body once without rewinding. Stream decoded response bytes
 * directly into the supplied sink, enforcing the response and error limits during
 * transfer. Return only complete responses and preserve status on failures.
 */
interface FileTransferTransportInterface extends BoundedHttpTransportInterface {}
