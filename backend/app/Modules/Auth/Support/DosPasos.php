<?php

namespace App\Modules\Auth\Support;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/** Verificación en dos pasos con códigos TOTP de 6 dígitos (Google Authenticator, Microsoft Authenticator, etc.). */
final class DosPasos
{
    private const CODIGOS_RECUPERACION = 8;

    public function __construct(private readonly Google2FA $totp = new Google2FA) {}

    public function nuevoSecreto(): string
    {
        return $this->totp->generateSecretKey(32);
    }

    /** QR para escanear con la aplicación (SVG). */
    public function qr(User $user, string $secreto): string
    {
        $uri = $this->totp->getQRCodeUrl(config('app.name'), $user->email, $secreto);

        return (new Writer(new ImageRenderer(new RendererStyle(192, 1), new SvgImageBackEnd)))->writeString($uri);
    }

    /** Un código vale una sola vez, aunque siga dentro de su ventana de 30 s. */
    public function verificar(string $secreto, string $codigo, int $userId): bool
    {
        $codigo = preg_replace('/\s+/', '', $codigo) ?? '';
        if (! preg_match('/^\d{6}$/', $codigo) || ! $this->totp->verifyKey($secreto, $codigo, 1)) {
            return false;
        }

        return Cache::add("dos-pasos:{$userId}:{$codigo}", true, 120);
    }

    /** @return list<string> */
    public function nuevosCodigosRecuperacion(): array
    {
        return array_map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)), range(1, self::CODIGOS_RECUPERACION));
    }

    /** Consume un código de recuperación si es válido. */
    public function usarRecuperacion(User $user, string $codigo): bool
    {
        $codigo = Str::lower(trim($codigo));
        $codigos = $user->two_factor_recovery_codes ?? [];
        foreach ($codigos as $i => $guardado) {
            if (hash_equals($guardado, $codigo)) {
                unset($codigos[$i]);
                $user->forceFill(['two_factor_recovery_codes' => array_values($codigos)])->save();

                return true;
            }
        }

        return false;
    }
}
