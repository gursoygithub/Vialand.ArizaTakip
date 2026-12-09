<?php

namespace App\Support;

use App\Enums\UserStatusEnum;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Permission;
use Throwable;

/**
 * Problems of the system itself (failed backup, HR messages that could not
 * be processed) go to the active users holding PERMISSION, given on the
 * Roles screen: panel bell and e-mail.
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

        return User::permission(self::PERMISSION)->where('status', UserStatusEnum::ACTIVE)->get();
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
