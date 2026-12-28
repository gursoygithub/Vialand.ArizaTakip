<?php

namespace App\Support;

use App\Enums\UserStatusEnum;
use App\Models\User;
use App\Services\AccountAccess;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Throwable;

/**
 * Problems of the system itself go to the active users holding PERMISSION,
 * given on the Roles screen: panel bell and e-mail. What stopped working
 * comes from App\Services\SystemHealth (bell, mail); single events, such as
 * HR messages that could not be processed, from send().
 */
class SystemAlerts
{
    public const PERMISSION = 'system.alerts.receive';

    /**
     * @return Collection<int, User>
     */
    public static function recipients(): Collection
    {
        if (! Permission::query()->where('name', self::PERMISSION)->exists()) {
            return collect();
        }

        return User::permission(self::PERMISSION)->where('status', UserStatusEnum::ACTIVE)->get()
            ->filter(fn (User $user): bool => app(AccountAccess::class)->mayEnter($user))
            ->values();
    }

    /**
     * @return bool whether anybody was told
     */
    public static function bell(string $title, string $body, bool $isProblem = true): bool
    {
        $recipients = self::recipients();

        if ($recipients->isEmpty()) {
            return false;
        }

        $notification = Notification::make()->title($title)->body(nl2br(e($body)));
        ($isProblem ? $notification->danger() : $notification->success())->sendToDatabase($recipients);

        return true;
    }

    /**
     * Sent at once, not queued: the queue may be what stopped.
     *
     * @param  array<string, mixed>  $data
     * @return bool whether at least one mail went out
     */
    public static function mail(string $subject, string $view, array $data): bool
    {
        $sent = false;

        foreach (self::recipients()->filter(fn (User $user): bool => filled($user->realEmail()))->unique(fn (User $user): string => $user->realEmail()) as $user) {
            try {
                Mail::send($view, [...$data, 'name' => $user->name], fn ($message) => $message->to($user->realEmail())->subject($subject));
                $sent = true;
            } catch (Throwable $exception) {
                Log::warning('Sistem uyarısı e-postası gönderilemedi.', ['error' => $exception->getMessage()]);
            }
        }

        return $sent;
    }

    /**
     * A mail failure is logged and never stops the caller.
     */
    public static function send(string $title, string $body, string $hint = ''): void
    {
        $recipients = self::recipients();

        if ($recipients->isNotEmpty()) {
            Notification::make()->danger()->title($title)->body($body)->sendToDatabase($recipients);
        }

        $text = trim($title."\n\n".$body."\n\n".$hint);

        foreach ($recipients->pluck('email')->filter()->unique() as $email) {
            try {
                Mail::raw($text, fn ($message) => $message->to($email)->subject($title));
            } catch (Throwable $exception) {
                Log::warning('Sistem uyarısı e-postası gönderilemedi.', ['error' => $exception->getMessage()]);
            }
        }
    }
}
