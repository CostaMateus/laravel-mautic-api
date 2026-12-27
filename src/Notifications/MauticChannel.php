<?php

namespace CostaMateus\Mautic\Notifications;

use CostaMateus\Mautic\Exceptions\ConfigurationException;
use CostaMateus\Mautic\Mautic;
use Illuminate\Notifications\Notification;

final class MauticChannel
{
    public function __construct(private readonly Mautic $mautic) {}

    public function send(#[\SensitiveParameter] object $notifiable, #[\SensitiveParameter] Notification $notification): void
    {
        if (!$notification instanceof MauticNotification) {
            throw new ConfigurationException('Notifications using the Mautic channel must implement MauticNotification.');
        }

        $message = $notification->toMautic($notifiable);
        $this->mautic->on($message->connection)->emails()->sendToContact($message->emailId, $message->contactId, $message->tokens);
    }
}
