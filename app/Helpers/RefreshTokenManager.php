<?php

namespace App\Helpers;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Carbon\Carbon;
use App\Models\User;
use App\Models\RefreshToken;

class RefreshTokenManager
{
    /**
     * Create a new refresh token (public_id + secret).
     */
    public static function issue(User $user, Request $request): array
    {
        $publicId = (string) Str::uuid();
        $secret = Str::random(64);
        $hash = Hash::make($secret);
        $days = (int) config('sanctum.refresh_token_ttl_days', 7);

        $model = RefreshToken::create([
            'id' => (string) Str::uuid(),
            'public_id' => $publicId,
            'user_id' => $user->id,
            'secret_hash' => $hash,
            'ip_address' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 512),
            'expires_at' => now()->addDays($days),
        ]);

        return [$model, self::makeCookie(self::pack($publicId, $secret), $days)];
    }

    private static function makeCookie(string $value, int $days)
    {
        $isSecure = app()->environment('production');
        // cookie(name, value, minutes, path, domain, secure, httpOnly, raw, sameSite)
        return cookie(
            'refresh_token',
            $value,
            $days * 24 * 60,
            '/',
            null,
            $isSecure,
            true,
            false,
            'None'
        );
    }

    private static function pack(string $publicId, string $secret): string
    {
        return $publicId . '.' . $secret; // cookie value
    }

    public static function rotate(RefreshToken $old, User $user, Request $req): array
    {
        [$newModel, $cookie] = self::issue($user, $req);
        $old->update([
            'revoked' => true,
            'replaced_by_token_id' => $newModel->id
        ]);
        return [$newModel, $cookie];
    }

    public static function parseFromRequest(Request $request): ?array
    {
        $packed = $request->cookie('refresh_token');
        if (!$packed)
            return null;
        $parts = explode('.', $packed, 2);
        if (count($parts) !== 2)
            return null;
        return ['public' => $parts[0], 'secret' => $parts[1]];
    }

    public static function validate(string $publicId, string $secret): ?RefreshToken
    {
        $token = RefreshToken::where('public_id', $publicId)->first();
        if (!$token)
            return null;
        if ($token->revoked || $token->expires_at->isPast())
            return null;
        if (!Hash::check($secret, $token->secret_hash))
            return null;
        return $token;
    }


    public static function clearCookie()
    {
        return cookie()->forget('refresh_token', '/', config('session.domain'), app()->environment('production'), true, 'Strict');
    }
}
