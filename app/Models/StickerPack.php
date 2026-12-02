<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StickerPack extends Model
{
    use HasFactory;

    protected $fillable = [
        'slug',
        'name',
        'thumbnail_url',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active'  => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function stickers(): HasMany
    {
        return $this->hasMany(Sticker::class, 'pack_id')->orderBy('sort_order')->orderBy('id');
    }
}
