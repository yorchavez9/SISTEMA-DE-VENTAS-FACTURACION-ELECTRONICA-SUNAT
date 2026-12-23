<?php

namespace App\Modules\Empresas\Services;

use App\Core\Tenancy\EmpresaContext;
use App\Integrations\SunatApi\Exceptions\ApiFacturacionException;
use App\Integrations\SunatApi\Resources\EmpresaApi;
use App\Integrations\SunatApi\ResultadoApi;
use App\Integrations\SunatApi\SunatApiFactory;
use App\Integrations\SunatApi\SunatApiResponse;
use App\Integrations\SunatApi\UrlGuard;
use App\Models\Empresa;
use App\Models\EmpresaIntegracion;
use App\Models\Serie;
use App\Models\Sucursal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Asistente de facturación electrónica de la empresa activa (plan §8.1).
 * Régimen y entorno: la API es la fuente de verdad (es quien emite), por eso primero se
 * cambian allí y solo si acepta se guardan localmente.
 */
final class ConfiguracionFacturacion
{
    public function __construct(
        private readonly EmpresaContext $context,
        private readonly SunatApiFactory $factory,
        private readonly UrlGuard $urlGuard,
    ) {}

    public function integracion(): EmpresaIntegracion
    {
        return EmpresaIntegracion::query()->firstOrFail();
    }

    /** Verifica las credenciales contra la API y solo entonces las guarda. */
    public function conectar(string $url, string $apiKey, string $apiSecret): void
    {
        $empresa = $this->context->require();
        $url = $this->urlGuard->validar($url);
        $perfil = ApiFacturacionException::exigir(
            (new EmpresaApi($this->factory->conCredenciales($empresa, $url, $apiKey, $apiSecret)))->perfil(),
        );
        $this->exigirMismoRuc($empresa, $perfil);

        $integracion = $this->guardarCredenciales($url, $apiKey, $apiSecret);
        $this->adoptarPerfil($empresa, $integracion, $perfil);
        $this->auditar('Conexión con la API verificada');
    }

    /**
     * Prueba la conexión guardada. Una caída temporal no invalida credenciales ya verificadas.
     *
     * @return array{conexion: array{ok: bool, mensaje: string}, sunat: array<string, mixed>|null}
     */
    public function probar(): array
    {
        $empresa = $this->context->require();
        $integracion = $this->integracion();
        $api = new EmpresaApi($this->factory->paraEmpresa($empresa, exigirVerificada: false));
        $perfil = $api->perfil();

        if (! $perfil->ok()) {
            $integracion->ultimo_error = $perfil->mensajeError();
            if ($perfil->resultado === ResultadoApi::Credenciales) {
                $integracion->estado = EmpresaIntegracion::ESTADO_ERROR;
            }
            $integracion->save();

            return ['conexion' => ['ok' => false, 'mensaje' => $perfil->mensajeError()], 'sunat' => null];
        }

        $this->exigirMismoRuc($empresa, $perfil);
        $integracion->fill(['estado' => EmpresaIntegracion::ESTADO_VERIFICADA, 'verificada_at' => now(), 'ultimo_error' => null]);
        $this->adoptarPerfil($empresa, $integracion, $perfil);

        $uso = $api->uso();
        if ($uso->ok()) {
            $integracion->update(['uso_api' => $uso->datos, 'uso_api_at' => now()]);
        }

        return ['conexion' => ['ok' => true, 'mensaje' => 'Conexión correcta.'], 'sunat' => $api->estadoSunat()];
    }

    /**
     * Registra la empresa en la API. Usuario/clave SOL, certificado y su contraseña no se guardan.
     *
     * @param  array<string, mixed>  $datos
     * @return array{api_key: string, api_secret: string}
     */
    public function registrar(array $datos, UploadedFile $certificado): array
    {
        $empresa = $this->context->require();
        $url = $this->urlGuard->validar($datos['api_base_url']);
        $vence = $this->vencimiento($certificado, $datos['contrasena_certificado']);

        $campos = [
            'ruc' => $empresa->ruc,
            'razon_social' => $empresa->razon_social,
            ...array_intersect_key($datos, array_flip([
                'direccion', 'ubigeo', 'departamento', 'provincia', 'distrito', 'sol_user', 'sol_pass',
                'contrasena_certificado', 'tax_regime', 'plan', 'entorno', 'client_id', 'client_secret',
            ])),
        ];

        $respuesta = (new EmpresaApi($this->factory->publico($empresa, $url)))->registrar($campos, $this->archivo($certificado));

        if ($respuesta->esReintentable()) {
            throw new ApiFacturacionException($respuesta, 'no se obtuvo una respuesta válida. El registro pudo haberse '
                .'completado: antes de repetirlo, use "Recuperar credenciales".');
        }
        ApiFacturacionException::exigir($respuesta);
        $credenciales = $this->extraerCredenciales($respuesta);

        DB::transaction(function () use ($empresa, $url, $credenciales, $datos, $vence): void {
            $this->guardarCredenciales($url, $credenciales['api_key'], $credenciales['api_secret'])->update([
                'sol_configurado' => true,
                'certificado_configurado' => true,
                'cert_vence_at' => $vence,
                'gre_configurado' => filled($datos['client_id'] ?? null) && filled($datos['client_secret'] ?? null),
                'plan_api' => $datos['plan'],
            ]);
            $empresa->update(array_intersect_key($datos, array_flip([
                'direccion', 'ubigeo', 'departamento', 'provincia', 'distrito', 'tax_regime', 'entorno',
            ])));
        });
        $this->auditar('Empresa registrada en la API de facturación');

        return $credenciales;
    }

    /** @return array{api_key: string, api_secret: string} */
    public function regenerarCredenciales(): array
    {
        $empresa = $this->context->require();
        $respuesta = ApiFacturacionException::exigir(
            (new EmpresaApi($this->factory->paraEmpresa($empresa)))->regenerarCredenciales(),
        );

        try {
            $credenciales = $this->extraerCredenciales($respuesta);
        } catch (ApiFacturacionException $e) {
            // Las anteriores ya no sirven.
            $this->integracion()->update(['estado' => EmpresaIntegracion::ESTADO_ERROR, 'ultimo_error' => $e->getMessage()]);
            throw $e;
        }

        $this->guardarCredenciales($this->integracion()->api_base_url, $credenciales['api_key'], $credenciales['api_secret']);
        $this->auditar('Credenciales de la API regeneradas');

        return $credenciales;
    }

    public function solicitarRecuperacion(string $url): void
    {
        $empresa = $this->context->require();
        ApiFacturacionException::exigir(
            (new EmpresaApi($this->factory->publico($empresa, $url)))->solicitarRecuperacion($empresa->ruc),
        );
        $this->auditar('Recuperación de credenciales solicitada');
    }

    /** @return array{api_key: string, api_secret: string} */
    public function verificarRecuperacion(string $url, string $token): array
    {
        $empresa = $this->context->require();
        $respuesta = ApiFacturacionException::exigir(
            (new EmpresaApi($this->factory->publico($empresa, $url)))->verificarRecuperacion($token),
        );
        $credenciales = $this->extraerCredenciales($respuesta);

        // El token pudo pertenecer a otra empresa: conectar() comprueba el RUC antes de guardar.
        $this->conectar($url, $credenciales['api_key'], $credenciales['api_secret']);
        $this->auditar('Credenciales de la API recuperadas');

        return $credenciales;
    }

    /** @param array{entorno: string, client_id?: ?string, client_secret?: ?string} $datos */
    public function actualizarSunat(array $datos): void
    {
        $empresa = $this->context->require();
        $payload = array_filter($datos, fn ($v) => filled($v));
        ApiFacturacionException::exigir((new EmpresaApi($this->factory->actual()))->actualizar($payload));

        $empresa->update(['entorno' => $datos['entorno']]);
        if (isset($payload['client_id'], $payload['client_secret'])) {
            $this->integracion()->update(['gre_configurado' => true]);
        }
        $this->auditar('Datos SUNAT actualizados', ['entorno' => $datos['entorno'], 'credenciales_gre' => isset($payload['client_id'])]);
    }

    /**
     * Usuario secundario SOL con el que la API firma y envía a SUNAT. Va directo a la API: aquí no se guarda
     * ni el usuario ni la clave. Sin clave, la API conserva la que tenía.
     */
    public function actualizarSol(string $usuario, ?string $clave): void
    {
        $payload = array_filter(['sol_user' => $usuario, 'sol_pass' => $clave], fn ($v) => filled($v));
        ApiFacturacionException::exigir((new EmpresaApi($this->factory->actual()))->actualizar($payload));
        $this->integracion()->update(['sol_configurado' => true]);
        $this->auditar('Usuario secundario SOL actualizado', ['clave_cambiada' => filled($clave)]);
    }

    /** URL a la que la API avisa los cambios de estado de los comprobantes. */
    public function actualizarWebhook(string $url): void
    {
        ApiFacturacionException::exigir((new EmpresaApi($this->factory->actual()))->actualizar(['url_webhook' => $url]));
        $this->auditar('Webhook de la API actualizado');
    }

    /**
     * Lo que la API tiene hoy de la empresa y el sistema no guarda (usuario SOL, webhook, certificado...).
     * Solo datos que no son secretos: de las claves, únicamente si están cargadas.
     *
     * @return array<string, mixed>
     */
    public function perfilApi(): array
    {
        $perfil = ApiFacturacionException::exigir((new EmpresaApi($this->factory->actual()))->perfil());
        $campo = fn (string $c) => $this->campoPerfil($perfil, $c);

        return [
            'sol_user' => $campo('sol_user'),
            'tiene_sol_pass' => (bool) $campo('tiene_sol_pass'),
            'tiene_client_secret' => (bool) $campo('tiene_client_secret'),
            'tiene_certificado' => (bool) $campo('tiene_certificado'),
            'webhook_url' => $campo('webhook_url'),
            'documentos_este_mes' => $campo('documentos_este_mes'),
            'max_documentos_mes' => $campo('max_documentos_mes'),
        ];
    }

    /** @param array{tax_regime: string, nrus_categoria?: ?string, igv_rate_override?: int|float|string|null} $datos */
    public function actualizarRegimen(array $datos): void
    {
        $empresa = $this->context->require();
        $esRus = $datos['tax_regime'] === 'rus';
        $override = $datos['igv_rate_override'] ?? null;
        $override = $esRus || $override === null ? null : (float) $override;
        $local = [
            'tax_regime' => $datos['tax_regime'],
            'nrus_categoria' => $esRus ? $datos['nrus_categoria'] : null,
            'igv_rate_override' => $override,
        ];

        $payload = ['tax_regime' => $local['tax_regime']];
        if ($esRus) {
            $payload['nrus_categoria'] = $local['nrus_categoria'];
        }
        // Solo se envía si cambia: el valor null para "quitar" la tasa no está documentado.
        $actual = $empresa->igv_rate_override === null ? null : (float) $empresa->igv_rate_override;
        if ($override !== $actual) {
            $payload['igv_rate_override'] = $override;
        }

        $api = new EmpresaApi($this->factory->actual());
        ApiFacturacionException::exigir($api->actualizar($payload));
        $empresa->update($local);

        // Relee la tasa vigente calculada por la API.
        $perfil = $api->perfil();
        if ($perfil->ok()) {
            $this->adoptarPerfil($empresa, $this->integracion(), $perfil);
        }
    }

    public function actualizarCertificado(UploadedFile $certificado, string $contrasena): void
    {
        $vence = $this->vencimiento($certificado, $contrasena);
        ApiFacturacionException::exigir(
            (new EmpresaApi($this->factory->actual()))->certificado($this->archivo($certificado), $contrasena),
        );
        $this->integracion()->update(['certificado_configurado' => true, 'cert_vence_at' => $vence]);
        $this->auditar('Certificado digital actualizado', ['vence' => $vence]);
    }

    private function guardarCredenciales(string $url, string $apiKey, string $apiSecret): EmpresaIntegracion
    {
        $integracion = $this->integracion();

        // Otra instalación de la API tiene otros identificadores: hay que volver a sincronizar.
        if ($integracion->api_base_url !== null && $integracion->api_base_url !== $url) {
            Sucursal::query()->update(['api_sucursal_id' => null, 'api_error' => null]);
            Serie::query()->update(['api_serie_id' => null, 'api_error' => null]);
        }

        $integracion->update([
            'api_base_url' => $url, 'api_key' => $apiKey, 'api_secret' => $apiSecret,
            'estado' => EmpresaIntegracion::ESTADO_VERIFICADA, 'verificada_at' => now(), 'ultimo_error' => null,
        ]);

        return $integracion;
    }

    /**
     * La colección indica que devuelve api_key + api_secret, pero no en qué nivel de `datos`.
     *
     * @return array{api_key: string, api_secret: string}
     */
    private function extraerCredenciales(SunatApiResponse $respuesta): array
    {
        $halladas = [];
        $datos = $respuesta->datos ?? [];
        array_walk_recursive($datos, function (mixed $valor, string|int $clave) use (&$halladas): void {
            if (in_array($clave, ['api_key', 'api_secret'], true) && is_string($valor) && $valor !== '') {
                $halladas[$clave] ??= $valor;
            }
        });

        if (! isset($halladas['api_key'], $halladas['api_secret'])) {
            throw new ApiFacturacionException($respuesta, 'la operación se completó, pero la respuesta no incluyó las credenciales. Use "Recuperar credenciales".');
        }

        return ['api_key' => $halladas['api_key'], 'api_secret' => $halladas['api_secret']];
    }

    private function exigirMismoRuc(Empresa $empresa, SunatApiResponse $perfil): void
    {
        $ruc = $this->campoPerfil($perfil, 'ruc');

        if ((string) $ruc !== $empresa->ruc) {
            throw ValidationException::withMessages(['api_key' => $ruc
                ? "Las credenciales pertenecen al RUC {$ruc}, no a {$empresa->ruc}."
                : 'La API no informó el RUC de las credenciales; no se puede verificar que sean de esta empresa.']);
        }
    }

    private function adoptarPerfil(Empresa $empresa, EmpresaIntegracion $integracion, SunatApiResponse $perfil): void
    {
        $regimen = $this->campoPerfil($perfil, 'tax_regime');
        $entorno = $this->campoPerfil($perfil, 'entorno');
        $categoria = (string) $this->campoPerfil($perfil, 'nrus_categoria');
        $tasa = $this->campoPerfil($perfil, 'tasa_igv_vigente');

        if (in_array($regimen, ['general', 'rer', 'mype', 'rus'], true)) {
            $empresa->tax_regime = $regimen;
            if ($regimen !== 'rus') {
                $empresa->nrus_categoria = null;
            } elseif (in_array($categoria, ['1', '2'], true)) {
                $empresa->nrus_categoria = $categoria;
            }
        }
        if (in_array($entorno, ['beta', 'production'], true)) {
            $empresa->entorno = $entorno;
        }
        $empresa->save();

        if (is_numeric($tasa)) {
            $integracion->tasa_igv_vigente = $tasa;
        }
        $integracion->save();
    }

    private function campoPerfil(SunatApiResponse $perfil, string $campo): mixed
    {
        return $perfil->dato($campo) ?? $perfil->dato("empresa.{$campo}");
    }

    /** @return array{contenido: string, nombre: string} */
    private function archivo(UploadedFile $archivo): array
    {
        return ['contenido' => $archivo->getContent(), 'nombre' => $archivo->getClientOriginalName()];
    }

    /**
     * Fecha de vencimiento del .pfx. Los certificados con cifrado antiguo (RC2) no se pueden
     * leer con OpenSSL 3: en ese caso devuelve null y es la API quien valida.
     */
    private function vencimiento(UploadedFile $certificado, string $contrasena): ?string
    {
        $partes = [];
        if (! @openssl_pkcs12_read($certificado->getContent(), $partes, $contrasena)) {
            return null;
        }

        $hasta = openssl_x509_parse($partes['cert'])['validTo_time_t'] ?? null;
        if ($hasta === null) {
            return null;
        }
        if ($hasta < time()) {
            throw ValidationException::withMessages(['certificado' => 'El certificado está vencido.']);
        }

        return date('Y-m-d', $hasta);
    }

    /** @param array<string, mixed> $propiedades */
    private function auditar(string $descripcion, array $propiedades = []): void
    {
        activity('facturacion')->performedOn($this->context->require())->withProperties($propiedades)->log($descripcion);
    }
}
