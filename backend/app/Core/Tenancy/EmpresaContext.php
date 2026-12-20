<?php

namespace App\Core\Tenancy;

use App\Models\Empresa;
use Spatie\Permission\PermissionRegistrar;

/**
 * Empresa activa de la petición o del job en curso.
 * Todo acceso a datos de negocio depende de este contexto (ver EmpresaScope).
 */
final class EmpresaContext
{
    private ?Empresa $empresa = null;

    public function set(Empresa $empresa): void
    {
        $this->empresa = $empresa;
        app(PermissionRegistrar::class)->setPermissionsTeamId($empresa->id);
    }

    public function clear(): void
    {
        $this->empresa = null;
        app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    }

    public function has(): bool
    {
        return $this->empresa !== null;
    }

    public function id(): ?int
    {
        return $this->empresa?->id;
    }

    public function empresa(): ?Empresa
    {
        return $this->empresa;
    }

    public function require(): Empresa
    {
        return $this->empresa ?? throw new SinEmpresaActivaException;
    }

    /**
     * Ejecuta un callback dentro del contexto de otra empresa y restaura el anterior.
     */
    public function run(Empresa $empresa, callable $callback): mixed
    {
        $anterior = $this->empresa;
        $this->set($empresa);

        try {
            return $callback($empresa);
        } finally {
            $anterior ? $this->set($anterior) : $this->clear();
        }
    }
}
