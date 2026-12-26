<?php

namespace App\Services;

use App\Enums\ActiveStatusEnum;
use App\Jobs\SendPush;
use App\Models\Employee;
use App\Models\FcmToken;
use App\Models\User;
use App\Support\MobilePush;
use App\Support\SystemAlerts;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Firebase\Exception\Messaging\ApiConnectionFailed;
use Kreait\Firebase\Exception\Messaging\AuthenticationError;
use Kreait\Firebase\Exception\Messaging\InvalidArgument;
use Kreait\Firebase\Exception\Messaging\InvalidMessage;
use Kreait\Firebase\Exception\Messaging\NotFound;
use Kreait\Firebase\Exception\Messaging\QuotaExceeded;
use Kreait\Firebase\Exception\Messaging\ServerError;
use Kreait\Firebase\Exception\Messaging\ServerUnavailable;
use Kreait\Firebase\Factory;
use Kreait\Firebase\Messaging\CloudMessage;
use Throwable;

/**
 * Push notifications through Firebase. Browsers (panel) and phones (the
 * mobile app) are separate Firebase projects with their own service
 * account file (services.firebase); without the file nothing is sent.
 *
 * With services.gys_push.enabled the push is handed to GYS's Notification
 * service over Kafka instead (GysPushPublisher); no key file is needed.
 *
 * With services.firebase.push_only_to set (test sites), phone pushes meant
 * for anybody go to the people named there instead, like mail.always_to.
 */
class FcmService
{
    /**
     * @var array<string, Messaging|null>
     */
    private array $clients = [];

    public function sendToUser(User $user, string $title, string $body, string $url = '/', ?MobilePush $mobile = null): void
    {
        if (! app(AccountAccess::class)->mayEnter($user)) {
            return;
        }

        $this->queue(FcmToken::WEB, [$user->id], [
            'title' => $title,
            'body' => $body,
            'data' => ['title' => $title, 'body' => $body, 'url' => $url],
        ]);

        if ($mobile === null) {
            return;
        }

        $restricted = self::isRestricted();
        $recipients = $restricted ? self::onlyRecipients()->pluck('id')->all() : [$user->id];
        $payload = ['title' => $mobile->title, 'body' => $mobile->body, 'data' => $mobile->data()];

        // Inside the GYS app the phone is registered with GYS under the
        // person's Keycloak id: send to the person, not to a token of ours.
        if (GysPushPublisher::sendsPhonesByPerson()) {
            User::query()->whereKey($recipients)->get()
                ->each(function (User $recipient) use ($payload): void {
                    if (($sub = self::keycloakId($recipient)) !== null) {
                        rescue(fn () => Bus::dispatch(new SendPush(0, $payload, (string) Str::uuid(), $sub)));
                    }
                });

            return;
        }

        $this->queue(FcmToken::MOBILE, $recipients, $payload);
    }

    /**
     * The person's Keycloak id (HR's userId), the key GYS registers phones under.
     */
    public static function keycloakId(User $user): ?string
    {
        $sub = $user->employee?->keycloak_sub ?: $user->keycloak_sub;

        return filled($sub) ? (string) $sub : null;
    }

    /**
     * A phone push to a person through GYS (SendPush with a Keycloak id).
     *
     * @param  array{title: string, body: string, data: array<string, string>}  $payload
     */
    public function deliverToPerson(string $keycloakId, array $payload, string $messageId): void
    {
        // Last gate: a restricted site never reaches anybody else's phone.
        if (self::isRestricted() && ! self::onlyRecipients()->contains(fn (User $user): bool => self::keycloakId($user) === $keycloakId)) {
            return;
        }

        app(GysPushPublisher::class)->publishTo(['type' => 'UserId', 'value' => $keycloakId], $payload, $messageId);
    }

    /**
     * @param  Collection<int, User>  $users
     * @param  ?int  $excludeUserId  the person who caused it
     */
    public function sendToUsers(
        Collection $users,
        string $title,
        string $body,
        string $url = '/',
        ?int $excludeUserId = null,
        ?MobilePush $mobile = null,
    ): void {
        foreach ($users as $user) {
            if ($excludeUserId === null || (int) $user->id !== $excludeUserId) {
                $this->sendToUser($user, $title, $body, $url, $mobile);

                // A test site sends every phone push to the same people: once is enough.
                $mobile = self::isRestricted() ? null : $mobile;
            }
        }
    }

    /**
     * Sends now (called by SendPush). Throws only what is worth retrying.
     *
     * @param  array{title: string, body: string, data: array<string, string>}  $payload
     */
    public function deliver(FcmToken $token, array $payload, string $messageId = ''): void
    {
        $mobile = $token->channel === FcmToken::MOBILE;

        // Closed since it was queued, or somebody who left.
        if ($token->user === null || ! app(AccountAccess::class)->mayEnter($token->user)) {
            $token->update(['is_active' => false]);

            return;
        }

        // Last gate: whatever was queued, a restricted site never reaches
        // anybody else's phone.
        if ($mobile && self::isRestricted() && ! self::onlyRecipients()->contains('id', $token->user_id)) {
            return;
        }

        if (FcmToken::isForeign($token->token)) {
            $token->update(['is_active' => false]);

            return;
        }

        if (GysPushPublisher::enabled()) {
            app(GysPushPublisher::class)->publish($token, $payload, $messageId !== '' ? $messageId : (string) Str::uuid());

            return;
        }

        $client = $this->messaging($token->channel);

        if ($client === null) {
            return;
        }

        try {
            $client->send($this->message($token, $payload, $mobile));
        } catch (NotFound) {
            $token->update(['is_active' => false]);
        } catch (InvalidMessage|InvalidArgument $exception) {
            // The token itself, or a message we built wrong?
            if (Str::contains($exception->getMessage(), 'registration token', true)) {
                $token->update(['is_active' => false]);
            } else {
                Log::error('Push mesajı Firebase tarafından reddedildi.', ['channel' => $token->channel, 'error' => $exception->getMessage()]);
            }
        } catch (AuthenticationError $exception) {
            $this->alertConfiguration($token->channel, $exception->getMessage());
        } catch (ServerUnavailable|ServerError|QuotaExceeded|ApiConnectionFailed $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::error('Push gönderilemedi.', ['channel' => $token->channel, 'error' => $exception->getMessage()]);
        }
    }

    public static function isRestricted(): bool
    {
        return filled(config('services.firebase.push_only_to'));
    }

    /**
     * Names in push_only_to, separated by commas.
     *
     * @return array<int, string>
     */
    public static function onlyNames(): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string) config('services.firebase.push_only_to'))))));
    }

    /**
     * The only people phone pushes may reach, by exact name among active
     * personnel. A name that is unknown or shared reaches nobody.
     *
     * @return Collection<int, User>
     */
    public static function onlyRecipients(): Collection
    {
        return collect(self::onlyNames())
            ->map(fn (string $name): Collection => Employee::query()
                ->where('status', ActiveStatusEnum::ACTIVE)
                ->where('name', $name)
                ->limit(2)
                ->get())
            ->filter(fn (Collection $people): bool => $people->count() === 1)
            ->map(fn (Collection $people): ?User => $people->first()->panelUser())
            ->filter()
            ->unique('id')
            ->values();
    }

    /**
     * Pushes go out: through GYS, or with the channel's Firebase key.
     */
    public static function canSend(string $channel): bool
    {
        return GysPushPublisher::enabled() || self::credentials($channel) !== null;
    }

    /**
     * Absolute path of the channel's service account file, null when there
     * is none.
     */
    public static function credentials(string $channel): ?string
    {
        $path = config($channel === FcmToken::MOBILE ? 'services.firebase.mobile_credentials' : 'services.firebase.credentials');

        return filled($path) && is_file(base_path($path)) ? base_path($path) : null;
    }

    protected function messaging(string $channel): ?Messaging
    {
        if (array_key_exists($channel, $this->clients)) {
            return $this->clients[$channel];
        }

        $file = self::credentials($channel);

        try {
            return $this->clients[$channel] = $file === null ? null : (new Factory)->withServiceAccount($file)->createMessaging();
        } catch (Throwable $exception) {
            Log::warning('Firebase anahtarı kullanılamadı.', ['channel' => $channel, 'error' => $exception->getMessage()]);

            return $this->clients[$channel] = null;
        }
    }

    /**
     * @param  array<int, int>  $userIds
     * @param  array{title: string, body: string, data: array<string, string>}  $payload
     */
    private function queue(string $channel, array $userIds, array $payload): void
    {
        if (! self::canSend($channel)) {
            return;
        }

        FcmToken::query()
            ->whereIn('user_id', $userIds)
            ->where('channel', $channel)
            ->where('is_active', true)
            ->pluck('id')
            // A push must never break the step that caused it.
            ->each(fn (int $id) => rescue(fn () => Bus::dispatch(new SendPush($id, $payload, (string) Str::uuid()))));
    }

    /**
     * Browsers get data only (the panel draws its own toast); phones need
     * the notification block to show anything.
     *
     * @param  array{title: string, body: string, data: array<string, string>}  $payload
     */
    private function message(FcmToken $token, array $payload, bool $mobile): CloudMessage
    {
        $message = CloudMessage::new()->withToken($token->token)->withData($payload['data']);

        if (! $mobile) {
            return $message;
        }

        return $message
            ->withNotification(['title' => $payload['title'], 'body' => $payload['body']])
            ->withAndroidConfig(['priority' => 'high', 'notification' => ['channel_id' => 'default', 'sound' => 'default']])
            ->withApnsConfig(['headers' => ['apns-priority' => '10'], 'payload' => ['aps' => ['sound' => 'default']]]);
    }

    /**
     * Wrong project or key: every push fails, so the administrators hear
     * about it, once a day. The device is not to blame.
     */
    private function alertConfiguration(string $channel, string $error): void
    {
        Log::error('Firebase yetki hatası: push gönderilemiyor.', ['channel' => $channel, 'error' => $error]);

        if (Cache::add("push-config-alert:{$channel}", true, now()->addDay())) {
            SystemAlerts::send(__('ui.push_config_alert_title'), __('ui.push_config_alert_body', [
                'channel' => $channel === FcmToken::MOBILE ? 'mobil' : 'web',
                'error' => Str::limit($error, 200),
            ]));
        }
    }
}
