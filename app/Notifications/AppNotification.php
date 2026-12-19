<?php

namespace App\Notifications;

use App\Notifications\Channels\ExpoPushChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class AppNotification extends Notification
{
    use Queueable;

    protected $data;

    public function __construct(array $data)
    {
        // Structure standard pour TOUTES les notifications
        $this->data = array_merge([
            'type' => 'info',
            'actor_id' => null,
            'actor_name' => 'Utilisateur',
            'actor_avatar' => null,
            'message' => '',
            'experience_id' => null,
            'comment_id' => null,
            'profile_id' => null,
            'post_title' => null,
        ], $data);
    }

    public function via($notifiable)
    {
        return ['database', 'broadcast', ExpoPushChannel::class];
    }

    public function toArray($notifiable)
    {
        return $this->data;
    }

    public function toBroadcast($notifiable)
    {
        return new BroadcastMessage([
            'id' => $this->id,
            'data' => $this->data,
            'created_at' => now()->toIso8601String(),
            'read_at' => null,
        ]);
    }

    public function broadcastType()
    {
        return 'notification.new';
    }

    /**
     * Push mobile (like, commentaire, abonné). Retourne null = pas de push.
     */
    public function toExpoPush($notifiable): ?array
    {
        $type = $this->data['type'] ?? null;
        $actor = $this->data['actor_name'] ?: 'Quelqu\'un';

        $emojis = [
            'like' => '👍', 'love' => '❤️', 'haha' => '😂',
            'wow' => '😮', 'sad' => '😢', 'angry' => '😡',
        ];

        switch ($type) {
            case 'like':
                // Anti-spam : 1 push max / 10 min pour le même acteur et le même post
                $key = "push:like:{$this->data['actor_id']}:{$this->data['experience_id']}:{$notifiable->id}";
                if (!Cache::add($key, 1, now()->addMinutes(10))) {
                    return null;
                }
                $emoji = $emojis[$this->data['reaction_type'] ?? 'like'] ?? '👍';
                $body = "{$emoji} a réagi à votre publication";
                break;

            case 'comment':
                $preview = Str::limit($this->data['comment_preview'] ?? '', 80);
                $body = $preview !== ''
                    ? "💬 a commenté : {$preview}"
                    : '💬 a commenté votre publication';
                break;

                        case 'follow':
                $body = '👤 a commencé à vous suivre';
                break;

            case 'comment_reply':
                $preview = Str::limit($this->data['comment_preview'] ?? '', 80);
                $body = $preview !== ''
                    ? "↩️ a répondu : {$preview}"
                    : '↩️ a répondu à votre commentaire';
                break;

            case 'comment_like':
                // Anti-spam : 1 push max / 10 min par acteur et commentaire
                $key = "push:clike:{$this->data['actor_id']}:{$this->data['comment_id']}:{$notifiable->id}";
                if (!Cache::add($key, 1, now()->addMinutes(10))) {
                    return null;
                }
                $emoji = $emojis[$this->data['reaction_type'] ?? 'like'] ?? '👍';
                $body = "{$emoji} a réagi à votre commentaire";
                break;

            default:
                return null;
        }

        return [
            'title' => $actor,
            'body' => $body,
            'data' => [
                'type' => $type,
                'experience_id' => $this->data['experience_id'] ?? null,
                'comment_id' => $this->data['comment_id'] ?? null,
                'profile_id' => $this->data['profile_id'] ?? null,
                'actor_id' => $this->data['actor_id'] ?? null,
            ],
        ];
    }
}