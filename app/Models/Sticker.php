<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Sticker extends Model
{
    use HasFactory;

    protected $fillable = [
        'pack_id',
        'code',
        'image_url',
        'format',
        'keywords',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'keywords'   => 'array',
            'sort_order' => 'integer',
        ];
    }

    public function pack(): BelongsTo
    {
        return $this->belongsTo(StickerPack::class, 'pack_id');
    }
}
