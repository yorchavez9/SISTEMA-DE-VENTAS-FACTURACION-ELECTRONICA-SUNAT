<?php

namespace App\Modules\Empresas\Http\Controllers;

use App\Core\Tenancy\EmpresaContext;
use App\Http\Controllers\Controller;
use App\Integrations\SunatApi\Resources\EmpresaApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Models\EmpresaIntegracion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Datos de la empresa activa. Si la API está conectada, también se actualizan allí (salen en el PDF). */
final class EmpresaController extends Controller
{
    private const CAMPOS_API = [
        'razon_social', 'nombre_comercial', 'direccion', 'ubigeo', 'departamento', 'provincia', 'distrito',
        'mensaje_agradecimiento',
    ];

    public function __construct(
        private readonly EmpresaContext $context,
        private readonly SunatApiFactory $factory,
    ) {}

    public function show(): JsonResponse
    {
        return $this->respuesta();
    }

    public function update(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'razon_social' => ['required', 'string', 'max:200'],
            'nombre_comercial' => ['nullable', 'string', 'max:200'],
            'direccion' => ['required', 'string', 'max:250'],
            'ubigeo' => ['required', 'digits:6'],
            'departamento' => ['required', 'string', 'max:60'],
            'provincia' => ['required', 'string', 'max:60'],
            'distrito' => ['required', 'string', 'max:60'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:150'],
            'mensaje_agradecimiento' => ['nullable', 'string', 'max:250'],
            'es_agente_retencion' => ['required', 'boolean'],
            'es_agente_percepcion' => ['required', 'boolean'],
            'cuenta_detracciones' => ['nullable', 'string', 'regex:/^[0-9-]{8,30}$/'],
            'boleta_envio_default' => ['required', Rule::in(['individual', 'resumen'])],
            'envio_diferido' => ['required', 'boolean'],
        ]);

        $empresa = $this->context->require();
        $empresa->update($datos);

        $payload = array_filter($empresa->only(self::CAMPOS_API), fn ($v) => filled($v));
        if ($empresa->telefono) {
            $payload['telefonos'] = [$empresa->telefono];
        }
        if ($empresa->email) {
            $payload['emails'] = [$empresa->email];
        }

        return $this->respuesta($this->enApi(fn (EmpresaApi $api) => $api->actualizar($payload)));
    }

    public function subirLogo(Request $request): JsonResponse
    {
        $request->validate(['logo' => ['required', 'image', 'mimes:png,jpg,jpeg', 'max:2048']]);
        $empresa = $this->context->require();
        $archivo = $request->file('logo');
        $anterior = $empresa->logo_path;

        $ruta = $archivo->store("empresas/{$empresa->uuid}/logo");
        abort_if($ruta === false, 500, 'No se pudo guardar el logo.');
        $empresa->update(['logo_path' => $ruta]);
        if ($anterior) {
            Storage::delete($anterior);
        }

        return $this->respuesta($this->enApi(fn (EmpresaApi $api) => $api->logo([
            'contenido' => $archivo->getContent(), 'nombre' => $archivo->hashName(),
        ])));
    }

    /** Icono del sidebar y de la pestaña. Solo vive aquí: no se envía a la API de facturación. */
    public function subirIcono(Request $request): JsonResponse
    {
        $request->validate(
            ['icono' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:1024', 'dimensions:min_width=32,min_height=32']],
            ['icono.dimensions' => 'El icono debe medir al menos 32 × 32 píxeles.'],
        );
        $empresa = $this->context->require();
        $anterior = $empresa->icono_path;

        $ruta = $request->file('icono')->store("empresas/{$empresa->uuid}/icono");
        abort_if($ruta === false, 500, 'No se pudo guardar el icono.');
        $empresa->update(['icono_path' => $ruta]);
        if ($anterior) {
            Storage::delete($anterior);
        }

        return $this->respuesta();
    }

    public function icono(): StreamedResponse
    {
        $ruta = $this->context->require()->icono_path;
        abort_unless($ruta && Storage::exists($ruta), 404);

        return Storage::response($ruta, headers: ['Cache-Control' => 'private, max-age=86400']);
    }

    public function eliminarIcono(): JsonResponse
    {
        $empresa = $this->context->require();
        if ($empresa->icono_path) {
            Storage::delete($empresa->icono_path);
            $empresa->update(['icono_path' => null]);
        }

        return $this->respuesta();
    }

    public function logo(): StreamedResponse
    {
        $ruta = $this->context->require()->logo_path;
        abort_unless($ruta && Storage::exists($ruta), 404);

        return Storage::response($ruta, headers: ['Cache-Control' => 'private, no-cache']);
    }

    /**
     * @param  callable(EmpresaApi): SunatApiResponse  $llamada
     * @return array{ok: bool, mensaje: ?string}|null null = API no conectada
     */
    private function enApi(callable $llamada): ?array
    {
        if (! EmpresaIntegracion::query()->first()?->estaVerificada()) {
            return null;
        }
        $r = $llamada(new EmpresaApi($this->factory->actual()));

        return ['ok' => $r->ok(), 'mensaje' => $r->ok() ? null : $r->mensajeError()];
    }

    /** @param array{ok: bool, mensaje: ?string}|null $sincronizacion */
    private function respuesta(?array $sincronizacion = null): JsonResponse
    {
        $empresa = $this->context->require()->refresh();

        return response()->json([
            'data' => [
                ...$empresa->only([
                    'id', 'ruc', ...self::CAMPOS_API, 'telefono', 'email', 'es_agente_retencion', 'es_agente_percepcion',
                    'cuenta_detracciones', 'boleta_envio_default', 'envio_diferido', 'moneda_base',
                ]),
                'tiene_logo' => filled($empresa->logo_path),
                'tiene_icono' => filled($empresa->icono_path),
            ],
            'sincronizacion' => $sincronizacion,
        ]);
    }
}
