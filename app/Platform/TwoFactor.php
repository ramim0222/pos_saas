<?php

namespace App\Platform;

use App\Models\PlatformAdmin;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Authenticator-app codes (TOTP, RFC 6238) for platform accounts.
 *
 * A code is accepted within one 30-second step either side of now, and only
 * once: the last accepted step is remembered per account, so a code seen over
 * someone's shoulder can't be replayed.
 */
class TwoFactor
{
    public const RECOVERY_CODES = 8;

    public function __construct(private readonly Google2FA $engine = new Google2FA) {}

    public function newSecret(): string
    {
        return $this->engine->generateSecretKey(32);
    }

    public function otpauthUrl(PlatformAdmin $admin, string $secret): string
    {
        return $this->engine->getQRCodeUrl('Dokan Platform', $admin->email, $secret);
    }

    public function qrCodeSvg(PlatformAdmin $admin, string $secret): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd));

        return $writer->writeString($this->otpauthUrl($admin, $secret));
    }

    public function verify(PlatformAdmin $admin, string $secret, ?string $code): bool
    {
        $code = preg_replace('/\D/', '', (string) $code);
        if (strlen($code) !== 6) {
            return false;
        }

        $key = "platform-2fa-step:{$admin->id}";

        try {
            $step = $this->engine->verifyKeyNewer($secret, $code, (int) Cache::get($key, 0), 1);
        } catch (\Throwable) {
            return false;
        }

        if ($step === false) {
            return false;
        }

        Cache::put($key, $step, now()->addMinutes(5));

        return true;
    }

    /** @return list<string> */
    public function newRecoveryCodes(): array
    {
        return collect(range(1, self::RECOVERY_CODES))
            ->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))
            ->all();
    }

    /** Uses up a recovery code. Each one works once. */
    public function useRecoveryCode(PlatformAdmin $admin, ?string $code): bool
    {
        $code = Str::lower(trim((string) $code));
        $codes = $admin->two_factor_recovery_codes ?? [];

        foreach ($codes as $i => $stored) {
            if ($code !== '' && hash_equals($stored, $code)) {
                unset($codes[$i]);
                $admin->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

                return true;
            }
        }

        return false;
    }
}
