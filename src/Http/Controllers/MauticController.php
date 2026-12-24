<?php

namespace CostaMateus\Mautic\Http\Controllers;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Illuminate\Routing\Controller;
use CostaMateus\Mautic\Facades\Mautic;
use CostaMateus\Mautic\Factories\MauticFactory;
use Symfony\Component\HttpFoundation\Response;
use CostaMateus\Mautic\Exceptions\MauticException;
use Symfony\Component\HttpFoundation\RedirectResponse;

class MauticController extends Controller
{
    public function initiateApplication(Request $request): Response
    {
        $query = $request->query();
        $connection = $query[ 'connection' ] ?? null;
        if ($connection !== null && (!is_string($connection) || $connection === '')) {
            return new Response('Invalid Mautic connection.', 400);
        }
        try {
            Mautic::requireRealAuthorization();
            $factory = Mautic::getFactory();
            if (isset($query[ 'state' ]) || isset($query[ 'code' ]) || isset($query[ 'error' ])) {
                $factory->completeAuthorization($query, $connection);

                return new Response('<h1>Mautic App Successfully Registered</h1>');
            }

            $config = Mautic::getConnectionConfig($connection);
            if ($config[ 'version' ] === 'BasicAuth') {
                return new Response('Basic Authentication does not require registration.');
            }
            if ($config[ 'version' ] === 'OAuth2' && MauticFactory::oauthGrant($config) === 'client_credentials') {
                return new Response('Client Credentials does not require registration.');
            }
            $consumer = $factory->latestToken($config);
            if ($consumer && !$factory->checkExpirationTime($consumer->expires)) {
                return new Response('<h1>Mautic App Already Register</h1>');
            }

            return new RedirectResponse($factory->beginAuthorization($config));
        } catch (MauticException|InvalidArgumentException) {
            return new Response('Mautic authorization could not be completed.', 400);
        }
    }
}
