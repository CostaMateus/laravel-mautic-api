<?php

namespace CostaMateus\Mautic\Observability\Enums;

enum Outcome: string
{
    case Success = 'success';
    case Failure = 'failure';
    case Unknown = 'unknown';
}
