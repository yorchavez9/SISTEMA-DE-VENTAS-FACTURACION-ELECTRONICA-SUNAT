<?php

namespace App\Integrations\SunatApi;

use App\Models\IntegracionLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cliente HTTP de la API de facturación para UNA empresa (sus propias credenciales).
 * Toda llamada queda registrada (sanitizada) en integracion_logs con un correlation_id.
 * Crear instancias con SunatApiFactory.
 */
final class SunatApiClient
{
    public function __construct(
        private readonly int $empresaId,
        private readonly string $baseUrl,
        private readonly string $apiKey,
        private readonly string $apiSecret,
        /** @var list<string> IP validada por UrlGuard, fijada en la conexión (anti DNS rebinding). */
        private readonly array $resolve = [],
    ) {}

    /** @param array<string, mixed> $query */
    public function get(string $path, array $query = [], ?Model $documento = null): SunatApiResponse
    {
        return $this->enviar('GET', $path, $query, $documento, fn (PendingRequest $h) => $h->get($path, $query));
    }

    /** @param array<string, mixed> $datos */
    public function post(string $path, array $datos = [], ?Model $documento = null): SunatApiResponse
    {
        return $this->enviar('POST', $path, $datos, $documento, fn (PendingRequest $h) => $h->asJson()->post($path, $datos));
    }

    /** @param array<string, mixed> $datos */
    public function put(string $path, array $datos = [], ?Model $documento = null): SunatApiResponse
    {
        return $this->enviar('PUT', $path, $datos, $documento, fn (PendingRequest $h) => $h->asJson()->put($path, $datos));
    }

    public function delete(string $path, ?Model $documento = null): SunatApiResponse
    {
        return $this->enviar('DELETE', $path, [], $documento, fn (PendingRequest $h) => $h->delete($path));
    }

    /**
     * Multipart (registro, logo, certificado, SIRE TXT). Los archivos nunca se registran en el log.
     *
     * @param  array<string, scalar|null>  $campos
     * @param  array<string, array{contenido: string, nombre: string}>  $archivos
     */
    public function postMultipart(string $path, array $campos, array $archivos = []): SunatApiResponse
    {
        $log = $campos + array_map(fn () => '[archivo]', $archivos);

        return $this->enviar('POST', $path, $log, null, function (PendingRequest $h) use ($path, $campos, $archivos) {
            foreach ($archivos as $nombreCampo => $archivo) {
                $h = $h->attach($nombreCampo, $archivo['contenido'], $archivo['nombre']);
            }

            return $h->post($path, array_filter($campos, fn ($v) => $v !== null));
        });
    }

    /**
     * Descarga binaria (XML, CDR ZIP, PDF, Excel). El cuerpo no se guarda en el log.
     *
     * @param  array<string, mixed>  $query
     */
    public function descargar(string $path, array $query = [], ?Model $documento = null): SunatApiResponse
    {
        return $this->enviar('GET', $path, $query, $documento, fn (PendingRequest $h) => $h->accept('*/*')->get($path, $query), binario: true);
    }

    /**
     * @param  array<string, mixed>  $requestLog
     * @param  callable(PendingRequest): Response  $llamada
     */
    private function enviar(string $metodo, string $path, array $requestLog, ?Model $documento, callable $llamada, bool $binario = false): SunatApiResponse
    {
        if (! str_starts_with($path, '/') || str_contains($path, '..') || str_contains($path, '://')) {
            throw new \InvalidArgumentException("Ruta de API inválida: {$path}");
        }

        $correlationId = (string) Str::uuid();
        $inicio = hrtime(true);

        try {
            $respuesta = $llamada($this->http($correlationId));
            $resultado = $this->normalizar($respuesta, $correlationId, $binario);
        } catch (ConnectionException $e) {
            $resultado = new SunatApiResponse(
                ResultadoApi::Transitorio, null, 'No se pudo conectar con la API de facturación.', null, null, null,
                $e->getMessage(), $correlationId,
            );
        }

        $this->registrar($metodo, $path, $requestLog, $resultado, $documento, (int) ((hrtime(true) - $inicio) / 1_000_000), $binario);

        return $resultado;
    }

    private function http(string $correlationId): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withOptions($this->resolve === [] ? [] : ['curl' => [CURLOPT_RESOLVE => $this->resolve]])
            ->acceptJson()
            ->withHeaders(array_filter([
                // Vacías solo en endpoints públicos (/registro, /credenciales/recuperar).
                'X-Api-Key' => $this->apiKey,
                'X-Api-Secret' => $this->apiSecret,
                'X-Correlation-Id' => $correlationId,
            ]))
            ->timeout((int) config('services.sunat_api.timeout', 30))
            ->connectTimeout((int) config('services.sunat_api.connect_timeout', 5))
            ->withoutRedirecting();
    }

    private function normalizar(Response $respuesta, string $correlationId, bool $binario): SunatApiResponse
    {
        $cuerpo = $respuesta->body();
        $contentType = $respuesta->header('Content-Type') ?: null;
        $json = str_contains((string) $contentType, 'json') || ! $binario ? json_decode($cuerpo, true) : null;
        $json = is_array($json) ? $json : null;

        $estado = $json['estado'] ?? null;
        $codigo = $json['codigo_error'] ?? null;
        $resultado = ResultadoApi::desdeHttp($respuesta->status(), is_string($estado) ? $estado : null, is_string($codigo) ? $codigo : null);

        return new SunatApiResponse(
            resultado: $resultado,
            status: $respuesta->status(),
            mensaje: isset($json['mensaje']) ? (string) $json['mensaje'] : null,
            datos: $json === null ? null : (is_array($json['datos'] ?? null) ? $json['datos'] : null),
            meta: is_array($json['meta'] ?? null) ? $json['meta'] : null,
            errores: is_array($json['errores'] ?? null) ? $json['errores'] : null,
            cuerpo: $cuerpo,
            correlationId: $correlationId,
            contentType: $contentType,
        );
    }

    /** @param array<string, mixed> $requestLog */
    private function registrar(string $metodo, string $path, array $requestLog, SunatApiResponse $r, ?Model $documento, int $ms, bool $binario): void
    {
        try {
            IntegracionLog::create([
                'empresa_id' => $this->empresaId,
                'correlation_id' => $r->correlationId,
                'metodo' => $metodo,
                'endpoint' => mb_substr($path, 0, 255),
                'request' => Sanitizador::limpiar($requestLog),
                'response' => $binario && $r->ok()
                    ? '[binario '.strlen($r->cuerpo).' bytes]'
                    : Sanitizador::limpiarTexto($r->cuerpo),
                'http_status' => $r->status,
                'resultado' => $r->resultado->value,
                'duracion_ms' => $ms,
                'documento_type' => $documento?->getMorphClass(),
                'documento_id' => $documento?->getKey(),
            ]);
        } catch (Throwable $e) {
            // El log nunca debe interrumpir la operación tributaria.
            Log::warning('No se pudo registrar integracion_log', ['error' => $e->getMessage(), 'correlation_id' => $r->correlationId]);
        }
    }
}
