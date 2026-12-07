<?php

namespace App\Services;

use App\Exceptions\MobileAuthException;
use Illuminate\Support\Str;

/**
 * Reads the token the GYS mobile login (gys-mobile-auth) issues:
 *
 *  1. an HS256 JWT signed with the same derived key (below): signature,
 *     issuer, audience and lifetime are checked,
 *  2. its "reqId" claim is the TC kimlik no, AES-256-GCM encrypted
 *     (base64url of iv[12] + ciphertext + tag[16]) with the key
 *     sha256(PAYLOAD_SECRET) as hex, first 32 characters, as bytes.
 *
 * Only a token that passes every check yields a TC. GCM authenticates the
 * ciphertext, so a forged or edited reqId never decrypts.
 */
class MobileTokenService
{
    public function tcFrom(?string $token): string
    {
        return $this->identity($token)['tc'];
    }

    /**
     * The person a valid token stands for: the TC and, when the sign-in
     * carries one, the e-mail (both signed by GYS).
     *
     * @return array{tc: string, email: ?string}
     */
    public function identity(?string $token): array
    {
        if (blank($token)) {
            throw new MobileAuthException('token_missing');
        }

        $parts = explode('.', (string) $token);

        if (count($parts) !== 3) {
            throw new MobileAuthException('token_malformed');
        }

        [$encodedHeader, $encodedPayload, $encodedSignature] = $parts;
        $header = json_decode((string) self::base64UrlDecode($encodedHeader), true);
        $claims = json_decode((string) self::base64UrlDecode($encodedPayload), true);

        if (! is_array($header) || ! is_array($claims)) {
            throw new MobileAuthException('token_malformed');
        }

        // Only HS256: a token naming another (or no) algorithm is refused
        // before anything else is trusted.
        if (($header['alg'] ?? null) !== 'HS256') {
            throw new MobileAuthException('token_algorithm');
        }

        if (! self::signatureMatches("{$encodedHeader}.{$encodedPayload}", (string) self::base64UrlDecode($encodedSignature), self::signingKey())) {
            throw new MobileAuthException('token_signature');
        }

        $this->checkClaims($claims);

        $email = Str::lower(trim((string) ($claims['email'] ?? '')));

        return [
            'tc' => self::decryptTc((string) ($claims['reqId'] ?? '')),
            'email' => filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null,
        ];
    }

    public static function signatureMatches(string $signedPart, string $signature, string $key): bool
    {
        return $key !== '' && hash_equals(hash_hmac('sha256', $signedPart, $key, true), $signature);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function checkClaims(array $claims): void
    {
        $now = now()->getTimestamp();
        $leeway = max(0, (int) config('mobile.leeway'));

        if (($claims['iss'] ?? null) !== config('mobile.issuer')) {
            throw new MobileAuthException('token_issuer');
        }

        if (! in_array(config('mobile.audience'), (array) ($claims['aud'] ?? []), true)) {
            throw new MobileAuthException('token_audience');
        }

        if (! is_numeric($claims['exp'] ?? null) || (int) $claims['exp'] < $now - $leeway) {
            throw new MobileAuthException('token_expired');
        }

        foreach (['nbf', 'iat'] as $claim) {
            if (is_numeric($claims[$claim] ?? null) && (int) $claims[$claim] > $now + $leeway) {
                throw new MobileAuthException('token_not_yet_valid');
            }
        }
    }

    public static function decryptTc(string $reqId): string
    {
        $data = self::base64UrlDecode($reqId);

        if ($data === null || strlen($data) <= 28) {
            throw new MobileAuthException('token_tc');
        }

        $plain = openssl_decrypt(
            substr($data, 12, -16),
            'aes-256-gcm',
            self::payloadKey(),
            OPENSSL_RAW_DATA,
            substr($data, 0, 12),
            substr($data, -16),
        );

        $tc = $plain === false ? null : UserService::tcFrom($plain);

        if ($tc === null) {
            throw new MobileAuthException('token_tc');
        }

        return $tc;
    }

    /**
     * AES key: sha256(PAYLOAD_SECRET) as lowercase hex, first 32 characters,
     * used as 32 bytes (AES-256), exactly as GYS derives it.
     */
    public static function payloadKey(): string
    {
        return substr(hash('sha256', (string) config('mobile.payload_secret')), 0, 32);
    }

    /**
     * HMAC key of the token. GYS signs with the same derived 32-character
     * key it encrypts the TC with; MOBILE_JWT_SECRET overrides it.
     */
    public static function signingKey(): string
    {
        return filled(config('mobile.jwt_secret')) ? (string) config('mobile.jwt_secret') : self::payloadKey();
    }

    public static function base64UrlDecode(string $value): ?string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/').str_repeat('=', (4 - strlen($value) % 4) % 4), true);

        return $decoded === false ? null : $decoded;
    }

    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /**
     * Whether the API can work at all: switched on and the secret is set.
     */
    public static function configured(): bool
    {
        return (bool) config('mobile.enabled') && filled(config('mobile.payload_secret'));
    }
}
