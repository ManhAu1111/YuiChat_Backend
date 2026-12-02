<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Participant;
use App\Events\MessageSent;
use App\Events\MessageUpdated;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class MessageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Truncate MongoDB collections used in tests since RefreshDatabase only resets SQL
        Message::truncate();
    }

    public function test_user_can_fetch_messages()
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        $conversation = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user1->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user2->id, 'role' => Participant::ROLE_MEMBER]);

        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $user2->id,
            'content' => 'Hello there',
            'type' => 'text',
            'attachments' => []
        ]);

        $response = $this->actingAs($user1)->getJson("/api/conversations/{$conversation->id}/messages");

        $response->assertStatus(200)
                 ->assertJsonStructure([
                     'data' => [
                         '*' => ['id', 'content', 'sender', 'attachments']
                     ]
                 ])
                 ->assertJsonFragment(['content' => 'Hello there']);
    }

    public function test_user_cannot_fetch_messages_of_unauthorized_conversation()
    {
        $user = User::factory()->create();
        
        $conversation = Conversation::create(['is_group' => false]);
        // Participant is NOT $user

        $response = $this->actingAs($user)->getJson("/api/conversations/{$conversation->id}/messages");

        $response->assertStatus(403);
    }

    public function test_user_can_send_text_message()
    {
        Event::fake([MessageSent::class]);

        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        $conversation = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user1->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user2->id, 'role' => Participant::ROLE_MEMBER]);

        $response = $this->actingAs($user1)->postJson("/api/conversations/{$conversation->id}/messages", [
            'content' => 'This is a test message'
        ]);

        $response->assertStatus(201)
                 ->assertJsonFragment(['content' => 'This is a test message']);

        $this->assertDatabaseHas('messages', [
            'conversation_id' => $conversation->id,
            'sender_id' => $user1->id,
            'content' => 'This is a test message'
        ], 'mongodb');

        Event::assertDispatched(MessageSent::class);
    }

    public function test_user_can_send_message_with_attachments()
    {
        Event::fake([MessageSent::class]);

        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        $conversation = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user1->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user2->id, 'role' => Participant::ROLE_MEMBER]);

        $response = $this->actingAs($user1)->postJson("/api/conversations/{$conversation->id}/messages", [
            'content' => 'Look at this photo',
            'attachments' => [
                [
                    'file_url' => 'http://example.com/photo.jpg',
                    'file_name' => 'photo.jpg',
                    'file_type' => 'image/jpeg',
                    'file_size' => 1024
                ]
            ]
        ]);

        $response->assertStatus(201);

        $messageId = $response->json('message._id') ?? $response->json('_id') ?? $response->json('id');
        
        $message = Message::find($messageId);
        $this->assertNotNull($message, "Message not found in MongoDB");
        $this->assertIsArray($message->attachments);
        $this->assertCount(1, $message->attachments);
        $this->assertEquals('http://example.com/photo.jpg', $message->attachments[0]['file_url']);
    }

    public function test_user_cannot_send_empty_message()
    {
        $user1 = User::factory()->create();
        
        $conversation = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user1->id, 'role' => Participant::ROLE_MEMBER]);

        $response = $this->actingAs($user1)->postJson("/api/conversations/{$conversation->id}/messages", [
            'content' => ''
        ]);

        $response->assertStatus(422);
    }

    public function test_user_can_edit_own_message_and_all_members_can_view_edit_history()
    {
        Event::fake([MessageUpdated::class]);

        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        $conversation = Conversation::create(['is_group' => true, 'name' => 'Group']);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user1->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user2->id, 'role' => Participant::ROLE_MEMBER]);

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $user1->id,
            'content'         => 'Version 1',
            'type'            => 'text',
        ]);

        // Edit version 1 -> version 2
        $res1 = $this->actingAs($user1)->putJson("/api/messages/{$message->_id}", [
            'content' => 'Version 2'
        ]);
        $res1->assertStatus(200);

        // Edit version 2 -> version 3
        $res2 = $this->actingAs($user1)->putJson("/api/messages/{$message->_id}", [
            'content' => 'Version 3'
        ]);
        $res2->assertStatus(200);

        $freshMsg = Message::find($message->_id);
        $this->assertEquals('Version 3', $freshMsg->content);
        $this->assertEquals(2, $freshMsg->edit_count);
        $this->assertCount(2, $freshMsg->edit_history);
        $this->assertEquals('Version 1', $freshMsg->edit_history[0]['old_content']);
        $this->assertEquals('Version 2', $freshMsg->edit_history[1]['old_content']);

        // User2 (another member) views history -> 200 OK
        $historyRes = $this->actingAs($user2)->getJson("/api/messages/{$message->_id}/history");
        $historyRes->assertStatus(200)
                   ->assertJsonFragment(['edit_count' => 2, 'current_content' => 'Version 3']);
    }

    public function test_recalled_message_hides_content_in_list_and_enforces_3_tier_audit_permissions()
    {
        Event::fake([MessageUpdated::class]);

        $admin = User::factory()->create();
        $subAdmin = User::factory()->create();
        $member1 = User::factory()->create();
        $member2 = User::factory()->create();

        $conversation = Conversation::create(['is_group' => true, 'name' => 'Audit Group']);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $admin->id, 'role' => Participant::ROLE_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $subAdmin->id, 'role' => Participant::ROLE_SUB_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $member1->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $member2->id, 'role' => Participant::ROLE_MEMBER]);

        // Member1 sends a message
        $memberMsg = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $member1->id,
            'content'         => 'Sensitive member info',
            'type'            => 'text',
        ]);

        // Member1 recalls own message
        $recallRes = $this->actingAs($member1)->deleteJson("/api/messages/{$memberMsg->_id}");
        $recallRes->assertStatus(200);

        // In messages list, content is masked and is_recalled = true
        $listRes = $this->actingAs($member2)->getJson("/api/conversations/{$conversation->id}/messages");
        $listRes->assertStatus(200);
        $retrieved = collect($listRes->json('data'))->firstWhere('id', (string) $memberMsg->_id);
        $this->assertTrue($retrieved['is_recalled']);
        $this->assertNull($retrieved['content']);

        // 1. Regular Member2 attempts to inspect recalled message -> 403 Forbidden
        $this->actingAs($member2)->getJson("/api/messages/{$memberMsg->_id}/history")
             ->assertStatus(403);

        // 2. SubAdmin inspects Member1's recalled message -> 200 OK & sees original content
        $subAdminRes = $this->actingAs($subAdmin)->getJson("/api/messages/{$memberMsg->_id}/history");
        $subAdminRes->assertStatus(200)
                    ->assertJsonFragment([
                        'is_recalled'      => true,
                        'original_content' => 'Sensitive member info',
                    ]);

        // Admin sends a message and recalls it
        $adminMsg = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $admin->id,
            'content'         => 'Top secret admin plan',
            'type'            => 'text',
        ]);
        $this->actingAs($admin)->deleteJson("/api/messages/{$adminMsg->_id}")->assertStatus(200);

        // 3. SubAdmin attempts to inspect Admin's recalled message -> 403 Forbidden
        $this->actingAs($subAdmin)->getJson("/api/messages/{$adminMsg->_id}/history")
             ->assertStatus(403);

        // 4. Admin inspects own and all recalled messages -> 200 OK
        $adminRes = $this->actingAs($admin)->getJson("/api/messages/{$adminMsg->_id}/history");
        $adminRes->assertStatus(200)
                 ->assertJsonFragment([
                     'is_recalled'      => true,
                     'original_content' => 'Top secret admin plan',
                 ]);
    }

    public function test_admin_and_sub_admin_can_pin_message_while_member_cannot_in_group()
    {
        $admin = User::factory()->create();
        $subAdmin = User::factory()->create();
        $member = User::factory()->create();

        $conversation = Conversation::create(['is_group' => true, 'name' => 'Pin Group']);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $admin->id, 'role' => Participant::ROLE_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $subAdmin->id, 'role' => Participant::ROLE_SUB_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $member->id, 'role' => Participant::ROLE_MEMBER]);

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $member->id,
            'content'         => 'Important notice',
            'type'            => 'text',
        ]);

        // Member attempts to pin -> 403 Forbidden
        $this->actingAs($member)->patchJson("/api/messages/{$message->_id}/pin", ['is_pinned' => true])
             ->assertStatus(403);

        // SubAdmin pins -> 200 OK
        $this->actingAs($subAdmin)->patchJson("/api/messages/{$message->_id}/pin", ['is_pinned' => true])
             ->assertStatus(200)
             ->assertJsonFragment(['is_pinned' => true]);

        // Admin unpins -> 200 OK
        $this->actingAs($admin)->patchJson("/api/messages/{$message->_id}/pin", ['is_pinned' => false])
             ->assertStatus(200)
             ->assertJsonFragment(['is_pinned' => false]);
    }

    public function test_user_can_search_messages_by_keyword_in_conversation()
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        $conversation = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user1->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user2->id, 'role' => Participant::ROLE_MEMBER]);

        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $user2->id,
            'content'         => 'Hôm nay trời đẹp quá',
            'type'            => 'text',
        ]);

        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $user1->id,
            'content'         => 'Đúng rồi, đi ăn trưa nhé',
            'type'            => 'text',
        ]);

        $response = $this->actingAs($user1)->getJson("/api/conversations/{$conversation->id}/messages/search?q=trưa");

        $response->assertStatus(200)
                 ->assertJsonFragment(['count' => 1])
                 ->assertJsonFragment(['content' => 'Đúng rồi, đi ăn trưa nhé']);
    }

    public function test_user_can_react_change_and_remove_reaction_on_message()
    {
        Event::fake([MessageUpdated::class]);

        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $outsider = User::factory()->create();

        $conversation = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user1->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user2->id, 'role' => Participant::ROLE_MEMBER]);

        $message = Message::create([
            'conversation_id' => $conversation->id,
            'sender_id'       => $user1->id,
            'content'         => 'Hello reaction',
            'type'            => 'text',
            'reactions'       => [],
        ]);

        // Outsider cannot react -> 403
        $this->actingAs($outsider)->postJson("/api/messages/{$message->_id}/react", ['emoji' => '❤️'])
             ->assertStatus(403);

        // User2 reacts with ❤️ -> added
        $res1 = $this->actingAs($user2)->postJson("/api/messages/{$message->_id}/react", ['emoji' => '❤️']);
        $res1->assertStatus(200);
        $this->assertCount(1, $res1->json('reactions'));
        $this->assertEquals('❤️', $res1->json('reactions.0.emoji'));

        // User2 changes reaction to 😂 -> updated in-place
        $res2 = $this->actingAs($user2)->postJson("/api/messages/{$message->_id}/react", ['emoji' => '😂']);
        $res2->assertStatus(200);
        $this->assertCount(1, $res2->json('reactions'));
        $this->assertEquals('😂', $res2->json('reactions.0.emoji'));

        // User2 clicks 😂 again -> removed
        $res3 = $this->actingAs($user2)->postJson("/api/messages/{$message->_id}/react", ['emoji' => '😂']);
        $res3->assertStatus(200);
        $this->assertCount(0, $res3->json('reactions'));

        // Recalled message cannot be reacted to -> 422
        $message->delete();
        $this->actingAs($user2)->postJson("/api/messages/{$message->_id}/react", ['emoji' => '👍'])
             ->assertStatus(422);
    }
}
