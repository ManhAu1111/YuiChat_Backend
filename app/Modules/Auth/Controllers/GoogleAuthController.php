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
                    'error' => $e->getMessage(),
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
