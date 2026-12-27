<?php

namespace CostaMateus\Mautic\Notifications;

interface MauticNotification
{
    public function toMautic(object $notifiable): MauticMessage;
}
