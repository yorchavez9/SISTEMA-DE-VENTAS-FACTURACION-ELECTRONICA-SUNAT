<?php

namespace App\Modules\Organizacion\Enums;

/**
 * Tipos de comprobante (Cat. 01) con serie en la API. Los nombres de API salen de POST /series.
 */
enum TipoSerie: string
{
    case Factura = '01';
    case Boleta = '03';
    case NotaCredito = '07';
    case NotaDebito = '08';
    case GuiaRemitente = '09';
    case Retencion = '20';
    case GuiaTransportista = '31';
    case Percepcion = '40';
    case LiquidacionCompra = '04';

    public function label(): string
    {
        return match ($this) {
            self::Factura => 'Factura',
            self::Boleta => 'Boleta de venta',
            self::NotaCredito => 'Nota de crédito',
            self::NotaDebito => 'Nota de débito',
            self::GuiaRemitente => 'Guía de remisión remitente',
            self::Retencion => 'Comprobante de retención',
            self::GuiaTransportista => 'Guía de remisión transportista',
            self::Percepcion => 'Comprobante de percepción',
            self::LiquidacionCompra => 'Liquidación de compra',
        };
    }

    /** Tipo a partir del nombre (o código) con que la API lista sus series. */
    public static function desdeApi(mixed $valor): ?self
    {
        foreach (self::cases() as $t) {
            if ($valor === $t->value || $valor === $t->nombreApi()) {
                return $t;
            }
        }

        return null;
    }

    public function nombreApi(): string
    {
        return match ($this) {
            self::Factura => 'factura',
            self::Boleta => 'boleta',
            self::NotaCredito => 'nota_credito',
            self::NotaDebito => 'nota_debito',
            self::GuiaRemitente => 'guia_remision',
            self::Retencion => 'retencion',
            self::GuiaTransportista => 'guia_transportista',
            self::Percepcion => 'percepcion',
            self::LiquidacionCompra => 'liquidacion_compra', // la API lo indica al validar POST /series
        };
    }

    /** Letras iniciales válidas. En notas, F/B indica el comprobante que modifican. */
    public function prefijos(): string
    {
        return match ($this) {
            self::Factura => 'F',
            self::Boleta => 'B',
            self::NotaCredito, self::NotaDebito => 'FB',
            self::GuiaRemitente => 'T',
            self::Retencion => 'R',
            self::GuiaTransportista => 'V',
            self::Percepcion => 'P',
            self::LiquidacionCompra => 'L',
        };
    }

    public function patron(): string
    {
        return '/^['.$this->prefijos().'][A-Z0-9]{3}$/';
    }

    /** Nuevo RUS: solo emite boletas (ni facturas, notas ni liquidaciones de compra). */
    public function permitidoEnRus(): bool
    {
        return ! in_array($this, [self::Factura, self::NotaCredito, self::NotaDebito, self::LiquidacionCompra], true);
    }
}
