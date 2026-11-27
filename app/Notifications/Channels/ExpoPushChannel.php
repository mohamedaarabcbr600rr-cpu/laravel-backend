<?php

namespace App\Notifications\Channels;

use App\Services\ExpoPushService;
use Illuminate\Notifications\Notification;

class ExpoPushChannel
{
    public function send($notifiable, Notification $notification): void
    {
        if (!method_exists($notification, 'toExpoPush')) {
            return;
        }

        $payload = $notification->toExpoPush($notifiable);
        if (!$payload) {
            return;
        }

        ExpoPushService::sendToUser(
            $notifiable,
            $payload['title'],
            $payload['body'],
            $payload['data'] ?? []
        );
    }
}