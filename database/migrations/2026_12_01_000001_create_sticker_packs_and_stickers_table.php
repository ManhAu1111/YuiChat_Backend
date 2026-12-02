<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sticker_packs', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 100)->unique();
            $table->string('name', 150);
            $table->string('thumbnail_url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('stickers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pack_id')->constrained('sticker_packs')->cascadeOnDelete();
            $table->string('code', 100);
            $table->string('image_url');
            $table->string('format', 20)->default('png');
            $table->json('keywords')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['pack_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stickers');
        Schema::dropIfExists('sticker_packs');
    }
};
