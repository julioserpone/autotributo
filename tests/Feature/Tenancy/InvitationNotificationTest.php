<?php

declare(strict_types=1);

use App\Domain\Tenancy\Notifications\InvitationNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Notification;

it('envía la invitación por correo con el enlace del token', function (): void {
    Notification::fake();

    $notifiable = new AnonymousNotifiable;
    $notifiable->routes['mail'] = 'invitado@example.com';

    $notification = new InvitationNotification(
        token: 'token-123',
        tenantName: 'Estudio Contable',
        inviterName: 'Ana Contadora',
        inviterEmail: 'ana@example.com',
    );

    expect($notification->via($notifiable))->toBe(['mail']);

    $message = $notification->toMail($notifiable);

    expect($message)->toBeInstanceOf(MailMessage::class)
        ->and($message->subject)->toBe('Invitación')
        ->and($message->viewData)
        ->toMatchArray([
            'tenantName' => 'Estudio Contable',
            'inviterName' => 'Ana Contadora',
            'inviterEmail' => 'ana@example.com',
        ])
        ->and($message->viewData['url'])->toContain('accept-invitation?token=token-123');
});
