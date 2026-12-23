<?php

namespace CostaMateus\Mautic\Contracts;

use CostaMateus\Mautic\Http\TransportOptions;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

interface HttpTransportInterface
{
    /**
     * Honor the transport options and Guzzle's HTTP error and transfer exception
     * semantics. When httpErrors is false, return the response at any status.
     */
    public function send(#[\SensitiveParameter] RequestInterface $request, TransportOptions $options): ResponseInterface;
}
