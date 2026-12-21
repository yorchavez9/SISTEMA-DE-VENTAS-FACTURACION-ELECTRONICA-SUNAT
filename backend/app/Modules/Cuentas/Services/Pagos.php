<?php

namespace App\Modules\Cuentas\Services;

use App\Models\CajaMovimiento;
use App\Models\Compra;
use App\Models\User;
use App\Modules\Caja\Services\Tesoreria;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Lo que se debe a los proveedores. Como en Cobranzas, el saldo se calcula: total menos lo pagado en caja. */
final class Pagos
{
    public function __construct(private readonly Tesoreria $tesoreria) {}

    /** @return Builder<Compra> compras con saldo; agrega pagado */
    public function pendientes(): Builder
    {
        $compras = Compra::query()->select('compras.*')->where('estado', 'registrada')
            ->selectRaw("(select coalesce(sum(case when m.tipo = 'egreso' then m.monto else -m.monto end), 0) from caja_movimientos m where m.compra_id = compras.id) as pagado");

        // Medio céntimo de margen: SQLite suma con decimales binarios.
        return Compra::query()->fromSub($compras, 'compras')->whereRaw('total - pagado > 0.005');
    }

    /** @return array{total: string, vencido: string, documentos: int, proveedores: int, tramos: array<string, string>} */
    public function resumen(): array
    {
        $q = $this->pendientes()->toBase()->selectRaw('count(*) as documentos, count(distinct tercero_id) as proveedores, coalesce(sum(total - pagado), 0) as total');
        foreach ([0, 30, 60] as $dias) {
            $q->selectRaw("coalesce(sum(case when fecha_vencimiento < ? then total - pagado else 0 end), 0) as v{$dias}", [today()->subDays($dias)->toDateString()]);
        }
        $f = $q->first();
        $n = fn (string $campo) => Cobranzas::soles($f->{$campo});

        return [
            'total' => (string) $n('total'), 'vencido' => (string) $n('v0'), 'documentos' => (int) $f->documentos, 'proveedores' => (int) $f->proveedores,
            'tramos' => [
                'por_vencer' => (string) $n('total')->minus($n('v0')), '1_30' => (string) $n('v0')->minus($n('v30')),
                '31_60' => (string) $n('v30')->minus($n('v60')), 'mas_60' => (string) $n('v60'),
            ],
        ];
    }

    public function saldo(Compra $c): BigDecimal
    {
        return array_reduce($this->tesoreria->pagado($c), fn (BigDecimal $s, BigDecimal $m) => $s->minus($m), BigDecimal::of($c->total))->toScale(2);
    }

    public function pagar(int $id, string $metodo, string $monto, ?string $referencia, User $user): CajaMovimiento
    {
        return DB::transaction(function () use ($id, $metodo, $monto, $referencia, $user): CajaMovimiento {
            $c = Compra::query()->lockForUpdate()->findOrFail($id);
            abort_unless($c->estado === 'registrada', 422, 'Esta compra está anulada.');
            $saldo = $this->saldo($c);
            if ($saldo->isLessThan($monto)) {
                throw ValidationException::withMessages(['monto' => "Solo se debe S/ {$saldo}."]);
            }

            return $this->tesoreria->registrarPago($c, $metodo, BigDecimal::of($monto), $referencia, $user, 'metodo');
        }, 3);
    }
}
