<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Conversation;
use App\Models\Participant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ConversationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_get_conversations()
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        $conversation = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user1->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user2->id, 'role' => Participant::ROLE_MEMBER]);

        $response = $this->actingAs($user1)->getJson('/api/conversations');

        $response->assertStatus(200)
                 ->assertJsonCount(1)
                 ->assertJsonFragment(['id' => $conversation->id]);
    }

    public function test_user_can_create_1on1_conversation()
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();

        $response = $this->actingAs($user1)->postJson('/api/1on1', [
            'target_user_id' => $user2->id
        ]);

        $response->assertStatus(200)
                 ->assertJsonStructure(['id', 'is_group']);

        $this->assertDatabaseHas('conversations', [
            'is_group' => false
        ]);

        $this->assertDatabaseHas('participants', [
            'user_id' => $user1->id,
            'role' => Participant::ROLE_MEMBER
        ]);

        $this->assertDatabaseHas('participants', [
            'user_id' => $user2->id,
            'role' => Participant::ROLE_MEMBER
        ]);
    }

    public function test_user_can_create_group_conversation()
    {
        $user1 = User::factory()->create();
        $user2 = User::factory()->create();
        $user3 = User::factory()->create();

        $response = $this->actingAs($user1)->postJson('/api/groups', [
            'name' => 'Test Group',
            'user_ids' => [$user1->id, $user2->id, $user3->id]
        ]);

        $response->assertStatus(200)
                 ->assertJsonFragment(['name' => 'Test Group', 'is_group' => true]);

        $conversationId = $response->json('id');

        $this->assertDatabaseHas('participants', [
            'conversation_id' => $conversationId,
            'user_id' => $user1->id,
            'role' => Participant::ROLE_ADMIN
        ]);

        $this->assertDatabaseHas('participants', [
            'conversation_id' => $conversationId,
            'user_id' => $user2->id,
            'role' => Participant::ROLE_MEMBER
        ]);
    }

    public function test_admin_can_add_members_to_group()
    {
        $admin = User::factory()->create();
        $user1 = User::factory()->create();
        $newUser = User::factory()->create();

        $conversation = Conversation::create(['is_group' => true, 'name' => 'Group']);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $admin->id, 'role' => Participant::ROLE_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $user1->id, 'role' => Participant::ROLE_MEMBER]);

        $response = $this->actingAs($admin)->postJson("/api/groups/{$conversation->id}/members", [
            'user_ids' => [$newUser->id]
        ]);

        $response->assertStatus(200);

        $this->assertDatabaseHas('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $newUser->id,
            'role' => Participant::ROLE_MEMBER
        ]);
    }

    public function test_non_admin_cannot_add_members()
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();
        $newUser = User::factory()->create();

        $conversation = Conversation::create(['is_group' => true, 'name' => 'Group']);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $admin->id, 'role' => Participant::ROLE_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $member->id, 'role' => Participant::ROLE_MEMBER]);

        $response = $this->actingAs($member)->postJson("/api/groups/{$conversation->id}/members", [
            'user_ids' => [$newUser->id]
        ]);

        $response->assertStatus(403);
    }

    public function test_admin_can_remove_member()
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();

        $conversation = Conversation::create(['is_group' => true, 'name' => 'Group']);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $admin->id, 'role' => Participant::ROLE_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $member->id, 'role' => Participant::ROLE_MEMBER]);

        $response = $this->actingAs($admin)->deleteJson("/api/groups/{$conversation->id}/members/{$member->id}");

        $response->assertStatus(200);

        $this->assertDatabaseMissing('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $member->id
        ]);
    }

    public function test_member_can_leave_group()
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();

        $conversation = Conversation::create(['is_group' => true, 'name' => 'Group']);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $admin->id, 'role' => Participant::ROLE_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $member->id, 'role' => Participant::ROLE_MEMBER]);

        $response = $this->actingAs($member)->deleteJson("/api/groups/{$conversation->id}/members/{$member->id}");

        $response->assertStatus(200);

        $this->assertDatabaseMissing('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $member->id
        ]);
    }

    public function test_admin_can_promote_and_demote_sub_admin()
    {
        $admin = User::factory()->create();
        $member = User::factory()->create();

        $conversation = Conversation::create(['is_group' => true, 'name' => 'Role Group']);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $admin->id, 'role' => Participant::ROLE_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $member->id, 'role' => Participant::ROLE_MEMBER]);

        // Promote to sub_admin
        $response = $this->actingAs($admin)->patchJson("/api/groups/{$conversation->id}/members/{$member->id}/role", [
            'role' => Participant::ROLE_SUB_ADMIN
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $member->id,
            'role' => Participant::ROLE_SUB_ADMIN
        ]);

        // Demote back to member
        $response = $this->actingAs($admin)->patchJson("/api/groups/{$conversation->id}/members/{$member->id}/role", [
            'role' => Participant::ROLE_MEMBER
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $member->id,
            'role' => Participant::ROLE_MEMBER
        ]);
    }

    public function test_sub_admin_can_add_and_remove_regular_member_but_cannot_remove_admin_or_sub_admin()
    {
        $admin = User::factory()->create();
        $subAdmin1 = User::factory()->create();
        $subAdmin2 = User::factory()->create();
        $member = User::factory()->create();
        $newMember = User::factory()->create();

        $conversation = Conversation::create(['is_group' => true, 'name' => 'SubAdmin Test Group']);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $admin->id, 'role' => Participant::ROLE_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $subAdmin1->id, 'role' => Participant::ROLE_SUB_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $subAdmin2->id, 'role' => Participant::ROLE_SUB_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $member->id, 'role' => Participant::ROLE_MEMBER]);

        // SubAdmin1 adds newMember -> Success
        $addResponse = $this->actingAs($subAdmin1)->postJson("/api/groups/{$conversation->id}/members", [
            'user_ids' => [$newMember->id]
        ]);
        $addResponse->assertStatus(200);
        $this->assertDatabaseHas('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $newMember->id,
            'role' => Participant::ROLE_MEMBER
        ]);

        // SubAdmin1 removes regular member -> Success
        $removeMemberResponse = $this->actingAs($subAdmin1)->deleteJson("/api/groups/{$conversation->id}/members/{$member->id}");
        $removeMemberResponse->assertStatus(200);
        $this->assertDatabaseMissing('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $member->id
        ]);

        // SubAdmin1 attempts to remove Admin -> 403 Forbidden
        $removeAdminResponse = $this->actingAs($subAdmin1)->deleteJson("/api/groups/{$conversation->id}/members/{$admin->id}");
        $removeAdminResponse->assertStatus(403);
        $this->assertDatabaseHas('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $admin->id
        ]);

        // SubAdmin1 attempts to remove SubAdmin2 -> 403 Forbidden
        $removeSubResponse = $this->actingAs($subAdmin1)->deleteJson("/api/groups/{$conversation->id}/members/{$subAdmin2->id}");
        $removeSubResponse->assertStatus(403);
        $this->assertDatabaseHas('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $subAdmin2->id
        ]);
    }

    public function test_sub_admin_inherits_admin_role_when_admin_leaves_group()
    {
        $admin = User::factory()->create();
        $subAdmin = User::factory()->create();
        $member = User::factory()->create();

        $conversation = Conversation::create(['is_group' => true, 'name' => 'Inherit Group']);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $admin->id, 'role' => Participant::ROLE_ADMIN]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $member->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conversation->id, 'user_id' => $subAdmin->id, 'role' => Participant::ROLE_SUB_ADMIN]);

        // Admin leaves group
        $response = $this->actingAs($admin)->deleteJson("/api/groups/{$conversation->id}/members/{$admin->id}");
        $response->assertStatus(200);

        // SubAdmin must be promoted to Admin (not member)
        $this->assertDatabaseHas('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $subAdmin->id,
            'role' => Participant::ROLE_ADMIN
        ]);
        $this->assertDatabaseHas('participants', [
            'conversation_id' => $conversation->id,
            'user_id' => $member->id,
            'role' => Participant::ROLE_MEMBER
        ]);
    }

    public function test_user_can_pin_up_to_5_conversations_and_6th_fails()
    {
        $user = User::factory()->create();
        $conversations = [];

        for ($i = 0; $i < 6; $i++) {
            $other = User::factory()->create();
            $conv = Conversation::create(['is_group' => false]);
            Participant::create(['conversation_id' => $conv->id, 'user_id' => $user->id, 'role' => Participant::ROLE_MEMBER]);
            Participant::create(['conversation_id' => $conv->id, 'user_id' => $other->id, 'role' => Participant::ROLE_MEMBER]);
            $conversations[] = $conv;
        }

        // Pin 5 conversations -> all succeed
        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($user)
                 ->patchJson("/api/conversations/{$conversations[$i]->id}/pin", ['is_pinned' => true])
                 ->assertStatus(200)
                 ->assertJsonFragment(['is_pinned' => true, 'pinned_count' => $i + 1]);
        }

        // Pin 6th conversation -> 422
        $this->actingAs($user)
             ->patchJson("/api/conversations/{$conversations[5]->id}/pin", ['is_pinned' => true])
             ->assertStatus(422);

        // Unpin 1st conversation -> succeeds, now 6th can be pinned
        $this->actingAs($user)
             ->patchJson("/api/conversations/{$conversations[0]->id}/pin", ['is_pinned' => false])
             ->assertStatus(200)
             ->assertJsonFragment(['is_pinned' => false, 'pinned_count' => 4]);

        $this->actingAs($user)
             ->patchJson("/api/conversations/{$conversations[5]->id}/pin", ['is_pinned' => true])
             ->assertStatus(200)
             ->assertJsonFragment(['is_pinned' => true, 'pinned_count' => 5]);
    }

    public function test_user_can_mute_and_unmute_conversation()
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $conv = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $conv->id, 'user_id' => $user->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conv->id, 'user_id' => $other->id, 'role' => Participant::ROLE_MEMBER]);

        // Mute for 15 minutes
        $res1 = $this->actingAs($user)
                     ->patchJson("/api/conversations/{$conv->id}/mute", ['mute' => true, 'duration_minutes' => 15]);
        $res1->assertStatus(200)->assertJsonFragment(['is_muted' => true]);
        $this->assertNotNull($res1->json('muted_until'));

        // Unmute
        $res2 = $this->actingAs($user)
                     ->patchJson("/api/conversations/{$conv->id}/mute", ['mute' => false]);
        $res2->assertStatus(200)->assertJsonFragment(['is_muted' => false, 'muted_until' => null]);

        // Mute forever
        $res3 = $this->actingAs($user)
                     ->patchJson("/api/conversations/{$conv->id}/mute", ['mute' => true, 'forever' => true]);
        $res3->assertStatus(200)->assertJsonFragment(['is_muted' => true, 'muted_until' => null]);
    }
}
