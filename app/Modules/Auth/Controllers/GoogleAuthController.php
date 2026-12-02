<?php

namespace App\Modules\Auth\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class GoogleAuthController extends Controller
{
    /**
     * Xác thực token Google từ Client (Vue/Flutter) và trả về user + Sanctum token.
     */
    public function verifyGoogleToken(Request $request): JsonResponse
    {
        $request->validate([
            'token' => ['required', 'string'],
        ]);

        $googleUser = null;
        try {
            /** @var \Laravel\Socialite\Two\GoogleProvider $driver */
            $driver = Socialite::driver('google');
            $googleUser = $driver->stateless()->userFromToken($request->token);
        } catch (\Throwable $e) {
            // Thử kiểm tra id_token qua endpoint Google tokeninfo (dành cho Mobile Flutter SDK)
            try {
                $response = \Illuminate\Support\Facades\Http::timeout(6)->get('https://oauth2.googleapis.com/tokeninfo', [
                    'id_token' => $request->token,
                ]);
                if ($response->successful() && !empty($response->json('sub'))) {
                    $payload = $response->json();

                    // Xác minh email_verified bắt buộc là true
                    $isEmailVerified = filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
                    if (!$isEmailVerified) {
                        return response()->json([
                            'message' => 'Google account email is not verified.',
                        ], 401);
                    }

                    // Xác minh Audience (aud) phải khớp Client ID của YuiChat
                    $allowedClientIds = array_filter(array_map('trim', explode(',', (string) (env('GOOGLE_ALLOWED_CLIENT_IDS') ?: config('services.google.client_id')))));
                    $tokenAud = $payload['aud'] ?? null;
                    if (!empty($allowedClientIds) && (!$tokenAud || !in_array($tokenAud, $allowedClientIds, true))) {
                        return response()->json([
                            'message' => 'Invalid Google token audience.',
                        ], 401);
                    }

                    $googleUser = (object) [
                        'id' => $payload['sub'],
                        'email' => $payload['email'] ?? null,
                        'name' => $payload['name'] ?? (isset($payload['email']) ? \Illuminate\Support\Str::before($payload['email'], '@') : 'User'),
                        'avatar' => $payload['picture'] ?? null,
                    ];
                }
            } catch (\Throwable $idEx) {
                // Ignore fallback error
            }

            if (!$googleUser) {
                return response()->json([
                    'message' => 'Invalid or expired Google token.',
                ], 401);
            }
        }

        $googleId = method_exists($googleUser, 'getId') ? $googleUser->getId() : $googleUser->id;
        $googleEmail = method_exists($googleUser, 'getEmail') ? $googleUser->getEmail() : $googleUser->email;
        $googleAvatar = method_exists($googleUser, 'getAvatar') ? $googleUser->getAvatar() : ($googleUser->avatar ?? null);

        $user = User::where('google_id', $googleId)
            ->when($googleEmail, function ($query, $email) {
                $query->orWhere('email', $email);
            })
            ->first();

        if ($user) {
            $user->google_id = $googleId;
            if ($user->avatar !== $googleAvatar && $googleAvatar) {
                $user->avatar = $googleAvatar;
            }
            $user->save();
        } else {
            $user = $this->createUserFromGoogle($googleUser);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'user' => $user,
            'access_token' => $token,
            'token_type' => 'Bearer',
        ]);
    }

    /**
     * Tạo user mới từ thông tin Google. Username sinh từ email (prefix_random) để tránh trùng.
     */
    private function createUserFromGoogle($googleUser): User
    {
        $googleId = method_exists($googleUser, 'getId') ? $googleUser->getId() : $googleUser->id;
        $email = method_exists($googleUser, 'getEmail') ? $googleUser->getEmail() : $googleUser->email;
        $name = method_exists($googleUser, 'getName') ? $googleUser->getName() : ($googleUser->name ?? null);
        $avatar = method_exists($googleUser, 'getAvatar') ? $googleUser->getAvatar() : ($googleUser->avatar ?? null);

        $prefix = Str::before($email ?? 'user', '@');
        $username = $prefix . '_' . Str::lower(Str::random(6));

        while (User::where('username', $username)->exists()) {
            $username = $prefix . '_' . Str::lower(Str::random(6));
        }

        return User::create([
            'google_id' => $googleId,
            'email' => $email,
            'name' => $name ?? $prefix,
            'avatar' => $avatar,
            'username' => $username,
            'password' => null,
        ]);
    }
}
