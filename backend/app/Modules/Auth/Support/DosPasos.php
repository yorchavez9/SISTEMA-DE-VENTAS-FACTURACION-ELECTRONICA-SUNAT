<?php

namespace App\Modules\Auth\Support;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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

    /**
     * Lo que se guarda de cada código: su hash, como una contraseña. Los códigos se muestran una sola vez y, aun con
     * la base y la APP_KEY filtradas, no se pueden recuperar.
     *
     * @param  list<string>  $codigos
     * @return list<string>
     */
    public function resguardar(array $codigos): array
    {
        return array_map(fn (string $c) => self::huella($c), $codigos);
    }

    public static function huella(string $codigo): string
    {
        return hash('sha256', Str::lower(trim($codigo)));
    }

    /** Consume un código de recuperación si es válido. Bloquea al usuario: el mismo código no sirve dos veces a la vez. */
    public function usarRecuperacion(User $user, string $codigo): bool
    {
        $huella = self::huella($codigo);

        return DB::transaction(function () use ($user, $huella): bool {
            $fresco = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            $codigos = $fresco->two_factor_recovery_codes ?? [];
            foreach ($codigos as $i => $guardado) {
                if (hash_equals($guardado, $huella)) {
                    unset($codigos[$i]);
                    $fresco->forceFill(['two_factor_recovery_codes' => array_values($codigos)])->save();
                    $user->setRawAttributes($fresco->getAttributes(), true);

                    return true;
                }
            }

            return false;
        });
    }
}
