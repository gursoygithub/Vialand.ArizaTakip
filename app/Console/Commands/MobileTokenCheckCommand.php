<?php

namespace App\Console\Commands;

use App\Exceptions\MobileAuthException;
use App\Models\Employee;
use App\Services\MobileTokenService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks a real GYS mobile token step by step on the server: signature (and
 * which key signs it), claims, TC decryption and whether HR knows the
 * person. The TC is never printed in full.
 */
class MobileTokenCheckCommand extends Command
{
    protected $signature = 'mobile:token-check {token : GYS mobil token\'ı}';

    protected $description = 'Bir mobil token\'ı adım adım doğrular (imza, süre, TC çözümü, personel kaydı)';

    public function handle(MobileTokenService $tokens): int
    {
        if (blank(config('mobile.payload_secret'))) {
            $this->components->error('MOBILE_PAYLOAD_SECRET tanımlı değil.');

            return self::FAILURE;
        }

        $token = trim((string) $this->argument('token'));
        $parts = explode('.', $token);

        if (count($parts) === 3) {
            $claims = json_decode((string) MobileTokenService::base64UrlDecode($parts[1]), true) ?: [];
            $signature = (string) MobileTokenService::base64UrlDecode($parts[2]);
            $signed = $parts[0].'.'.$parts[1];

            $this->components->twoColumnDetail('İmza: kullanılan anahtar', MobileTokenService::signatureMatches($signed, $signature, MobileTokenService::signingKey()) ? '<fg=green>tutuyor</>' : '<fg=red>tutmuyor</>');
            $this->components->twoColumnDetail('İmza: türetilmiş 32 karakterlik anahtar', MobileTokenService::signatureMatches($signed, $signature, MobileTokenService::payloadKey()) ? '<fg=green>tutuyor</>' : '<fg=gray>tutmuyor</>');
            $this->components->twoColumnDetail('İmza: ham PAYLOAD_SECRET', MobileTokenService::signatureMatches($signed, $signature, (string) config('mobile.payload_secret')) ? '<fg=green>tutuyor</>' : '<fg=gray>tutmuyor</>');
            $this->components->twoColumnDetail('Üreten (iss) / hedef (aud)', ($claims['iss'] ?? '—').' / '.implode(',', (array) ($claims['aud'] ?? [])));
            $this->components->twoColumnDetail('Geçerlilik bitişi (exp)', is_numeric($claims['exp'] ?? null) ? now()->setTimestamp((int) $claims['exp'])->format('d.m.Y H:i:s') : '—');

            try {
                $tc = MobileTokenService::decryptTc((string) ($claims['reqId'] ?? ''));
                $this->components->twoColumnDetail('TC çözümü (reqId)', '<fg=green>'.Str::mask($tc, '*', 2, 7).'</>');
                $this->components->twoColumnDetail('İK\'da personel', Employee::query()->where('tc_no', $tc)->exists() ? '<fg=green>var</>' : '<fg=yellow>yok (Kafka\'dan TC gelmemiş olabilir)</>');
            } catch (MobileAuthException) {
                $this->components->twoColumnDetail('TC çözümü (reqId)', '<fg=red>çözülemedi</>');
            }
        }

        try {
            $tokens->tcFrom($token);
            $this->components->info('Token geçerli: mobil API bu token\'ı kabul eder.');

            return self::SUCCESS;
        } catch (MobileAuthException $exception) {
            $this->components->error("Reddedilir: {$exception->getMessage()} ({$exception->reason})");
        } catch (Throwable $exception) {
            $this->components->error($exception->getMessage());
        }

        return self::FAILURE;
    }
}
