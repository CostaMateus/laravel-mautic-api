# Laravel Notifications

Use the Mautic channel to send an existing Mautic email to an existing contact through Laravel Notifications. The channel is opt-in and resolves through Laravel's container.

```php
use CostaMateus\Mautic\Notifications\MauticChannel;
use CostaMateus\Mautic\Notifications\MauticMessage;
use CostaMateus\Mautic\Notifications\MauticNotification;
use Illuminate\Notifications\Notification;

final class OrderReady extends Notification implements MauticNotification
{
    public function via(object $notifiable): array
    {
        return [MauticChannel::class];
    }

    public function toMautic(object $notifiable): MauticMessage
    {
        return new MauticMessage(
            connection: 'marketing',
            emailId: 7,
            contactId: $notifiable->mautic_contact_id,
            tokens: ['{order_status}' => 'Ready'],
        );
    }
}

$customer->notify(new OrderReady());
```

Configure the named connection with permission to send the email through the Mautic API. The application must authorize the recipient and supply positive Mautic IDs from that connection. Token keys use braces and values are strings. Empty values are allowed.

For on-demand notifications, call `Notification::route('mautic', $contactId)->notify($notification)` via the Laravel facade and have that notification's `toMautic()` read `$notifiable->routeNotificationFor('mautic')`. The route key is an application convention. The message still supplies the connection and email ID explicitly.

## Queued notifications

Use Laravel's `ShouldQueue` contract and `Queueable` trait to enqueue the notification. Set `afterCommit()` when message resolution depends on committed data. Use `shouldSend()` to recheck recipient eligibility in the worker. Keep credentials and sensitive payloads out of serialized notification properties and application logs.

The channel attempts one send per execution. If duplicates are unacceptable, configure the queued notification with `public $tries = 1;` and verify the outcome before retrying manually. Queue redelivery and a lost response can still lead to duplicates. The channel does not track delivery or deduplicate sends.

## Results and testing

Invalid messages or connections raise `ConfigurationException`. Authentication, API, transport and response errors propagate from the typed email resource. A successful channel execution signals acceptance under that resource's contract. Mailbox delivery and Do Not Contact behavior remain governed by Mautic and its mail configuration. Laravel's sent event receives no raw API response.

Use Laravel's notification fake to check whether a notification is dispatched. Use `Mautic::fake()` with the real channel to check the connection, endpoint and number of sends. Fake records redact the `tokens` field. Use a controlled transport or local mail capture to assert actual personalization.
