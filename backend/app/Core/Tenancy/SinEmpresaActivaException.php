<?php

namespace App\Core\Tenancy;

use RuntimeException;

final class SinEmpresaActivaException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('No hay una empresa activa en el contexto.');
    }
}
