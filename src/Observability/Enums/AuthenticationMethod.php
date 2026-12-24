<?php

namespace CostaMateus\Mautic\Observability\Enums;

enum AuthenticationMethod: string
{
    case Basic = 'basic';
    case AuthorizationCode = 'authorization_code';
    case ClientCredentials = 'client_credentials';
    case Unknown = 'unknown';
}
