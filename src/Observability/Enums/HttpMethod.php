<?php

namespace CostaMateus\Mautic\Observability\Enums;

enum HttpMethod: string
{
    case Get = 'GET';
    case Post = 'POST';
    case Put = 'PUT';
    case Patch = 'PATCH';
    case Delete = 'DELETE';
    case Head = 'HEAD';
    case Options = 'OPTIONS';
    case Connect = 'CONNECT';
    case Trace = 'TRACE';
    case Unknown = 'unknown';
}
