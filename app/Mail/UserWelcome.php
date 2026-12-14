<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class UserWelcome extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        #[\SensitiveParameter] public ?string $plainPassword,
        // Instead of a password: the link to choose one (a user created during RügerTek support, docs/operations/support-access.md#users).
        #[\SensitiveParameter] public ?string $setPasswordUrl = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('admin.welcome_email_subject', ['app' => config('app.name')]),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.user-welcome',
            with: [
                'user' => $this->user,
                'plainPassword' => $this->plainPassword,
                'setPasswordUrl' => $this->setPasswordUrl,
                'forgotPasswordUrl' => route('admin.password.request'),
                'loginUrl' => route('admin.login'),
                'appName' => config('app.name'),
            ],
        );
    }
}
