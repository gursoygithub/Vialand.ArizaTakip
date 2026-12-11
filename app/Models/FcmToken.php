<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per (user, browser/device) FCM registration. token is the
 * actual FCM device token; token_hash is a sha256 of it used as the
 * uniqueness key (MySQL can't index full-length tokens directly under
 * the default 191/255-byte limit).
 *
 * is_active is flipped to false by FcmService when a send fails with a
 * permanent error (token expired/invalid). Inactive rows are skipped
 * by sendToUser; users replacing their device get a fresh row via
 * upsertForUser.
 */
class FcmToken extends Model
{
    use HasFactory;

    /**
     * The panel in a browser.
     */
    public const WEB = 'web';

    /**
     * The mobile app; another Firebase project.
     */
    public const MOBILE = 'mobile';

    /**
     * A phone registers on every launch: silence this long means the
     * device is no longer used.
     */
    public const UNUSED_DAYS = 60;

    protected $fillable = [
        'user_id',
        'token',
        'token_hash',
        'is_active',
        'channel',
        'platform',
    ];

    protected $casts = [
        'is_active' => 'boolean',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Idempotent register with exclusive token ownership.
     *
     * Firebase returns the same FCM token for a given browser regardless
     * of which user is logged in — so a single token can end up with rows
     * under multiple user_ids when several users log in on the same
     * browser. When that happened, FcmService::sendToUser would deliver
     * notifications meant for user A to the browser that's now user B's
     * session.
     *
     * Each call to this method enforces "this token belongs to exactly
     * one user right now" by deactivating the same token (matched by
     * sha256 hash) under every OTHER user_id before upserting the row
     * for the caller. Old rows stick around — useful for audit — but
     * is_active=false stops sendToUser from picking them up.
     */
    public static function upsertForUser(int $userId, string $token, string $channel = self::WEB, ?string $platform = null): self
    {
        $hash = hash('sha256', $token);

        // Token-takeover: deactivate this token for any other user_id.
        self::query()
            ->where('token_hash', $hash)
            ->where('user_id', '!=', $userId)
            ->update(['is_active' => false]);

        $row = self::updateOrCreate(
            ['user_id' => $userId, 'token_hash' => $hash],
            ['token' => $token, 'is_active' => true, 'channel' => $channel, ...($platform !== null ? ['platform' => $platform] : [])],
        );

        // Seen again: an unchanged row must still count as used.
        $row->touch();

        return $row;
    }

    /**
     * Not a Firebase token at all (Expo's own push token).
     */
    public static function isForeign(string $token): bool
    {
        return str_starts_with($token, 'ExponentPushToken') || str_starts_with($token, 'ExpoPushToken');
    }

    /**
     * Switches off phones that have not registered for a long time.
     */
    public static function retireUnused(): int
    {
        return self::query()
            ->where('channel', self::MOBILE)
            ->where('is_active', true)
            ->where('updated_at', '<', now()->subDays(self::UNUSED_DAYS))
            ->update(['is_active' => false]);
    }
}
