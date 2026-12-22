<?php

namespace App\Modules\Ventas\Mail;

use App\Models\Comprobante;
use App\Models\Empresa;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Comprobante electrónico para el cliente, con los archivos que guarda la API (PDF y, si existen, XML y CDR). */
final class ComprobanteMail extends Mailable
{
    /** @param array<string, array{0: string, 1: string}> $archivos nombre => [contenido, tipo MIME] */
    public function __construct(public readonly Comprobante $comprobante, public readonly Empresa $empresa, private readonly array $archivos) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "{$this->comprobante->numero} - {$this->empresa->razon_social}",
            // Las respuestas van a la empresa, no a la plataforma.
            replyTo: $this->empresa->email ? [new Address($this->empresa->email, $this->empresa->razon_social)] : [],
        );
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.comprobante');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return array_values(array_map(
            fn (string $nombre, array $a) => Attachment::fromData(fn () => $a[0], $nombre)->withMime($a[1]),
            array_keys($this->archivos), $this->archivos,
        ));
    }
}
