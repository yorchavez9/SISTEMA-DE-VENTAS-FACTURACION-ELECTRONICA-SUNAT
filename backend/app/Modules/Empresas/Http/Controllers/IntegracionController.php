<?php

namespace App\Modules\Empresas\Http\Controllers;

use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\Resources\EmpresaApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Modules\Empresas\Services\ConfiguracionFacturacion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Asistente de facturación electrónica. Los secretos guardados nunca se devuelven; las credenciales
 * recién generadas se muestran una sola vez.
 */
final class IntegracionController extends Controller
{
    private const CERTIFICADO = ['required', 'file', 'extensions:pfx,p12', 'max:1024'];

    public function __construct(
        private readonly ConfiguracionFacturacion $servicio,
        private readonly EmpresaContext $context,
    ) {}

    public function show(): JsonResponse
    {
        return $this->estado();
    }

    public function conectar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'api_base_url' => ['required', 'string', 'max:255'],
            'api_key' => ['required', 'string', 'max:255'],
            'api_secret' => ['required', 'string', 'max:255'],
        ]);
        $this->servicio->conectar($d['api_base_url'], $d['api_key'], $d['api_secret']);

        return $this->estado();
    }

    /**
     * Plan contratado con la API, su uso y pagos. Solo lectura: contratar o cambiar de plan implica pagos al proveedor
     * de la API y se hace con él.
     */
    public function suscripcion(SunatApiFactory $factory): JsonResponse
    {
        $api = new EmpresaApi($factory->actual());
        $s = ApiFacturacionException::exigir($api->suscripcion());
        $p = $api->pagosSuscripcion();

        return response()->json(['data' => [
            'suscripcion' => $s->dato('suscripcion'),
            'uso' => $s->dato('uso'),
            // Los pagos son secundarios: si fallan, se informa sin perder lo demás.
            'pagos' => $p->ok() ? array_values(array_filter((array) $p->datos, 'is_array')) : null,
        ]]);
    }

    public function probar(): JsonResponse
    {
        return $this->estado($this->servicio->probar());
    }

    public function registrar(Request $request): JsonResponse
    {
        $d = $request->validate([
            'api_base_url' => ['required', 'string', 'max:255'],
            'direccion' => ['required', 'string', 'max:250'],
            'ubigeo' => ['required', 'digits:6'],
            'departamento' => ['required', 'string', 'max:60'],
            'provincia' => ['required', 'string', 'max:60'],
            'distrito' => ['required', 'string', 'max:60'],
            'sol_user' => ['required', 'string', 'max:50'],
            'sol_pass' => ['required', 'string', 'max:100'],
            'certificado' => self::CERTIFICADO,
            'contrasena_certificado' => ['required', 'string', 'max:255'],
            'tax_regime' => ['required', Rule::in(['general', 'rer', 'mype', 'rus'])],
            'plan' => ['required', Rule::in(['free', 'pro', 'business'])],
            'entorno' => ['required', Rule::in(['beta', 'production'])],
            'client_id' => ['nullable', 'required_with:client_secret', 'string', 'max:255'],
            'client_secret' => ['nullable', 'required_with:client_id', 'string', 'max:255'],
        ]);

        $credenciales = $this->servicio->registrar($d, $request->file('certificado'));

        return $this->estado(['credenciales' => $credenciales]);
    }

    public function regenerar(): JsonResponse
    {
        return $this->estado(['credenciales' => $this->servicio->regenerarCredenciales()]);
    }

    public function solicitarRecuperacion(Request $request): JsonResponse
    {
        $d = $request->validate(['api_base_url' => ['required', 'string', 'max:255']]);
        $this->servicio->solicitarRecuperacion($d['api_base_url']);

        return response()->json(['message' => 'La API envió un código al correo registrado.']);
    }

    public function verificarRecuperacion(Request $request): JsonResponse
    {
        $d = $request->validate([
            'api_base_url' => ['required', 'string', 'max:255'],
            'token' => ['required', 'string', 'size:64'],
        ]);

        return $this->estado(['credenciales' => $this->servicio->verificarRecuperacion($d['api_base_url'], $d['token'])]);
    }

    public function sunat(Request $request): JsonResponse
    {
        $this->servicio->actualizarSunat($request->validate([
            'entorno' => ['required', Rule::in(['beta', 'production'])],
            'client_id' => ['nullable', 'required_with:client_secret', 'string', 'max:255'],
            'client_secret' => ['nullable', 'required_with:client_id', 'string', 'max:255'],
        ]));

        return $this->estado();
    }

    /** Usuario secundario SOL (lo crea el titular del RUC en SUNAT Operaciones en Línea). */
    public function sol(Request $request): JsonResponse
    {
        $d = $request->validate([
            'sol_user' => ['required', 'string', 'max:50'],
            'sol_pass' => ['nullable', 'string', 'max:50'],
        ]);
        $this->servicio->actualizarSol($d['sol_user'], $d['sol_pass'] ?? null);

        return $this->estado();
    }

    public function webhook(Request $request): JsonResponse
    {
        $d = $request->validate(['url_webhook' => ['required', 'url:https,http', 'max:500']]);
        $this->servicio->actualizarWebhook($d['url_webhook']);

        return $this->estado();
    }

    public function perfilApi(): JsonResponse
    {
        return response()->json(['data' => $this->servicio->perfilApi()])->header('Cache-Control', 'no-store');
    }

    public function regimen(Request $request): JsonResponse
    {
        $this->servicio->actualizarRegimen($request->validate([
            'tax_regime' => ['required', Rule::in(['general', 'rer', 'mype', 'rus'])],
            'nrus_categoria' => ['nullable', 'required_if:tax_regime,rus', Rule::in(['1', '2'])],
            'igv_rate_override' => ['nullable', 'numeric', 'min:0', 'max:18'],
        ]));

        return $this->estado();
    }

    public function certificado(Request $request): JsonResponse
    {
        $d = $request->validate([
            'certificado' => self::CERTIFICADO,
            'contrasena_certificado' => ['required', 'string', 'max:255'],
        ]);
        $this->servicio->actualizarCertificado($request->file('certificado'), $d['contrasena_certificado']);

        return $this->estado();
    }

    /** @param array<string, mixed> $extra */
    private function estado(array $extra = []): JsonResponse
    {
        $i = $this->servicio->integracion();
        $e = $this->context->require()->refresh();

        return response()->json(['data' => [
            'estado' => $i->estado,
            'api_base_url' => $i->api_base_url,
            'api_key' => $i->api_key ? '••••'.substr($i->api_key, -4) : null,
            'verificada_at' => $i->verificada_at?->toIso8601String(),
            'ultimo_error' => $i->ultimo_error,
            'sol_configurado' => $i->sol_configurado,
            'certificado_configurado' => $i->certificado_configurado,
            'cert_vence_at' => $i->cert_vence_at?->toDateString(),
            'gre_configurado' => $i->gre_configurado,
            'plan_api' => $i->plan_api,
            'uso_api' => $i->uso_api,
            'uso_api_at' => $i->uso_api_at?->toIso8601String(),
            'tasa_igv_vigente' => $i->tasa_igv_vigente === null ? null : (float) $i->tasa_igv_vigente,
            'entorno' => $e->entorno,
            'tax_regime' => $e->tax_regime,
            'nrus_categoria' => $e->nrus_categoria,
            'igv_rate_override' => $e->igv_rate_override === null ? null : (float) $e->igv_rate_override,
        ], ...$extra])->header('Cache-Control', 'no-store');
    }
}
