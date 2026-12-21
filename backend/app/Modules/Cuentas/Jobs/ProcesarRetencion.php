<?php

namespace App\Modules\Cuentas\Jobs;

use App\Models\Retencion;
use App\Modules\Cuentas\Services\EmisorRetencion;

final class ProcesarRetencion extends ProcesarComprobanteTributario
{
    public function __construct(public readonly int $empresaId, public readonly int $retencionId) {}

    protected function id(): int
    {
        return $this->retencionId;
    }

    protected function empresa(): int
    {
        return $this->empresaId;
    }

    protected function buscar(): ?Retencion
    {
        return Retencion::query()->with('compra')->find($this->retencionId);
    }

    protected function emisor(): EmisorRetencion
    {
        return app(EmisorRetencion::class);
    }
}
