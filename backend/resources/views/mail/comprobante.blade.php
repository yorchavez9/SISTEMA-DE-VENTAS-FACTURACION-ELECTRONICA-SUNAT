<x-mail::message>
# {{ $comprobante->numero }}

Estimado cliente, {{ $empresa->razon_social }} (RUC {{ $empresa->ruc }}) le envía su comprobante electrónico.

- Fecha de emisión: {{ $comprobante->fecha_emision->format('d/m/Y') }}
- Total: {{ $comprobante->moneda === 'USD' ? 'US$' : 'S/' }} {{ number_format((float) $comprobante->total, 2) }}

Adjuntamos la representación impresa (PDF) y, cuando corresponde, el XML y la constancia de recepción de SUNAT (CDR).

Gracias por su preferencia.<br>
{{ $empresa->nombre_comercial ?: $empresa->razon_social }}
</x-mail::message>
