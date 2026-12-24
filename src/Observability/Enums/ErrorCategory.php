<?php

namespace CostaMateus\Mautic\Observability\Enums;

enum ErrorCategory: string
{
    case Configuration = 'configuration';
    case Authentication = 'authentication';
    case Authorization = 'authorization';
    case NotFound = 'not_found';
    case RateLimit = 'rate_limit';
    case Validation = 'validation';
    case Timeout = 'timeout';
    case Transport = 'transport';
    case Server = 'server';
    case InvalidResponse = 'invalid_response';
    case ResponseSizeExceeded = 'response_size_exceeded';
    case FileTransfer = 'file_transfer';
    case Unknown = 'unknown';
}
