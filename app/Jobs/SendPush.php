<?php

namespace App\Jobs;

use App\Models\FcmToken;
use App\Services\FcmService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One push to one device. Temporary Firebase or Kafka errors are retried
 * with growing pauses; everything else is settled in FcmService::deliver().
 * The message id is fixed when queued, so a retry is never a second push
 * for GYS.
 */
class SendPush implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * @param  array{title: string, body: string, data: array<string, string>}  $payload
     */
    public function __construct(public int $tokenId, public array $payload, public string $messageId = '', public ?string $keycloakId = null) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [15, 60, 180, 600];
    }

    public function handle(FcmService $fcm): void
    {
        // To a person's phones registered with GYS (no token of ours).
        if ($this->keycloakId !== null) {
            $fcm->deliverToPerson($this->keycloakId, $this->payload, $this->messageId);

            return;
        }

        $token = FcmToken::query()->where('is_active', true)->find($this->tokenId);

        if ($token !== null) {
            $fcm->deliver($token, $this->payload, $this->messageId);
        }
    }
}
