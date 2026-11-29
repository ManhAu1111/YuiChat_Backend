<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

return new class extends Migration
{
    public function up(): void
    {
        try {
            Schema::connection('mongodb')->table('messages', function (Blueprint $collection) {
                $collection->index(
                    ['conversation_id' => 1, 'content' => 'text'],
                    'messages_conversation_content_text_idx'
                );
                $collection->index(
                    ['conversation_id' => 1, 'is_pinned' => -1, 'created_at' => -1],
                    'messages_conversation_pinned_idx'
                );
            });
        } catch (\Throwable $e) {
            // Bỏ qua nếu index đã tồn tại hoặc trong môi trường test không bật MongoDB index
        }
    }

    public function down(): void
    {
        try {
            Schema::connection('mongodb')->table('messages', function (Blueprint $collection) {
                $collection->dropIndex('messages_conversation_content_text_idx');
                $collection->dropIndex('messages_conversation_pinned_idx');
            });
        } catch (\Throwable $e) {
        }
    }
};
