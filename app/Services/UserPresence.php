<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * When somebody last signed in and was last here. One small write per person
 * per minute at most; only the latest moment is kept, never a history.
 * Written past the model, so neither updated_at nor the change history moves.
 */
class UserPresence
{
    public const PANEL = 'panel';

    public const MOBILE = 'mobile';

    /** Requests within this many seconds of the last write are not written. */
    private const WRITE_EVERY = 60;

    /**
     * Online this long after the last request. An open tab asks for new
     * notifications every few seconds, so it stays online; a closed one drops.
     */
    public const ONLINE_SECONDS = 180;

    public function seen(User $user, string $via): void
    {
        $now = Carbon::now();

        if ($user->isOnline() && $user->last_seen_via === $via && $user->last_seen_at?->gt($now->copy()->subSeconds(self::WRITE_EVERY))) {
            return;
        }

        $this->write($user, [
            'last_seen_at' => $now,
            'last_seen_via' => $via,
            'online_until' => $now->copy()->addSeconds(self::ONLINE_SECONDS),
        ]);

        if ($via === self::PANEL) {
            SystemHealth::runIfSchedulerStopped();
        }
    }

    public function signedIn(User $user): void
    {
        $this->write($user, ['last_login_at' => Carbon::now()]);
        $this->seen($user, self::PANEL);
    }

    public function signedOut(User $user): void
    {
        $this->write($user, ['online_until' => null]);
    }

    /**
     * Never stands in the way of the page itself.
     *
     * @param  array<string, mixed>  $values
     */
    private function write(User $user, array $values): void
    {
        rescue(function () use ($user, $values): void {
            User::withoutGlobalScopes()->whereKey($user->getKey())->toBase()->update($values);
            $user->forceFill($values)->syncOriginalAttributes(array_keys($values));
        });
    }
}
