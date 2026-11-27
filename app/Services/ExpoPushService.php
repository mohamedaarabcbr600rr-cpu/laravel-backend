<?php

namespace App\Services;

use App\Models\PushToken;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class ExpoPushService
{
    private const ENDPOINT = 'https://exp.host/--/api/v2/push/send';

    /**
     * Envoie un push à tous les appareils d'un utilisateur.
     *
     * @param User|int $user
     * @param array    $data  Données lues par l'app au clic (type, ids...)
     */
    public static function sendToUser($user, string $title, string $body, array $data = []): void
    {
        try {
            $userId = $user instanceof User ? $user->id : (int) $user;

            $tokens = PushToken::where('user_id', $userId)->pluck('token')->all();
            if (empty($tokens)) {
                return;
            }

            foreach (array_chunk($tokens, 100) as $chunk) {
                $messages = array_map(fn ($token) => [
                    'to' => $token,
                    'title' => $title,
                    'body' => $body,
                    'data' => $data,
                    'sound' => 'default',
                    'channelId' => 'default',
                    'priority' => 'high',
                ], $chunk);

                $response = Http::timeout(5)
                    ->acceptJson()
                    ->post(self::ENDPOINT, $messages);

                if (!$response->successful()) {
                    Log::warning('Expo push: réponse en erreur', ['status' => $response->status()]);
                    continue;
                }

                // Supprime les jetons morts (app désinstallée, etc.)
                foreach (($response->json('data') ?? []) as $i => $ticket) {
                    if (($ticket['status'] ?? '') === 'error'
                        && ($ticket['details']['error'] ?? '') === 'DeviceNotRegistered') {
                        PushToken::where('token', $chunk[$i])->delete();
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Expo push: échec', ['message' => $e->getMessage()]);
        }
    }
}