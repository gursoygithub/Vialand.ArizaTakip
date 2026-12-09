<?php

namespace App\Support;

use App\Enums\UserStatusEnum;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Throwable;

/**
 * The active system administrators (super_admin), who hear about problems
 * of the system itself: panel bell and e-mail.
 */
class Administrators
{
    /**
     * @return Collection<int, User>
     */
    public static function active(): Collection
    {
        if (! Role::query()->where('name', 'super_admin')->exists()) {
            return collect();
        }

        return User::role('super_admin')->where('status', UserStatusEnum::ACTIVE)->get();
    }

    /**
     * A mail failure is logged and never stops the caller.
     */
    public static function alert(string $title, string $body, string $hint = ''): void
    {
        $admins = self::active();

        if ($admins->isNotEmpty()) {
            Notification::make()->danger()->title($title)->body($body)->sendToDatabase($admins);
        }

        $text = trim($title."\n\n".$body."\n\n".$hint);

        foreach ($admins->pluck('email')->filter()->unique() as $email) {
            try {
                Mail::raw($text, fn ($message) => $message->to($email)->subject($title));
            } catch (Throwable $exception) {
                Log::warning('Sistem yöneticisi bildirimi e-postası gönderilemedi.', ['error' => $exception->getMessage()]);
            }
        }
    }
}
