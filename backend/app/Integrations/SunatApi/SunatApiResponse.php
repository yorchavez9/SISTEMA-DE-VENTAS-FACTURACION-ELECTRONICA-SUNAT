<?php

namespace App\Integrations\SunatApi;

/**
 * Respuesta normalizada: { estado, mensaje, datos, meta, errores } (formato de la colección).
 */
final class SunatApiResponse
{
    /**
     * @param  array<string, mixed>|list<mixed>|null  $datos
     * @param  array<string, mixed>|null  $meta
     * @param  array<string, mixed>|null  $errores
     */
    public function __construct(
        public readonly ResultadoApi $resultado,
        public readonly ?int $status,
        public readonly ?string $mensaje,
        public readonly ?array $datos,
        public readonly ?array $meta,
        public readonly ?array $errores,
        public readonly string $cuerpo,
        public readonly string $correlationId,
        public readonly ?string $contentType = null,
    ) {}

    public function ok(): bool
    {
        return $this->resultado === ResultadoApi::Ok;
    }

    public function esReintentable(): bool
    {
        return $this->resultado->esReintentable();
    }

    public function dato(string $clave, mixed $default = null): mixed
    {
        return data_get($this->datos, $clave, $default);
    }

    public function mensajeError(): string
    {
        if ($this->mensaje) {
            return $this->mensaje;
        }

        return match ($this->resultado) {
            ResultadoApi::Credenciales => 'Credenciales de la API inválidas o sin permisos.',
            ResultadoApi::Transitorio => 'La API de facturación no está disponible. Se reintentará.',
            ResultadoApi::Cupo => 'Se alcanzó el límite del plan de la API de facturación.',
            ResultadoApi::NoEncontrado => 'Recurso no encontrado en la API de facturación.',
            default => 'Error en la API de facturación.',
        };
    }
}
