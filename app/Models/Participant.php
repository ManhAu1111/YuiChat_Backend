<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use MongoDB\Laravel\Eloquent\HybridRelations;

class Participant extends Model
{
    use HasFactory;
    use HybridRelations;

    public const ROLE_ADMIN = 'admin';
    public const ROLE_SUB_ADMIN = 'sub_admin';
    public const ROLE_MEMBER = 'member';

    // Override getConnectionName to ensure it always uses the default SQL connection (mariadb/sqlite)
    // instead of inheriting the mongodb connection from HybridRelations when queried via Message
    public function getConnectionName()
    {
        return config('database.default');
    }

    public $timestamps = false;

    protected $fillable = [
        'conversation_id',
        'user_id',
        'role',
        'is_pinned',
        'pinned_at',
        'is_muted',
        'muted_until',
        'last_read_message_id',
        'last_delivered_message_id',
    ];

    protected function casts(): array
    {
        return [
            'is_pinned'   => 'boolean',
            'pinned_at'   => 'datetime',
            'is_muted'    => 'boolean',
            'muted_until' => 'datetime',
        ];
    }

    public function isCurrentlyMuted(): bool
    {
        if (!$this->is_muted) {
            return false;
        }
        if ($this->muted_until === null) {
            return true;
        }
        return $this->muted_until->isFuture();
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isSubAdmin(): bool
    {
        return $this->role === self::ROLE_SUB_ADMIN;
    }

    public function canManageGroup(): bool
    {
        return in_array($this->role, [self::ROLE_ADMIN, self::ROLE_SUB_ADMIN], true);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lastReadMessage()
    {
        return $this->belongsTo(Message::class, 'last_read_message_id');
    }

    public function lastDeliveredMessage()
    {
        return $this->belongsTo(Message::class, 'last_delivered_message_id');
    }
}
