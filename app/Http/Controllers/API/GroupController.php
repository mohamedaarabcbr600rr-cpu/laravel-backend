<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\GroupMessage;
use App\Events\GroupMessageSent;
use App\Services\ExpoPushService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class GroupController extends Controller
{
    /**
     * All groups, with member count and whether the current user has joined
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $groups = Group::withCount('users')->get()->map(function ($group) use ($user) {
            return $this->formatGroupSummary($group, $user);
        });

        return response()->json($groups);
    }

    /**
     * Shared formatter: adds last message preview + unread count + membership status
     */
    private function formatGroupSummary(Group $group, $user)
    {
        $membership = $group->users()->where('users.id', $user->id)->first();
        $isMember = $membership !== null;

        $lastMessage = GroupMessage::where('group_id', $group->id)
            ->with('user:id,name')
            ->latest('created_at')
            ->first();

        $unreadCount = 0;
        if ($isMember) {
            $lastReadAt = $membership->pivot->last_read_at;
            $unreadCount = GroupMessage::where('group_id', $group->id)
                ->where('user_id', '!=', $user->id)
                ->when($lastReadAt, fn ($q) => $q->where('created_at', '>', $lastReadAt))
                ->count();
        }

        return [
            'id' => $group->id,
            'name' => $group->name,
            'description' => $group->description,
            'cover_image' => $group->cover_image,
            'members_count' => $group->users_count ?? $group->users()->count(),
            'is_member' => $isMember,
            'is_admin' => (int) $group->created_by === (int) $user->id,
            'invite_token' => $isMember ? $group->invite_token : null,
            'last_message' => $lastMessage ? [
                'content' => $lastMessage->content,
                'user_name' => $lastMessage->user?->name,
                'created_at' => $lastMessage->created_at?->toIso8601String(),
            ] : null,
            'unread_count' => $unreadCount,
        ];
    }

    /**
     * Groups the current user has joined
     */
    public function myGroups(Request $request)
    {
        $user = $request->user();

        $groups = $user->groups()->withCount('users')->get()->map(function ($group) use ($user) {
            return $this->formatGroupSummary($group, $user);
        });

        return response()->json($groups);
    }

    /**
     * Create a new group (creator automatically joins)
     */
    public function store(Request $request)
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string',
            'cover_image' => 'nullable|image|max:5120',
        ]);

        $user = $request->user();

        $coverPath = null;
        if ($request->hasFile('cover_image')) {
            $coverPath = $request->file('cover_image')->store('group-covers', 'public');
            $coverPath = '/storage/' . $coverPath;
        }

        $group = Group::create([
            'name' => $request->name,
            'description' => $request->description,
            'cover_image' => $coverPath,
            'created_by' => $user->id,
        ]);

        $group->users()->attach($user->id);

        return response()->json($group, 201);
    }

    /**
     * Join a group
     */
    public function join(Request $request, $id)
    {
        $user = $request->user();
        $group = Group::findOrFail($id);

        $group->users()->syncWithoutDetaching([$user->id]);

        return response()->json(['success' => true]);
    }

    /**
     * Leave a group
     */
    public function leave(Request $request, $id)
    {
        $user = $request->user();
        $group = Group::findOrFail($id);

        $group->users()->detach($user->id);

        return response()->json(['success' => true]);
    }

    /**
     * List members of a group (for avatar stack in header)
     */
    public function members(Request $request, $id)
    {
        $user = $request->user();
        $group = Group::findOrFail($id);

        if (!$group->users()->where('users.id', $user->id)->exists()) {
            return response()->json(['error' => 'Vous devez rejoindre ce groupe'], 403);
        }

        $members = $group->users()->select('users.id', 'users.name', 'users.profile_pic')->get();

        return response()->json($members);
    }

    /**
     * Join a group via its invite link/token
     */
    public function joinByToken(Request $request, $token)
    {
        $user = $request->user();
        $group = Group::where('invite_token', $token)->first();

        if (!$group) {
            return response()->json(['error' => 'Lien d\'invitation invalide'], 404);
        }

        $group->users()->syncWithoutDetaching([$user->id]);

        return response()->json($this->formatGroupSummary($group->fresh(), $user));
    }

    /**
     * Delete a group (creator/admin only)
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();
        $group = Group::findOrFail($id);

        if ((int) $group->created_by !== (int) $user->id) {
            return response()->json(['error' => 'Seul le créateur du groupe peut le supprimer'], 403);
        }

        $group->delete();

        return response()->json(['success' => true]);
    }

    /**
     * Get all messages in a group (members only)
     */
    public function getMessages(Request $request, $id)
    {
        $user = $request->user();
        $group = Group::findOrFail($id);

        if (!$group->users()->where('users.id', $user->id)->exists()) {
            return response()->json(['error' => 'Vous devez rejoindre ce groupe pour voir les messages'], 403);
        }

        $messages = GroupMessage::where('group_id', $id)
            ->with(['user', 'replyTo.user'])
            ->orderBy('created_at', 'asc')
            ->get();

        $group->users()->updateExistingPivot($user->id, ['last_read_at' => now()]);

        return response()->json($messages);
    }

    /**
     * Signal "je consulte ce groupe" (heartbeat envoyé par l'app tant que l'écran est ouvert).
     * Les membres qui consultent le groupe ne reçoivent pas de notification push.
     * Route: POST /api/groups/{id}/viewing
     */
    public function viewing(Request $request, $id)
    {
        $user = $request->user();
        $key = "group_viewing:{$id}:{$user->id}";

        if ($request->boolean('viewing', true)) {
            Cache::put($key, true, now()->addSeconds(45));
        } else {
            Cache::forget($key);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * Send a message in a group (members only)
     */
    public function sendMessage(Request $request, $id)
    {
        $request->validate([
            'content' => 'nullable|string',
            'file' => 'nullable|file|max:51200', // up to 50MB, to allow short videos
            'reply_to_id' => 'nullable|exists:group_messages,id',
        ]);

        $user = $request->user();
        $group = Group::findOrFail($id);

        if (!$group->users()->where('users.id', $user->id)->exists()) {
            return response()->json(['error' => 'Vous devez rejoindre ce groupe pour envoyer un message'], 403);
        }

        $filePath = null;
        $fileType = null;
        $fileName = null;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $filePath = $file->store('group-messages', 'public');
            $fileType = $file->getMimeType();
            $fileName = mb_substr($file->getClientOriginalName(), 0, 255);
        }

        $message = GroupMessage::create([
            'group_id' => $id,
            'user_id' => $user->id,
            'content' => $request->content,
            'file_path' => $filePath,
            'file_type' => $fileType,
            'file_name' => $fileName,
            'reply_to_id' => $request->reply_to_id,
        ]);

        $message->load(['user', 'replyTo.user']);

        broadcast(new GroupMessageSent($message))->toOthers();

                // 📲 Push mobile aux membres (app fermée), après l'envoi de la réponse
        $content = $request->content;
        app()->terminating(function () use ($group, $user, $content, $filePath, $fileType) {
            $this->notifyGroupMembers($group, $user, $content, $filePath, $fileType);
        });

        return response()->json($message, 201);
    }

    /**
     * Envoie une notification push à tous les membres, sauf l'expéditeur
     * et ceux qui consultent déjà la conversation.
     */
    private function notifyGroupMembers(Group $group, $sender, $content, $filePath, $fileType): void
    {
        try {
            $content = trim((string) $content);

            if ($content === '🎤' || ($filePath && $content === '' && str_starts_with((string) $fileType, 'audio'))) {
                $body = '🎤 Message vocal';
            } elseif ($filePath && $content === '') {
                $mime = (string) $fileType;
                $body = str_starts_with($mime, 'image') ? '📷 Photo'
                    : (str_starts_with($mime, 'video') ? '🎥 Vidéo' : '📎 Fichier');
            } else {
                $body = Str::limit($content, 100);
            }

            $body = ($sender->name ?? 'Membre') . ' : ' . $body;

            $memberIds = $group->users()
                ->where('users.id', '!=', $sender->id)
                ->pluck('users.id');

            foreach ($memberIds as $memberId) {
                if (Cache::has("group_viewing:{$group->id}:{$memberId}")) {
                    continue;
                }

                ExpoPushService::sendToUser(
                    (int) $memberId,
                    $group->name,
                    $body,
                    [
                        'type' => 'group_message',
                        'group_id' => (int) $group->id,
                        'sender_id' => (int) $sender->id,
                    ]
                );
            }
        } catch (\Throwable $e) {
            \Log::warning('Group push failed: ' . $e->getMessage());
        }
    }

    /**
     * Delete a group message for everyone (soft — keeps history, shows placeholder)
     */
    public function deleteMessage(Request $request, $messageId)
    {
        $user = $request->user();
        $message = GroupMessage::findOrFail($messageId);

        if ((int) $message->user_id !== (int) $user->id) {
            return response()->json(['error' => 'Vous ne pouvez supprimer que vos propres messages'], 403);
        }

        $message->update(['deleted_for_everyone_at' => now()]);
        $message->load(['user', 'replyTo.user']);

        broadcast(new GroupMessageSent($message))->toOthers();

        return response()->json($message);
    }
}