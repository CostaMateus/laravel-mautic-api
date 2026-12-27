<?php

use CostaMateus\Mautic\Exceptions\ConfigurationException;
use CostaMateus\Mautic\Exceptions\EmailSendException;
use CostaMateus\Mautic\Exceptions\InvalidResponseException;
use CostaMateus\Mautic\Exceptions\ResourceNotFoundException;
use CostaMateus\Mautic\Exceptions\TimeoutException;
use CostaMateus\Mautic\Notifications\MauticChannel;
use CostaMateus\Mautic\Notifications\MauticMessage;
use CostaMateus\Mautic\Notifications\MauticNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Notifications\Notifiable;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as Notifications;

class MauticTestRecipient
{
    use Notifiable;
    public function __construct(public string $connection = 'notification-a') {}
}

class MauticTestNotification extends Notification implements MauticNotification
{
    public function via(object $notifiable): array { return [ MauticChannel::class ]; }

    public function toMautic(object $notifiable): MauticMessage
    {
        return new MauticMessage(
            $notifiable instanceof MauticTestRecipient ? $notifiable->connection : $notifiable->routeNotificationFor('mautic'),
            7, 11, [ '{name}' => 'Synthetic & +', '{empty}' => '' ],
        );
    }
}

final class MauticTestQueuedNotification extends MauticTestNotification implements ShouldQueue
{
    use Queueable;

    public function __construct(private bool $allowed = true) {}
    public function shouldSend(object $notifiable, string $channel): bool { return $this->allowed; }
}

$tests[ 'Laravel notifications route, validate and report typed failures' ] = static function () use ($app): void {
    (new \Illuminate\Notifications\NotificationServiceProvider($app))->register();
    $config = $app[ 'config' ];
    $original = $config->get('mautic.connections');
    foreach ([ 'notification-a', 'notification-b' ] as $name) {
        $config->set('mautic.connections.'.$name, [ 'version' => 'BasicAuth', 'baseUrl' => 'https://synthetic.invalid' ]);
    }

    $manager = $app->make('mautic');
    $endpoint = 'emails/7/contact/11/send';
    $recipient = new MauticTestRecipient();
    try {
        $success = $manager->jsonResponse([ 'success' => true ]);
        $fake = $manager->fake([ 'POST '.$endpoint => $success ]);
        $sent = [];
        $app[ 'events' ]->listen(NotificationSent::class, static function (NotificationSent $event) use (&$sent): void {
            $sent[] = [ $event->channel, $event->response ];
        });
        $recipient->notify(new MauticTestNotification());
        Notifications::send(new MauticTestRecipient('notification-b'), new MauticTestNotification());
        Notifications::route('mautic', 'notification-b')->notify(new MauticTestNotification());
        $fake->assertSentCount(3);
        check(count($sent) === 3 && $sent[ 0 ] === [ MauticChannel::class, null ], 'Native sent event exposed response data');
        foreach ($fake->recorded() as $index => $request) {
            check($request->connection() === ($index === 0 ? 'notification-a' : 'notification-b')
                && $request->method() === 'POST' && $request->endpoint() === $endpoint
                && $request->data() === [],
                'Notification changed the explicit destination or exposed tokens in the fake record');
        }

        $fake = $manager->fake();
        foreach ([
            fn () => (new MauticTestRecipient('missing'))->notify(new MauticTestNotification()),
            fn () => $app->make(MauticChannel::class)->send($recipient, new Notification()),
            fn () => new MauticMessage('', 7, 11),
            fn () => new MauticMessage('notification-a', 0, 11),
            fn () => new MauticMessage('notification-a', 7, -1),
            fn () => new MauticMessage('notification-a', 7, 11, [ '{nested{key}}' => 'secret' ]),
            fn () => new MauticMessage('notification-a', 7, 11, [ "{line\n}" => 'secret' ]),
            fn () => new MauticMessage('notification-a', 7, 11, [ '{key}' => 123 ]),
        ] as $invalid) {
            try {
                $invalid();
                throw new RuntimeException('Invalid notification was accepted');
            } catch (ConfigurationException) {}
        }
        $fake->assertNothingSent();

        foreach ([
            [ $manager->jsonResponse([ 'success' => false, 'failed' => [ 'synthetic-private-label' ] ]), EmailSendException::class ],
            [ $manager->response('synthetic-private-label', 404), ResourceNotFoundException::class ],
            [ $manager->failedTimeout(), TimeoutException::class ],
            [ $manager->response('synthetic-private-label', 200), InvalidResponseException::class ],
        ] as [ $response, $expected ]) {
            $fake = $manager->fake([ 'POST '.$endpoint => $response ]);
            try {
                $recipient->notify(new MauticTestNotification());
                throw new RuntimeException('Notification swallowed a delivery error');
            } catch (\CostaMateus\Mautic\Exceptions\MauticException $failure) {
                check($failure instanceof $expected && !str_contains($failure->getMessage(), 'synthetic-private-label')
                    && $failure->getPrevious() === null, 'Notification replaced a typed error or leaked response content');
            }
            $fake->assertSentCount(1);
        }

        $db = $app[ 'db' ]->connection();
        $schema = $db->getSchemaBuilder();
        $schema->create('notification_jobs', static function ($table): void {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $config->set('queue.connections.notification-test', [
            'driver' => 'database', 'connection' => 'sqlite', 'table' => 'notification_jobs', 'queue' => 'default', 'retry_after' => 90,
        ]);
        try {
            $queue = $app[ 'queue' ]->connection('notification-test');
            $fake = $manager->fake([ 'POST '.$endpoint => $success ]);
            $db->beginTransaction();
            $recipient->notify((new MauticTestQueuedNotification())->onConnection('notification-test')->afterCommit());
            check($queue->size() === 0, 'Notification was enqueued before commit');
            $db->rollBack();
            check($queue->size() === 0, 'Rolled back notification was enqueued');
            $db->beginTransaction();
            $recipient->notify((new MauticTestQueuedNotification())->onConnection('notification-test')->afterCommit());
            $db->commit();
            $fake->assertNothingSent();
            $job = $queue->pop();
            check($job !== null, 'Committed notification was not enqueued');
            $job->fire();
            $fake->assertSentCount(1);
            $recipient->notify((new MauticTestQueuedNotification(false))->onConnection('notification-test'));
            $job = $queue->pop();
            check($job !== null, 'Veto fixture was not enqueued');
            $job->fire();
            $fake->assertSentCount(1);
        } finally {
            if ($db->transactionLevel() > 0) {
                $db->rollBack(0);
            }
            $schema->drop('notification_jobs');
        }
    } finally {
        $manager->restore();
        $config->set('mautic.connections', $original);
    }
};
