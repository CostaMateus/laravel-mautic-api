<?php

namespace CostaMateus\Mautic\Observability\Enums;

enum OperationType: string
{
    case Legacy = 'legacy';
    case TypedResource = 'typed_resource';
    case AdvancedHttp = 'advanced_http';
    case Upload = 'upload';
    case Download = 'download';
}
