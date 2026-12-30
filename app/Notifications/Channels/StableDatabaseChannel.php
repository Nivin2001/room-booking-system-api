<?php

namespace App\Notifications\Channels;

use Illuminate\Notifications\Channels\DatabaseChannel;
use Illuminate\Notifications\Notification;
use Ramsey\Uuid\Uuid;

class StableDatabaseChannel extends DatabaseChannel
{
    public function send($notifiable, Notification $notification)
    {
        $key = method_exists($notification, 'databaseNotificationKey')
            ? $notification->databaseNotificationKey() : null;

        if ($key === null) {
            return parent::send($notifiable, $notification);
        }

        $id = (string) Uuid::uuid5(Uuid::NAMESPACE_URL, implode('|', [
            'room-booking:database-notification', get_class($notification),
            $notifiable->getMorphClass(), $notifiable->getKey(), $key,
        ]));
        $notification->id = $id;
        $payload = $this->buildPayload($notifiable, $notification);
        unset($payload['id']);

        // The notification primary key arbitrates concurrent retries. Preserve read_at.
        return $notifiable->routeNotificationFor('database', $notification)
            ->firstOrCreate(['id' => $id], $payload);
    }
}
