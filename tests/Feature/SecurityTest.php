<?php

namespace Tests\Feature;

use App\Events\UserMoodStatusChanged;
use App\Events\UserOnlineStatusChanged;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\Participant;
use App\Models\User;
use App\Models\UserBlock;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Message::truncate();
    }

    public function test_forward_messages_blocks_idor_from_unauthorized_source_conversation()
    {
        $victimA = User::factory()->create();
        $victimB = User::factory()->create();
        $attacker = User::factory()->create();
        $accomplice = User::factory()->create();

        // Phòng riêng tư của nạn nhân
        $victimConv = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $victimConv->id, 'user_id' => $victimA->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $victimConv->id, 'user_id' => $victimB->id, 'role' => Participant::ROLE_MEMBER]);

        $secretMsg = Message::create([
            'conversation_id' => $victimConv->id,
            'sender_id'       => $victimA->id,
            'content'         => 'Secret private message',
            'type'            => 'text',
        ]);

        // Phòng hợp lệ của kẻ tấn công
        $attackerConv = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $attackerConv->id, 'user_id' => $attacker->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $attackerConv->id, 'user_id' => $accomplice->id, 'role' => Participant::ROLE_MEMBER]);

        // Kẻ tấn công cố chuyển tiếp tin nhắn từ phòng nạn nhân sang phòng của mình -> phải bị chặn 403
        $res = $this->actingAs($attacker)->postJson('/api/messages/forward', [
            'target_conversation_ids' => [$attackerConv->id],
            'message_ids'             => [(string) $secretMsg->_id],
        ]);

        $res->assertStatus(403);
        $this->assertEquals(0, Message::where('conversation_id', $attackerConv->id)->count());

        // Chuyển tiếp tin nhắn thuộc phòng hợp lệ của chính mình -> 200 OK
        $ownMsg = Message::create([
            'conversation_id' => $attackerConv->id,
            'sender_id'       => $attacker->id,
            'content'         => 'Allowed message',
            'type'            => 'text',
        ]);

        $okRes = $this->actingAs($attacker)->postJson('/api/messages/forward', [
            'target_conversation_ids' => [$attackerConv->id],
            'message_ids'             => [(string) $ownMsg->_id],
        ]);
        $okRes->assertStatus(200);
    }

    public function test_google_id_token_rejects_mismatched_audience_and_unverified_email()
    {
        config(['services.google.client_id' => 'expected-yuichat-client-id']);

        // 1. Sai audience (aud) -> 401
        Http::fake([
            'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
                'sub'            => 'google-sub-1',
                'email'          => 'alice@example.com',
                'email_verified' => 'true',
                'aud'            => 'other-app-client-id',
                'name'           => 'Alice',
            ], 200),
        ]);

        $this->postJson('/api/auth/google', ['token' => 'fake-id-token-wrong-aud'])
             ->assertStatus(401)
             ->assertJsonMissingPath('error');

        // 2. Email chưa xác minh -> 401
        Http::fake([
            'https://oauth2.googleapis.com/tokeninfo*' => Http::response([
                'sub'            => 'google-sub-2',
                'email'          => 'bob@example.com',
                'email_verified' => 'false',
                'aud'            => 'expected-yuichat-client-id',
                'name'           => 'Bob',
            ], 200),
        ]);

        $this->postJson('/api/auth/google', ['token' => 'fake-id-token-unverified'])
             ->assertStatus(401);
    }

    public function test_otp_is_invalidated_after_5_failed_attempts()
    {
        $this->withoutMiddleware(ThrottleRequests::class);

        $email = 'otp-test@example.com';
        Cache::put("otp_register_{$email}", '123456', now()->addMinutes(10));

        // 5 lần nhập sai liên tiếp
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/verify-otp', [
                'email' => $email,
                'otp'   => '000000',
            ])->assertStatus(422);
        }

        // Sau 5 lần sai, OTP đã bị hủy — nhập đúng mã cũ cũng không còn hiệu lực
        $this->postJson('/api/verify-otp', [
            'email' => $email,
            'otp'   => '123456',
        ])->assertStatus(422);
    }

    public function test_forgot_password_does_not_leak_user_existence()
    {
        Mail::fake();

        $res = $this->postJson('/api/forgot-password/send-otp', [
            'email' => 'nonexistent-user@example.com',
        ]);

        $res->assertStatus(200);
        Mail::assertNothingSent();
    }

    public function test_reset_password_revokes_all_previous_sanctum_tokens()
    {
        $user = User::factory()->create(['email' => 'reset@example.com']);
        $user->createToken('device-1');
        $user->createToken('device-2');
        $this->assertCount(2, $user->tokens);

        Cache::put('otp_forgot_verified_reset@example.com', true, now()->addMinutes(15));

        $this->postJson('/api/forgot-password/reset', [
            'email'                 => 'reset@example.com',
            'password'              => 'newsecret123',
            'password_confirmation' => 'newsecret123',
        ])->assertStatus(200);

        $this->assertCount(0, $user->fresh()->tokens);
    }

    public function test_user_show_hides_email_for_other_users_but_shows_for_self()
    {
        $userA = User::factory()->create(['email' => 'a@example.com']);
        $userB = User::factory()->create(['email' => 'b@example.com']);

        // Xem hồ sơ người khác -> không lộ email
        $otherRes = $this->actingAs($userA)->getJson("/api/users/{$userB->id}");
        $otherRes->assertStatus(200)
                 ->assertJsonMissingPath('email');

        // Xem hồ sơ chính mình -> có email
        $selfRes = $this->actingAs($userA)->getJson("/api/users/{$userA->id}");
        $selfRes->assertStatus(200)
                ->assertJsonFragment(['email' => 'a@example.com']);
    }

    public function test_blocked_users_cannot_create_1on1_send_message_or_send_friend_request()
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();

        $conv = Conversation::create(['is_group' => false]);
        Participant::create(['conversation_id' => $conv->id, 'user_id' => $userA->id, 'role' => Participant::ROLE_MEMBER]);
        Participant::create(['conversation_id' => $conv->id, 'user_id' => $userB->id, 'role' => Participant::ROLE_MEMBER]);

        UserBlock::create([
            'blocker_id' => $userA->id,
            'blocked_id' => $userB->id,
            'created_at' => now(),
        ]);

        $this->actingAs($userB)->postJson('/api/1on1', ['target_user_id' => $userA->id])
             ->assertStatus(403);

        $this->actingAs($userB)->postJson("/api/conversations/{$conv->id}/messages", ['content' => 'Hello'])
             ->assertStatus(403);

        $this->actingAs($userB)->postJson('/api/friendships/request', ['friend_id' => $userA->id])
             ->assertStatus(400);
    }

    public function test_user_status_events_broadcast_on_private_channel()
    {
        $onlineEvent = new UserOnlineStatusChanged(1, true, now());
        $moodEvent = new UserMoodStatusChanged(1, ['content' => 'Happy']);

        $this->assertInstanceOf(PrivateChannel::class, $onlineEvent->broadcastOn()[0]);
        $this->assertEquals('private-user-status', $onlineEvent->broadcastOn()[0]->name);

        $this->assertInstanceOf(PrivateChannel::class, $moodEvent->broadcastOn()[0]);
        $this->assertEquals('private-user-status', $moodEvent->broadcastOn()[0]->name);
    }

    public function test_auth_login_is_rate_limited()
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/login', [
                'email'    => 'nobody@example.com',
                'password' => 'wrongpass',
            ])->assertStatus(422);
        }

        // Request thứ 11 trong 1 phút phải bị chặn 429 Too Many Requests
        $this->postJson('/api/login', [
            'email'    => 'nobody@example.com',
            'password' => 'wrongpass',
        ])->assertStatus(429);
    }
}
