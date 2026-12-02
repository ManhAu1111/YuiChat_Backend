<?php

namespace App\Modules\Chat\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Participant;
use App\Models\Sticker;
use App\Models\User;
use App\Models\UserBlock;
use App\Modules\Chat\Notifications\MessageReactionNoti;
use App\Events\MessageSent;
use App\Events\MessageUpdated;
use App\Jobs\SendFcmNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class MessageController extends Controller
{
    public function index(Request $request, $conversationId)
    {
        $authUserId = auth()->id();

        $isParticipant = Participant::where('conversation_id', $conversationId)
            ->where('user_id', $authUserId)
            ->exists();

        if (!$isParticipant) {
            return response()->json(['message' => 'Unauthorized access to this conversation.'], 403);
        }

        $messages = Message::withTrashed()
            ->where('conversation_id', (int) $conversationId)
            ->with(['sender:id,name,username,avatar'])
            ->orderBy('created_at', 'desc')
            ->paginate(50);

        // Reverse to ascending for the frontend
        $messages->setCollection($messages->getCollection()->reverse()->values());

        return response()->json($messages);
    }

    public function store(Request $request, $conversationId)
    {
        $validated = $request->validate([
            'content'        => ['nullable', 'string'],
            'type'           => ['nullable', 'string', 'in:text,image,file,sticker'],
            'metadata'       => ['nullable', 'array'],
            'attachment_url' => ['nullable', 'string'],
            'file_name'      => ['nullable', 'string', 'max:255'],
            'file_type'      => ['nullable', 'string', 'max:100'],
            'file_size'      => ['nullable', 'integer', 'min:0'],
            'attachments'    => ['nullable', 'array'],
            'attachments.*.file_url'  => ['required', 'string'],
            'attachments.*.file_name' => ['nullable', 'string', 'max:255'],
            'attachments.*.file_type' => ['nullable', 'string', 'max:100'],
            'attachments.*.file_size' => ['nullable', 'integer', 'min:0'],
        ]);

        $type = $validated['type'] ?? 'text';
        $hasAttachments = !empty($validated['attachments']) || !empty($validated['attachment_url']);
        $inputMetadata = $validated['metadata'] ?? [];
        $hasSticker = $type === 'sticker' && (!empty($inputMetadata['sticker_id']) || !empty($inputMetadata['sticker_url']));

        // Cần có ít nhất content, attachment hoặc sticker hợp lệ
        if (empty($validated['content']) && !$hasAttachments && !$hasSticker) {
            return response()->json(['message' => 'Tin nhắn phải có nội dung, nhãn dán hoặc file đính kèm.'], 422);
        }

        $authUserId = auth()->id();

        $isParticipant = Participant::where('conversation_id', $conversationId)
            ->where('user_id', $authUserId)
            ->exists();

        if (!$isParticipant) {
            return response()->json(['message' => 'Action unauthorized.'], 403);
        }

        // Kiểm tra trạng thái chặn đối với hội thoại 1-1
        $conversationObj = Conversation::find($conversationId);
        if ($conversationObj && !$conversationObj->is_group) {
            $otherUserId = Participant::where('conversation_id', $conversationId)
                ->where('user_id', '!=', $authUserId)
                ->value('user_id');
            if ($otherUserId && UserBlock::isBlockedBetween((int) $authUserId, (int) $otherUserId)) {
                return response()->json(['message' => 'Không thể gửi tin nhắn do có trạng thái chặn.'], 403);
            }
        }

        $attachmentsData = $validated['attachments'] ?? [];
        if (empty($attachmentsData) && !empty($validated['attachment_url'])) {
            $attachmentsData[] = [
                'file_url'  => $validated['attachment_url'],
                'file_name' => $validated['file_name'] ?? null,
                'file_type' => $validated['file_type'] ?? null,
                'file_size' => $validated['file_size'] ?? null,
            ];
        }

        // Xác định type: nếu không truyền lên thì suy ra từ attachment
        if ($type === 'text' && !empty($attachmentsData)) {
            $type = str_starts_with($attachmentsData[0]['file_type'] ?? '', 'image/') ? 'image' : 'file';
        }

        // Lưu metadata vào cột metadata của message (hỗ trợ cả file đính kèm và sticker)
        $metadata = null;
        $contentText = $validated['content'] ?? null;
        if ($type === 'sticker') {
            $sticker = !empty($inputMetadata['sticker_id']) ? Sticker::find($inputMetadata['sticker_id']) : null;
            if ($sticker) {
                $metadata = [
                    'sticker_id'  => $sticker->id,
                    'pack_id'     => $sticker->pack_id,
                    'sticker_url' => $sticker->image_url,
                    'format'      => $sticker->format,
                    'alt'         => $inputMetadata['alt'] ?? $sticker->code,
                ];
            } else {
                $metadata = [
                    'sticker_id'  => $inputMetadata['sticker_id'] ?? null,
                    'pack_id'     => $inputMetadata['pack_id'] ?? null,
                    'sticker_url' => $inputMetadata['sticker_url'] ?? null,
                    'format'      => $inputMetadata['format'] ?? 'png',
                    'alt'         => $inputMetadata['alt'] ?? 'Sticker',
                ];
            }
            $contentText = $contentText ?: '[Nhãn dán]';
        } elseif (!empty($attachmentsData)) {
            if (count($attachmentsData) === 1) {
                $metadata = [
                    'file_name' => $attachmentsData[0]['file_name'] ?? null,
                    'file_size' => $attachmentsData[0]['file_size'] ?? null,
                    'file_type' => $attachmentsData[0]['file_type'] ?? null,
                ];
            } else {
                $metadata = ['file_count' => count($attachmentsData)];
            }
        }

        $message = Message::create([
            'conversation_id' => (int) $conversationId,
            'sender_id'       => (int) $authUserId,
            'content'         => $contentText,
            'type'            => $type,
            'is_pinned'       => false,
            'metadata'        => $metadata,
            'attachments'     => $attachmentsData,
            'reactions'       => [],
            'edit_count'      => 0,
            'edit_history'    => [],
        ]);

        // Cập nhật last_message_id của cuộc hội thoại (MariaDB)
        Conversation::where('id', $conversationId)->update([
            'last_message_id' => $message->_id ?? $message->id,
            'updated_at'      => now(),
        ]);

        $messageWithRelations = $message->load(['sender:id,name,username,avatar']);

        broadcast(new MessageSent($messageWithRelations))->toOthers();

        // Dispatch FCM Push Notifications (bỏ qua những thành viên đang tắt thông báo)
        $recipientIds = Participant::where('conversation_id', $conversationId)
            ->where('user_id', '!=', $authUserId)
            ->get()
            ->filter(fn ($p) => !$p->isCurrentlyMuted())
            ->pluck('user_id')
            ->toArray();

        if (!empty($recipientIds)) {
            $senderName = $messageWithRelations->sender->name ?? 'Người dùng';
            $title = "Tin nhắn mới từ " . $senderName;
            $body = clone $message;
            $bodyText = match ($body->type) {
                'text'    => $body->content,
                'image'   => 'Đã gửi một ảnh',
                'sticker' => 'Đã gửi một nhãn dán',
                default   => 'Đã gửi một file',
            };
            
            SendFcmNotification::dispatch($recipientIds, $title, $bodyText, [
                'conversation_id' => (string) $conversationId,
                'message_id' => (string) ($message->_id ?? $message->id)
            ]);
        }

        return response()->json($messageWithRelations, 201);
    }

    public function update(Request $request, $id)
    {
        $validated = $request->validate([
            'content' => ['required', 'string', 'max:5000'],
        ]);

        $authUserId = (int) auth()->id();
        $message = Message::withTrashed()->find($id);

        if (!$message) {
            return response()->json(['message' => 'Message not found.'], 404);
        }

        if ($message->trashed()) {
            return response()->json(['message' => 'Cannot edit a recalled message.'], 422);
        }

        $isParticipant = Participant::where('conversation_id', $message->conversation_id)
            ->where('user_id', $authUserId)
            ->exists();

        if (!$isParticipant || (int) $message->sender_id !== $authUserId) {
            return response()->json(['message' => 'You can only edit your own messages.'], 403);
        }

        $newContent = trim($validated['content']);
        if ($newContent === '') {
            return response()->json(['message' => 'Message content cannot be empty.'], 422);
        }

        if ($message->content !== $newContent) {
            $editHistory = is_array($message->edit_history) ? $message->edit_history : [];
            $editHistory[] = [
                'old_content' => $message->getOriginalContentForAudit(),
                'edited_at'   => now()->toISOString(),
            ];

            $message->content = $newContent;
            $message->edit_history = $editHistory;
            $message->edit_count = count($editHistory);
            $message->save();

            $this->invalidateAICache($message->conversation_id);
        }

        $messageWithRelations = $message->load(['sender:id,name,username,avatar']);
        broadcast(new MessageUpdated($messageWithRelations, 'edited'))->toOthers();

        return response()->json($messageWithRelations, 200);
    }

    public function destroy($id)
    {
        $authUserId = (int) auth()->id();
        $message = Message::withTrashed()->find($id);

        if (!$message) {
            return response()->json(['message' => 'Message not found.'], 404);
        }

        if ($message->trashed()) {
            return response()->json(['message' => 'Message already recalled.'], 200);
        }

        $actorParticipant = Participant::where('conversation_id', $message->conversation_id)
            ->where('user_id', $authUserId)
            ->first();

        if (!$actorParticipant) {
            return response()->json(['message' => 'Unauthorized access to this conversation.'], 403);
        }

        $isOwnMessage = ((int) $message->sender_id === $authUserId);

        if (!$isOwnMessage) {
            $conversation = Conversation::find($message->conversation_id);
            if (!$conversation || !$conversation->is_group) {
                return response()->json(['message' => 'You can only recall your own messages in 1-on-1 chat.'], 403);
            }

            if ($actorParticipant->role === Participant::ROLE_MEMBER) {
                return response()->json(['message' => 'Members cannot recall others messages.'], 403);
            }

            if ($actorParticipant->role === Participant::ROLE_SUB_ADMIN) {
                $senderParticipant = Participant::where('conversation_id', $message->conversation_id)
                    ->where('user_id', $message->sender_id)
                    ->first();
                $senderRole = $senderParticipant ? $senderParticipant->role : Participant::ROLE_MEMBER;

                if ($senderRole !== Participant::ROLE_MEMBER) {
                    return response()->json(['message' => 'Sub-admins can only recall messages from regular members.'], 403);
                }
            }
        }

        $message->deleted_by = $authUserId;
        $message->is_pinned = false;
        $message->save();
        $message->delete(); // MongoSoftDeletes: đặt deleted_at, giữ nguyên content gốc trong DB

        $this->invalidateAICache($message->conversation_id);

        $messageWithRelations = $message->load(['sender:id,name,username,avatar']);
        broadcast(new MessageUpdated($messageWithRelations, 'recalled'))->toOthers();

        return response()->json([
            'message' => 'Message recalled successfully.',
            'data'    => $messageWithRelations,
        ], 200);
    }

    public function history($id)
    {
        $authUserId = (int) auth()->id();
        $message = Message::withTrashed()->find($id);

        if (!$message) {
            return response()->json(['message' => 'Message not found.'], 404);
        }

        $viewerParticipant = Participant::where('conversation_id', $message->conversation_id)
            ->where('user_id', $authUserId)
            ->first();

        if (!$viewerParticipant) {
            return response()->json(['message' => 'Unauthorized access to this conversation.'], 403);
        }

        $isRecalled = $message->trashed();

        // Nếu tin nhắn đã bị thu hồi: Kiểm tra phân quyền kiểm toán 3 cấp (BR-02)
        if ($isRecalled) {
            $viewerRole = $viewerParticipant->role;

            if ($viewerRole === Participant::ROLE_MEMBER) {
                return response()->json([
                    'message' => 'Regular members are not allowed to inspect recalled messages.',
                ], 403);
            }

            if ($viewerRole === Participant::ROLE_SUB_ADMIN && (int) $message->sender_id !== $authUserId) {
                $senderParticipant = Participant::where('conversation_id', $message->conversation_id)
                    ->where('user_id', $message->sender_id)
                    ->first();
                $senderRole = $senderParticipant ? $senderParticipant->role : Participant::ROLE_MEMBER;

                if ($senderRole !== Participant::ROLE_MEMBER) {
                    return response()->json([
                        'message' => 'Sub-admins can only inspect recalled messages sent by regular members.',
                    ], 403);
                }
            }
        }

        $editHistory = is_array($message->edit_history) ? $message->edit_history : [];
        $rawContent = $message->getOriginalContentForAudit();

        return response()->json([
            'message_id'       => (string) ($message->_id ?? $message->id),
            'conversation_id'  => (int) $message->conversation_id,
            'sender_id'        => (int) $message->sender_id,
            'is_recalled'      => $isRecalled,
            'current_content'  => $isRecalled ? null : $rawContent,
            'original_content' => $rawContent,
            'edit_count'       => (int) ($message->edit_count ?? count($editHistory)),
            'edit_history'     => $editHistory,
            'deleted_at'       => $message->deleted_at,
            'deleted_by'       => $message->deleted_by,
        ], 200);
    }

    public function togglePin(Request $request, $id)
    {
        $validated = $request->validate([
            'is_pinned' => ['required', 'boolean'],
        ]);

        $authUserId = (int) auth()->id();
        $message = Message::find($id);

        if (!$message) {
            return response()->json(['message' => 'Message not found or already recalled.'], 404);
        }

        $participant = Participant::where('conversation_id', $message->conversation_id)
            ->where('user_id', $authUserId)
            ->first();

        if (!$participant) {
            return response()->json(['message' => 'Unauthorized access to this conversation.'], 403);
        }

        $conversation = Conversation::find($message->conversation_id);
        if ($conversation && $conversation->is_group && !$participant->canManageGroup()) {
            return response()->json(['message' => 'Only admins or sub-admins can pin messages in a group.'], 403);
        }

        $metadata = is_array($message->metadata) ? $message->metadata : [];
        $metadata['pinned_by'] = $validated['is_pinned'] ? $authUserId : null;
        $metadata['pinned_at'] = $validated['is_pinned'] ? now()->toISOString() : null;

        $message->is_pinned = (bool) $validated['is_pinned'];
        $message->metadata = $metadata;
        $message->save();

        $messageWithRelations = $message->load(['sender:id,name,username,avatar']);
        broadcast(new MessageUpdated($messageWithRelations, 'pinned'))->toOthers();

        return response()->json($messageWithRelations, 200);
    }

    public function react(Request $request, $id)
    {
        $validated = $request->validate([
            'emoji' => ['required', 'string', 'min:1', 'max:16'],
        ]);

        $authUser = auth()->user();
        $authUserId = (int) $authUser->id;
        $message = Message::withTrashed()->find($id);

        if (!$message) {
            return response()->json(['message' => 'Message not found.'], 404);
        }

        if ($message->trashed()) {
            return response()->json(['message' => 'Cannot react to a recalled message.'], 422);
        }

        $isParticipant = Participant::where('conversation_id', $message->conversation_id)
            ->where('user_id', $authUserId)
            ->exists();

        if (!$isParticipant) {
            return response()->json(['message' => 'Unauthorized access to this conversation.'], 403);
        }

        $emoji = trim($validated['emoji']);
        $reactions = is_array($message->reactions) ? array_values($message->reactions) : [];
        $existingIndex = null;

        foreach ($reactions as $idx => $item) {
            if ((int) ($item['user_id'] ?? 0) === $authUserId) {
                $existingIndex = $idx;
                break;
            }
        }

        $isAddedOrChanged = false;
        if ($existingIndex !== null) {
            if (($reactions[$existingIndex]['emoji'] ?? '') === $emoji) {
                // Bấm lại đúng cảm xúc hiện tại -> Gỡ cảm xúc
                array_splice($reactions, $existingIndex, 1);
            } else {
                // Đổi sang cảm xúc khác
                $reactions[$existingIndex] = [
                    'user_id'    => $authUserId,
                    'user_name'  => $authUser->name,
                    'emoji'      => $emoji,
                    'reacted_at' => now()->toISOString(),
                ];
                $isAddedOrChanged = true;
            }
        } else {
            $reactions[] = [
                'user_id'    => $authUserId,
                'user_name'  => $authUser->name,
                'emoji'      => $emoji,
                'reacted_at' => now()->toISOString(),
            ];
            $isAddedOrChanged = true;
        }

        $message->reactions = array_values($reactions);
        $message->save();

        // Gửi thông báo cho người gửi tin nhắn nếu người thả cảm xúc là người khác
        if ($isAddedOrChanged && (int) $message->sender_id !== $authUserId) {
            $senderUser = User::find($message->sender_id);
            if ($senderUser) {
                $preview = $message->type === 'text'
                    ? mb_substr((string) $message->content, 0, 60)
                    : ($message->type === 'sticker' ? '[Nhãn dán]' : '[Tệp đính kèm]');

                $senderUser->notify(new MessageReactionNoti(
                    (string) ($message->_id ?? $message->id),
                    $emoji,
                    $authUser->name,
                    (int) $message->conversation_id,
                    $preview
                ));
            }
        }

        $messageWithRelations = $message->load(['sender:id,name,username,avatar']);
        broadcast(new MessageUpdated($messageWithRelations, 'reacted'))->toOthers();

        return response()->json($messageWithRelations, 200);
    }

    public function search(Request $request, $conversationId)
    {
        $validated = $request->validate([
            'q'     => ['required', 'string', 'min:1', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $authUserId = (int) auth()->id();
        $isParticipant = Participant::where('conversation_id', $conversationId)
            ->where('user_id', $authUserId)
            ->exists();

        if (!$isParticipant) {
            return response()->json(['message' => 'Unauthorized access to this conversation.'], 403);
        }

        $keyword = trim($validated['q']);
        $limit = (int) ($validated['limit'] ?? 20);

        $results = Message::where('conversation_id', (int) $conversationId)
            ->where('content', 'like', '%' . $keyword . '%')
            ->with(['sender:id,name,username,avatar'])
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();

        return response()->json([
            'conversation_id' => (int) $conversationId,
            'query'           => $keyword,
            'count'           => $results->count(),
            'data'            => $results->values(),
        ], 200);
    }

    public function forwardMessages(Request $request)
    {
        $validated = $request->validate([
            'target_conversation_ids'   => ['required', 'array', 'min:1'],
            'target_conversation_ids.*' => ['integer'],
            'message_ids'               => ['nullable', 'array'],
            'message_ids.*'             => ['string'],
            'attachments'               => ['nullable', 'array'],
            'attachments.*.file_url'    => ['required', 'string'],
            'attachments.*.file_name'   => ['nullable', 'string', 'max:255'],
            'attachments.*.file_type'   => ['nullable', 'string', 'max:100'],
            'attachments.*.file_size'   => ['nullable', 'integer', 'min:0'],
            'additional_text'           => ['nullable', 'string', 'max:2000'],
        ]);

        $authUserId = (int) auth()->id();
        $targetIds = array_values(array_unique($validated['target_conversation_ids']));

        // Verify the user is a participant in all target conversations
        $validConversationsCount = Participant::whereIn('conversation_id', $targetIds)
            ->where('user_id', $authUserId)
            ->count();

        if ($validConversationsCount !== count($targetIds)) {
            return response()->json(['message' => 'Unauthorized access to some conversations.'], 403);
        }

        // Fetch original messages ONLY from conversations the user belongs to (anti-IDOR)
        $originalMessages = collect();
        if (!empty($validated['message_ids'])) {
            $requestedMsgIds = array_values(array_unique($validated['message_ids']));
            $allowedSourceConvIds = Participant::where('user_id', $authUserId)
                ->pluck('conversation_id')
                ->map(fn ($cid) => (int) $cid)
                ->toArray();

            $originalMessages = Message::whereIn('_id', $requestedMsgIds)
                ->whereIn('conversation_id', $allowedSourceConvIds)
                ->get();

            if ($originalMessages->count() !== count($requestedMsgIds)) {
                return response()->json([
                    'message' => 'Unauthorized access to one or more source messages.',
                ], 403);
            }
        }

        $newMessagesCount = 0;
        $createdMessages = [];
        
        foreach ($targetIds as $conversationId) {
            $lastMsg = null;

            // 1. Forward original messages
            foreach ($originalMessages as $origMsg) {
                $metadata = $origMsg->metadata ?? [];
                $metadata['is_forwarded'] = true;

                $lastMsg = Message::create([
                    'conversation_id' => (int) $conversationId,
                    'sender_id'       => (int) $authUserId,
                    'content'         => $origMsg->content,
                    'type'            => $origMsg->type,
                    'is_pinned'       => false,
                    'metadata'        => $metadata,
                    'attachments'     => $origMsg->attachments,
                    'reactions'       => [],
                    'edit_count'      => 0,
                    'edit_history'    => [],
                ]);
                $newMessagesCount++;
                
                $msgWithRelations = $lastMsg->load(['sender:id,name,username,avatar']);
                $createdMessages[] = $msgWithRelations;
                broadcast(new MessageSent($msgWithRelations))->toOthers();
            }

            // 2. Forward specific attachments (if provided instead of/along with whole messages)
            if (!empty($validated['attachments'])) {
                $attachmentsData = $validated['attachments'];
                $type = str_starts_with($attachmentsData[0]['file_type'] ?? '', 'image/') ? 'image' : 'file';
                
                $metadata = null;
                if (count($attachmentsData) === 1) {
                    $metadata = [
                        'file_name' => $attachmentsData[0]['file_name'] ?? null,
                        'file_size' => $attachmentsData[0]['file_size'] ?? null,
                        'file_type' => $attachmentsData[0]['file_type'] ?? null,
                    ];
                } else {
                    $metadata = ['file_count' => count($attachmentsData)];
                }
                $metadata['is_forwarded'] = true;

                $lastMsg = Message::create([
                    'conversation_id' => (int) $conversationId,
                    'sender_id'       => (int) $authUserId,
                    'content'         => null,
                    'type'            => $type,
                    'is_pinned'       => false,
                    'metadata'        => $metadata,
                    'attachments'     => $attachmentsData,
                    'reactions'       => [],
                    'edit_count'      => 0,
                    'edit_history'    => [],
                ]);
                $newMessagesCount++;
                
                $msgWithRelations = $lastMsg->load(['sender:id,name,username,avatar']);
                $createdMessages[] = $msgWithRelations;
                broadcast(new MessageSent($msgWithRelations))->toOthers();
            }

            // 3. Send additional text if provided
            if (!empty($validated['additional_text'])) {
                $lastMsg = Message::create([
                    'conversation_id' => (int) $conversationId,
                    'sender_id'       => (int) $authUserId,
                    'content'         => $validated['additional_text'],
                    'type'            => 'text',
                    'is_pinned'       => false,
                    'metadata'        => null,
                    'attachments'     => [],
                    'reactions'       => [],
                    'edit_count'      => 0,
                    'edit_history'    => [],
                ]);
                $newMessagesCount++;
                
                $msgWithRelations = $lastMsg->load(['sender:id,name,username,avatar']);
                $createdMessages[] = $msgWithRelations;
                broadcast(new MessageSent($msgWithRelations))->toOthers();
            }

            // Update conversation last_message_id
            if ($lastMsg) {
                Conversation::where('id', $conversationId)->update([
                    'last_message_id' => $lastMsg->_id ?? $lastMsg->id,
                    'updated_at'      => now(),
                ]);
            }
        }

        return response()->json([
            'message' => 'Successfully forwarded messages.',
            'count' => $newMessagesCount,
            'messages' => $createdMessages
        ], 200);
    }

    protected function invalidateAICache(int $conversationId): void
    {
        try {
            Cache::forget("ai_summary_latest:{$conversationId}");
        } catch (\Throwable $e) {
        }
    }
}
