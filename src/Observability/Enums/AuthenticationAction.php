<?php

namespace CostaMateus\Mautic\Observability\Enums;

enum AuthenticationAction: string
{
    case AuthorizationInitiated = 'authorization_initiated';
    case TokenExchange = 'token_exchange';
    case TokenAcquired = 'token_acquired';
    case TokenRefreshed = 'token_refreshed';
    case TokenReissued = 'token_reissued';
    case TokenReused = 'token_reused';
    case TokenInvalidated = 'token_invalidated';
}
