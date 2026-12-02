<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Chat\Controllers\ConversationController;
use App\Modules\Chat\Controllers\MessageController;
use App\Modules\Chat\Controllers\StickerController;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/stickers', [StickerController::class, 'index']);
    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::patch('/conversations/{id}/pin', [ConversationController::class, 'togglePin']);
    Route::patch('/conversations/{id}/mute', [ConversationController::class, 'toggleMute']);
    Route::post('/1on1', [ConversationController::class, 'getOrCreate1on1']);

    // Group Chat Routes (RBAC 3 cấp: admin, sub_admin, member)
    Route::post('/groups', [ConversationController::class, 'storeGroup']);
    Route::post('/groups/{id}/members', [ConversationController::class, 'addMembers']);
    Route::delete('/groups/{id}/members/{userId}', [ConversationController::class, 'removeMember']);
    Route::patch('/groups/{id}/members/{userId}/role', [ConversationController::class, 'updateMemberRole']);
    Route::put('/groups/{id}', [ConversationController::class, 'updateGroup']);

    // Message Routes
    Route::get('/conversations/{conversationId}/messages/search', [MessageController::class, 'search']);
    Route::get('/conversations/{conversationId}/messages', [MessageController::class, 'index']);
    Route::post('/conversations/{conversationId}/messages', [MessageController::class, 'store']);
    Route::put('/messages/{id}', [MessageController::class, 'update']);
    Route::delete('/messages/{id}', [MessageController::class, 'destroy']);
    Route::get('/messages/{id}/history', [MessageController::class, 'history']);
    Route::patch('/messages/{id}/pin', [MessageController::class, 'togglePin']);
    Route::post('/messages/{id}/react', [MessageController::class, 'react']);
    Route::post('/messages/forward', [MessageController::class, 'forwardMessages']);

    // Delivery & Read Status
    Route::post('/conversations/{conversationId}/deliver', [ConversationController::class, 'markAsDelivered']);
    Route::post('/conversations/{conversationId}/read', [ConversationController::class, 'markAsRead']);
});
