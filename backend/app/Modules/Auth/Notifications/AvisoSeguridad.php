<?php

namespace App\Modules\Auth\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Aviso al correo del usuario cuando cambia algo de su acceso: si no fue él, se entera a tiempo. */
final class AvisoSeguridad extends Notification
{
    public function __construct(private readonly string $asunto, private readonly string $detalle) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject($this->asunto)->greeting("Hola, {$notifiable->name}")
            ->line($this->detalle)
            ->line('Si no fue usted, cambie su contraseña de inmediato desde «¿La olvidó?» y avise al administrador de su cuenta.')
            ->salutation(config('app.name'));
    }
}
