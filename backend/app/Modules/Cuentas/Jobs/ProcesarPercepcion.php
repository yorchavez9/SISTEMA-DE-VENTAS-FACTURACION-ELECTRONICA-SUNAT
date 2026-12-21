<?php

namespace App\Modules\Cuentas\Jobs;

use App\Models\Percepcion;
use App\Modules\Cuentas\Services\EmisorPercepcion;

final class ProcesarPercepcion extends ProcesarComprobanteTributario
{
    public function __construct(public readonly int $empresaId, public readonly int $percepcionId) {}

    protected function id(): int
    {
        return $this->percepcionId;
    }

    protected function empresa(): int
    {
        return $this->empresaId;
    }

    protected function buscar(): ?Percepcion
    {
        return Percepcion::query()->with('comprobante')->find($this->percepcionId);
    }

    protected function emisor(): EmisorPercepcion
    {
        return app(EmisorPercepcion::class);
    }
}
