<?php

namespace CostaMateus\Mautic\Observability\Enums;

enum Resource: string
{
    case Contacts = 'contacts';
    case Emails = 'emails';
    case Generic = 'generic';
}
