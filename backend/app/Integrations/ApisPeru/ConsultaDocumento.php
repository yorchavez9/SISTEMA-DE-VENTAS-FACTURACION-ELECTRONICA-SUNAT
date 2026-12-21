<?php

namespace App\Integrations\ApisPeru;

use App\Integrations\SunatApi\ResultadoApi;
use App\Models\EmpresaIntegracion;
use App\Models\IntegracionLog;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Consulta de DNI y RUC en dniruc.apisperu.com con el token de la empresa activa.
 *
 * El proveedor exige el token en la URL (?token=): por eso la URL y los mensajes de conexión, que la
 * incluyen, nunca se registran. El registro de integración tampoco guarda datos personales.
 */
final class ConsultaDocumento
{
    private const URL = 'https://dniruc.apisperu.com/api/v1';

    /** @return array<string, string|null> datos con los nombres de campo de Tercero */
    public function dni(string $numero, ?string $token = null): array
    {
        $d = $this->consultar('dni', $numero, $token, 'nombres');

        // Apellidos primero, como figura en los documentos.
        $nombre = implode(' ', array_filter([
            $this->texto($d, 'apellidoPaterno'), $this->texto($d, 'apellidoMaterno'), $this->texto($d, 'nombres'),
        ]));

        return ['tipo_doc' => '1', 'num_doc' => $numero, 'razon_social' => mb_substr($nombre, 0, 200)];
    }

    /** @return array<string, string|null> datos con los nombres de campo de Tercero */
    public function ruc(string $numero, ?string $token = null): array
    {
        $d = $this->consultar('ruc', $numero, $token, 'razonSocial');
        $ubigeo = $this->texto($d, 'ubigeo');

        return [
            'tipo_doc' => '6',
            'num_doc' => $numero,
            'razon_social' => $this->texto($d, 'razonSocial'),
            'nombre_comercial' => $this->texto($d, 'nombreComercial'),
            'direccion' => $this->texto($d, 'direccion', 250),
            'ubigeo' => preg_match('/^\d{6}$/', (string) $ubigeo) ? $ubigeo : null,
            'departamento' => $this->texto($d, 'departamento', 60),
            'provincia' => $this->texto($d, 'provincia', 60),
            'distrito' => $this->texto($d, 'distrito', 60),
            'estado_ruc' => $this->texto($d, 'estado', 40),
            'condicion_ruc' => $this->texto($d, 'condicion', 40),
        ];
    }

    /** @return array<string, mixed> */
    private function consultar(string $tipo, string $numero, ?string $token, string $campoObligatorio): array
    {
        $token ??= EmpresaIntegracion::query()->first()?->consulta_token;
        if (blank($token)) {
            throw new ConsultaDocumentoException(
                'Falta el token de consulta DNI/RUC. Se configura en Configuración > Facturación electrónica.',
                ConsultaDocumentoException::SIN_CONFIGURAR,
            );
        }

        $inicio = hrtime(true);
        $status = null;
        $json = [];
        try {
            $r = Http::acceptJson()->timeout(12)->connectTimeout(5)->withoutRedirecting()
                ->get(self::URL."/{$tipo}/{$numero}", ['token' => $token]);
            $status = $r->status();
            $json = is_array($r->json()) ? $r->json() : [];
        } catch (ConnectionException) {
            // Sin registrar el mensaje: contiene la URL con el token.
        }

        $resultado = match (true) {
            $status === null => ResultadoApi::Transitorio,
            $status === 200 => $this->texto($json, $campoObligatorio) !== null ? ResultadoApi::Ok : ResultadoApi::NoEncontrado,
            default => ResultadoApi::desdeHttp($status, null),
        };
        $this->registrar($tipo, $status, $resultado, (int) ((hrtime(true) - $inicio) / 1_000_000));

        return match ($resultado) {
            ResultadoApi::Ok => $json,
            ResultadoApi::Credenciales => throw new ConsultaDocumentoException(
                'El servicio de consulta DNI/RUC rechazó el token. Revíselo en la configuración.', ConsultaDocumentoException::TOKEN),
            ResultadoApi::NoEncontrado, ResultadoApi::Validacion => throw new ConsultaDocumentoException(
                $this->mensajeProveedor($json, $token) ?? 'No se encontraron datos para ese número. Puede registrarlos a mano.',
                ConsultaDocumentoException::NO_ENCONTRADO),
            default => throw new ConsultaDocumentoException(
                'La consulta DNI/RUC no está disponible en este momento. Puede registrar los datos a mano.',
                ConsultaDocumentoException::NO_DISPONIBLE),
        };
    }

    /**
     * Los errores también llegan con 200 y {success: false, message}. Se muestra su mensaje porque puede
     * indicar otra causa (por ejemplo, el cupo agotado).
     *
     * @param  array<string, mixed>  $json
     */
    private function mensajeProveedor(array $json, string $token): ?string
    {
        $mensaje = $this->texto($json, 'message');

        return $mensaje ? 'Consulta DNI/RUC: '.str_replace($token, '***', $mensaje) : null;
    }

    /** @param array<string, mixed> $datos */
    private function texto(array $datos, string $campo, int $max = 200): ?string
    {
        $valor = $datos[$campo] ?? null;
        $valor = is_scalar($valor) ? trim((string) $valor) : '';

        // SUNAT usa "-" para los campos vacíos.
        return in_array($valor, ['', '-'], true) ? null : mb_substr($valor, 0, $max);
    }

    private function registrar(string $tipo, ?int $status, ResultadoApi $resultado, int $ms): void
    {
        try {
            IntegracionLog::create([
                'correlation_id' => (string) Str::uuid(), 'metodo' => 'GET', 'endpoint' => "apisperu /{$tipo}",
                'http_status' => $status, 'resultado' => $resultado->value, 'duracion_ms' => $ms,
            ]);
        } catch (Throwable $e) {
            Log::warning('No se pudo registrar la consulta DNI/RUC', ['error' => $e->getMessage()]);
        }
    }
}
