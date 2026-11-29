<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use MongoDB\Laravel\Eloquent\Model;
use MongoDB\Laravel\Eloquent\SoftDeletes as MongoSoftDeletes;

class Message extends Model
{
    use HasFactory;
    use MongoSoftDeletes;

    protected $connection = 'mongodb';
    protected $collection = 'messages';

    protected $fillable = [
        'conversation_id',
        'sender_id',
        'parent_id',
        'type',
        'content',
        'is_pinned',
        'metadata',
        'attachments',
        'reactions',
        'edit_count',
        'edit_history',
        'deleted_by',
    ];

    protected function casts(): array
    {
        return [
            'is_pinned'    => 'boolean',
            'edit_count'   => 'integer',
            'metadata'     => 'array',
            'attachments'  => 'array',
            'reactions'    => 'array',
            'edit_history' => 'array',
        ];
    }

    /**
     * Lấy nội dung gốc phục vụ kiểm toán (kể cả khi đã thu hồi).
     */
    public function getOriginalContentForAudit(): ?string
    {
        return $this->getAttributeFromArray('content');
    }

    /**
     * Khi serialize ra JSON cho danh sách tin nhắn thông thường:
     * Nếu tin nhắn đã bị thu hồi (deleted_at != null), ẩn content và attachments
     * để member không đọc được nội dung gốc, đồng thời gắn cờ is_recalled = true.
     */
    public function toArray(): array
    {
        $array = parent::toArray();
        $isRecalled = !empty($this->deleted_at);
        $array['is_recalled'] = $isRecalled;
        $array['is_pinned'] = (bool) ($this->is_pinned ?? false);
        $array['edit_count'] = (int) ($this->edit_count ?? 0);

        if ($isRecalled) {
            $array['content'] = null;
            $array['attachments'] = [];
            $array['edit_history'] = [];
        }

        return $array;
    }

    public function conversation()
    {
        return $this->belongsTo(Conversation::class, 'conversation_id');
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sender_id');
    }

    public function parent()
    {
        return $this->belongsTo(Message::class, 'parent_id');
    }

    public function replies()
    {
        return $this->hasMany(Message::class, 'parent_id');
    }
}
