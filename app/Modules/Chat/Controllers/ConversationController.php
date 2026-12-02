<?php

namespace App\Modules\Chat\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Participant;
use App\Models\User;
use App\Models\UserBlock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ConversationController extends Controller
{
    public function index(Request $request)
    {
        $authUserId = auth()->id();

        $conversations = Conversation::whereHas('participants', function ($q) use ($authUserId) {
                $q->where('user_id', $authUserId);
            })
            ->with([
                'lastMessage',
                'participants.user' => function ($q) {
                    $q->select('id', 'name', 'username', 'avatar', 'is_online', 'last_active_at')->with('activeStatus');
                }
            ])
            ->orderByDesc('updated_at')
            ->get()
            ->map(function ($conv) use ($authUserId) {
                $myParticipant = $conv->participants->firstWhere('user_id', $authUserId);
                $conv->setAttribute('is_pinned', (bool) ($myParticipant?->is_pinned ?? false));
                $conv->setAttribute('pinned_at', $myParticipant?->pinned_at);
                $conv->setAttribute('is_muted', (bool) ($myParticipant?->isCurrentlyMuted() ?? false));
                $conv->setAttribute('muted_until', $myParticipant?->muted_until);
                return $conv;
            })
            ->sortByDesc(function ($conv) {
                $pinFlag = $conv->is_pinned ? 1 : 0;
                $pinTime = $conv->pinned_at ? $conv->pinned_at->timestamp : 0;
                $updatedTime = $conv->updated_at ? $conv->updated_at->timestamp : 0;
                return [$pinFlag, $pinTime, $updatedTime];
            })
            ->values();

        return response()->json($conversations);
    }

    public function getOrCreate1on1(Request $request)
    {
        $request->validate([
            'target_user_id' => ['required', 'exists:users,id'],
        ]);

        $authUserId = (int) auth()->id();
        $targetUserId = (int) $request->target_user_id;

        if (UserBlock::isBlockedBetween($authUserId, $targetUserId)) {
            return response()->json(['message' => 'Không thể tạo cuộc trò chuyện do có trạng thái chặn.'], 403);
        }

        // Tìm cuộc hội thoại 1-1 đã tồn tại giữa 2 người này
        $conversation = Conversation::where('is_group', false)
            ->whereHas('participants', function ($q) use ($authUserId) {
                $q->where('user_id', $authUserId);
            })
            ->whereHas('participants', function ($q) use ($targetUserId) {
                $q->where('user_id', $targetUserId);
            })
            ->first();

        if ($conversation) {
            return response()->json($conversation);
        }

        // Nếu chưa có, tạo mới
        return DB::transaction(function () use ($authUserId, $targetUserId) {
            $conversation = Conversation::create([
                'is_group' => false,
            ]);

            // Tạo participant cho cả 2 người
            Participant::create([
                'conversation_id' => $conversation->id,
                'user_id' => $authUserId,
                'role' => Participant::ROLE_MEMBER,
            ]);

            Participant::create([
                'conversation_id' => $conversation->id,
                'user_id' => $targetUserId,
                'role' => Participant::ROLE_MEMBER,
            ]);

            return response()->json($conversation);
        });
    }

    public function storeGroup(Request $request)
    {
        $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['exists:users,id'],
        ]);

        $authUserId = auth()->id();
        
        $userIds = array_diff($request->user_ids, [$authUserId]);
        
        if (empty($userIds)) {
            return response()->json(['message' => 'Need at least one other member.'], 422);
        }

        $groupName = $request->name;
        if (empty($groupName)) {
            $users = User::whereIn('id', array_slice($userIds, 0, 2))->pluck('name')->toArray();
            $groupName = auth()->user()->name . ', ' . implode(', ', $users);
            if (count($userIds) > 2) {
                $groupName .= '...';
            }
        }

        return DB::transaction(function () use ($authUserId, $userIds, $groupName) {
            $conversation = Conversation::create([
                'is_group' => true,
                'name' => $groupName,
            ]);

            Participant::create([
                'conversation_id' => $conversation->id,
                'user_id' => $authUserId,
                'role' => Participant::ROLE_ADMIN,
            ]);

            foreach ($userIds as $id) {
                Participant::create([
                    'conversation_id' => $conversation->id,
                    'user_id' => $id,
                    'role' => Participant::ROLE_MEMBER,
                ]);
            }

            $loadedConversation = $conversation->load(['participants.user' => function ($q) {
                $q->select('id', 'name', 'username', 'avatar', 'is_online', 'last_active_at')->with('activeStatus');
            }]);

            $adder = auth()->user();
            foreach ($userIds as $id) {
                $user = User::find($id);
                if ($user) {
                    $user->notify(new \App\Modules\Chat\Notifications\GroupAddedNoti($adder, $loadedConversation));
                    broadcast(new \App\Events\AddedToGroup($loadedConversation, $id))->toOthers();
                }
            }

            return response()->json($loadedConversation);
        });
    }

    public function addMembers(Request $request, $id)
    {
        $request->validate([
            'user_ids' => ['required', 'array', 'min:1'],
            'user_ids.*' => ['exists:users,id'],
        ]);

        $authUserId = auth()->id();
        $conversation = Conversation::findOrFail($id);

        if (!$conversation->is_group) {
            return response()->json(['message' => 'Not a group chat.'], 400);
        }

        $actorParticipant = Participant::where('conversation_id', $id)
            ->where('user_id', $authUserId)
            ->whereIn('role', [Participant::ROLE_ADMIN, Participant::ROLE_SUB_ADMIN])
            ->first();

        if (!$actorParticipant) {
            return response()->json(['message' => 'Only admins or sub-admins can add members.'], 403);
        }

        return DB::transaction(function () use ($conversation, $request) {
            $newlyAddedIds = [];
            foreach ($request->user_ids as $userId) {
                $exists = Participant::where('conversation_id', $conversation->id)
                    ->where('user_id', $userId)
                    ->exists();

                if (!$exists) {
                    Participant::create([
                        'conversation_id' => $conversation->id,
                        'user_id' => $userId,
                        'role' => Participant::ROLE_MEMBER,
                    ]);
                    $newlyAddedIds[] = $userId;
                }
            }

            $loadedConversation = $conversation->load(['participants.user' => function ($q) {
                $q->select('id', 'name', 'username', 'avatar', 'is_online', 'last_active_at')->with('activeStatus');
            }]);

            $adder = auth()->user();
            foreach ($newlyAddedIds as $uid) {
                $user = User::find($uid);
                if ($user) {
                    $user->notify(new \App\Modules\Chat\Notifications\GroupAddedNoti($adder, $loadedConversation));
                    broadcast(new \App\Events\AddedToGroup($loadedConversation, $uid))->toOthers();
                }
            }

            return response()->json($loadedConversation);
        });
    }

    public function removeMember($id, $userId)
    {
        $authUserId = auth()->id();
        $conversation = Conversation::findOrFail($id);

        if (!$conversation->is_group) {
            return response()->json(['message' => 'Not a group chat.'], 400);
        }

        $participantToRemove = Participant::where('conversation_id', $id)
            ->where('user_id', $userId)
            ->first();

        if (!$participantToRemove) {
            return response()->json(['message' => 'User not in group.'], 404);
        }

        if ((int) $userId !== (int) $authUserId) {
            $actorParticipant = Participant::where('conversation_id', $id)
                ->where('user_id', $authUserId)
                ->first();

            if (!$actorParticipant || !$actorParticipant->canManageGroup()) {
                return response()->json(['message' => 'Only admins or sub-admins can remove members.'], 403);
            }

            // Phó nhóm (sub_admin) chỉ được phép xóa thành viên thường (member)
            if ($actorParticipant->isSubAdmin() && $participantToRemove->role !== Participant::ROLE_MEMBER) {
                return response()->json(['message' => 'Sub-admins can only remove regular members.'], 403);
            }
        }

        $removedRole = $participantToRemove->role;
        $participantToRemove->delete();

        // Quy tắc kế thừa quyền tự động khi Trưởng nhóm rời nhóm
        if ((int) $userId === (int) $authUserId && $removedRole === Participant::ROLE_ADMIN) {
            $otherAdminExists = Participant::where('conversation_id', $id)
                ->where('role', Participant::ROLE_ADMIN)
                ->exists();

            if (!$otherAdminExists) {
                // Ưu tiên 1: Phó nhóm (sub_admin) tham gia sớm nhất
                $successor = Participant::where('conversation_id', $id)
                    ->where('role', Participant::ROLE_SUB_ADMIN)
                    ->orderBy('id', 'asc')
                    ->first();

                // Ưu tiên 2: Thành viên (member) tham gia sớm nhất
                if (!$successor) {
                    $successor = Participant::where('conversation_id', $id)
                        ->orderBy('id', 'asc')
                        ->first();
                }

                if ($successor) {
                    $successor->update(['role' => Participant::ROLE_ADMIN]);
                }
            }
        }

        return response()->json(['message' => 'Member removed successfully.']);
    }

    public function updateMemberRole(Request $request, $id, $userId)
    {
        $validated = $request->validate([
            'role' => ['required', 'string', 'in:admin,sub_admin,member'],
        ]);

        $authUserId = auth()->id();
        $conversation = Conversation::findOrFail($id);

        if (!$conversation->is_group) {
            return response()->json(['message' => 'Not a group chat.'], 400);
        }

        $adminParticipant = Participant::where('conversation_id', $id)
            ->where('user_id', $authUserId)
            ->where('role', Participant::ROLE_ADMIN)
            ->first();

        if (!$adminParticipant) {
            return response()->json(['message' => 'Only group admins can change member roles.'], 403);
        }

        $targetParticipant = Participant::where('conversation_id', $id)
            ->where('user_id', $userId)
            ->first();

        if (!$targetParticipant) {
            return response()->json(['message' => 'Target user is not a member of this group.'], 404);
        }

        $newRole = $validated['role'];

        if ((int) $userId === (int) $authUserId && $newRole !== Participant::ROLE_ADMIN) {
            return response()->json(['message' => 'Admin cannot demote themselves directly. Transfer admin role to another member first.'], 422);
        }

        DB::transaction(function () use ($adminParticipant, $targetParticipant, $newRole, $userId, $authUserId) {
            $targetParticipant->update(['role' => $newRole]);

            // Nếu chuyển nhượng quyền Trưởng nhóm (admin) cho người khác, hạ người chuyển xuống sub_admin
            if ($newRole === Participant::ROLE_ADMIN && (int) $userId !== (int) $authUserId) {
                $adminParticipant->update(['role' => Participant::ROLE_SUB_ADMIN]);
            }
        });

        $loadedConversation = $conversation->load(['participants.user' => function ($q) {
            $q->select('id', 'name', 'username', 'avatar', 'is_online', 'last_active_at')->with('activeStatus');
        }]);

        broadcast(new \App\Events\GroupUpdated($loadedConversation, 'role_updated'))->toOthers();

        return response()->json([
            'message'      => 'Member role updated successfully.',
            'participant'  => $targetParticipant->fresh(),
            'conversation' => $loadedConversation,
        ]);
    }

    public function updateGroup(Request $request, $id)
    {
        $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'avatar' => ['nullable', 'image', 'max:2048'] 
        ]);

        $authUserId = auth()->id();
        $conversation = Conversation::findOrFail($id);

        if (!$conversation->is_group) {
            return response()->json(['message' => 'Not a group chat.'], 400);
        }

        $managerParticipant = Participant::where('conversation_id', $id)
            ->where('user_id', $authUserId)
            ->whereIn('role', [Participant::ROLE_ADMIN, Participant::ROLE_SUB_ADMIN])
            ->first();

        if (!$managerParticipant) {
            return response()->json(['message' => 'Only admins or sub-admins can update group info.'], 403);
        }

        $updates = [];
        if ($request->has('name')) {
            $updates['name'] = $request->name;
        }

        if ($request->hasFile('avatar')) {
            $path = $request->file('avatar')->store('avatars', 'public');
            $updates['avatar'] = 'storage/' . $path;
        }

        if (!empty($updates)) {
            $conversation->update($updates);
        }

        return response()->json($conversation->load(['participants.user' => function ($q) {
            $q->select('id', 'name', 'username', 'avatar', 'is_online', 'last_active_at')->with('activeStatus');
        }]));
    }

    public function markAsDelivered(Request $request, $id)
    {
        $request->validate([
            'message_id' => ['required', 'string'],
        ]);

        $authUserId = auth()->id();
        $participant = Participant::where('conversation_id', $id)
            ->where('user_id', $authUserId)
            ->firstOrFail();

        $participant->update([
            'last_delivered_message_id' => $request->message_id,
        ]);

        broadcast(new \App\Events\MessageDelivered($id, $request->message_id, $authUserId))->toOthers();

        return response()->json(['message' => 'Marked as delivered']);
    }

    public function markAsRead(Request $request, $id)
    {
        $request->validate([
            'message_id' => ['required', 'string'],
        ]);

        $authUserId = auth()->id();
        $participant = Participant::where('conversation_id', $id)
            ->where('user_id', $authUserId)
            ->firstOrFail();

        $participant->update([
            'last_read_message_id' => $request->message_id,
        ]);

        broadcast(new \App\Events\MessageRead($id, $request->message_id, $authUserId))->toOthers();

        return response()->json(['message' => 'Marked as read']);
    }

    public function togglePin(Request $request, $id)
    {
        $validated = $request->validate([
            'is_pinned' => ['nullable', 'boolean'],
        ]);

        $authUserId = (int) auth()->id();
        $participant = Participant::where('conversation_id', $id)
            ->where('user_id', $authUserId)
            ->first();

        if (!$participant) {
            return response()->json(['message' => 'Unauthorized access to this conversation.'], 403);
        }

        $targetPin = array_key_exists('is_pinned', $validated) && $validated['is_pinned'] !== null
            ? (bool) $validated['is_pinned']
            : !$participant->is_pinned;

        if ($targetPin && !$participant->is_pinned) {
            $pinnedCount = Participant::where('user_id', $authUserId)
                ->where('is_pinned', true)
                ->count();

            if ($pinnedCount >= 5) {
                return response()->json([
                    'message' => 'Bạn chỉ có thể ghim tối đa 5 cuộc hội thoại.',
                ], 422);
            }
        }

        $participant->update([
            'is_pinned' => $targetPin,
            'pinned_at' => $targetPin ? now() : null,
        ]);

        $totalPinned = Participant::where('user_id', $authUserId)
            ->where('is_pinned', true)
            ->count();

        return response()->json([
            'conversation_id' => (int) $id,
            'is_pinned'       => (bool) $participant->is_pinned,
            'pinned_at'       => $participant->pinned_at,
            'pinned_count'    => $totalPinned,
        ], 200);
    }

    public function toggleMute(Request $request, $id)
    {
        $validated = $request->validate([
            'mute'             => ['nullable', 'boolean'],
            'duration_minutes' => ['nullable', 'integer', 'min:1', 'max:525600'],
            'forever'          => ['nullable', 'boolean'],
        ]);

        $authUserId = (int) auth()->id();
        $participant = Participant::where('conversation_id', $id)
            ->where('user_id', $authUserId)
            ->first();

        if (!$participant) {
            return response()->json(['message' => 'Unauthorized access to this conversation.'], 403);
        }

        $shouldMute = array_key_exists('mute', $validated) && $validated['mute'] !== null
            ? (bool) $validated['mute']
            : !$participant->isCurrentlyMuted();

        if (!$shouldMute) {
            $participant->update([
                'is_muted'    => false,
                'muted_until' => null,
            ]);
        } else {
            $isForever = (bool) ($validated['forever'] ?? false) || empty($validated['duration_minutes']);
            $participant->update([
                'is_muted'    => true,
                'muted_until' => $isForever ? null : now()->addMinutes((int) $validated['duration_minutes']),
            ]);
        }

        $participant->refresh();

        return response()->json([
            'conversation_id' => (int) $id,
            'is_muted'        => $participant->isCurrentlyMuted(),
            'muted_until'     => $participant->muted_until,
        ], 200);
    }
}
