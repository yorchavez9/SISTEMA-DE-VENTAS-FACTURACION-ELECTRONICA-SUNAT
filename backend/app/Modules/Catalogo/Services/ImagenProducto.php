<?php

namespace App\Modules\Catalogo\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Models\Producto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Foto del producto: se guarda reducida a WebP (carga rápida en el punto de venta) y se sirve
 * por una URL firmada, que la etiqueta <img> puede pedir sin sesión y el navegador guarda en caché.
 */
final class ImagenProducto
{
    private const LADO = 640;

    public function __construct(private readonly EmpresaContext $context) {}

    public function guardar(Producto $producto, UploadedFile $archivo): void
    {
        $origen = @imagecreatefromstring($archivo->getContent());
        if ($origen === false) {
            throw ValidationException::withMessages(['imagen' => 'No se pudo leer la imagen.']);
        }
        [$ancho, $alto] = [imagesx($origen), imagesy($origen)];
        $escala = min(1, self::LADO / max($ancho, $alto));
        $destino = imagescale($origen, max(1, (int) round($ancho * $escala)), max(1, (int) round($alto * $escala)));
        imagedestroy($origen);
        if ($destino === false) {
            throw ValidationException::withMessages(['imagen' => 'No se pudo procesar la imagen.']);
        }
        imagealphablending($destino, false);
        imagesavealpha($destino, true);
        ob_start();
        imagewebp($destino, null, 82);
        $webp = (string) ob_get_clean();
        imagedestroy($destino);

        $ruta = sprintf('empresas/%s/productos/%s.webp', $this->context->require()->uuid, Str::random(40));
        abort_unless(Storage::put($ruta, $webp), 500, 'No se pudo guardar la imagen.');
        $this->reemplazar($producto, $ruta);
    }

    public function quitar(Producto $producto): void
    {
        $this->reemplazar($producto, null);
    }

    /** URL relativa y firmada; cambia cuando cambia la imagen, así que puede guardarse en caché para siempre. */
    public static function url(?string $ruta): ?string
    {
        if ($ruta === null || ! preg_match('#^empresas/([0-9a-f-]{36})/productos/([A-Za-z0-9]{40}\.webp)$#', $ruta, $m)) {
            return null;
        }

        return URL::signedRoute('productos.imagen', ['empresa' => $m[1], 'archivo' => $m[2]], absolute: false);
    }

    private function reemplazar(Producto $producto, ?string $ruta): void
    {
        $anterior = $producto->imagen_path;
        $producto->forceFill(['imagen_path' => $ruta])->save();
        if ($anterior !== null && $anterior !== $ruta) {
            Storage::delete($anterior);
        }
    }
}
