<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ApprovalRequestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $viewData
     */
    public function __construct(
        public User $user,
        public string $subjectText,
        public string $viewName,
        public $viewData = [],
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectText,
        );
    }

    public function content(): Content
    {
        /** @var view-string $view */
        $view = $this->viewName;

        return new Content(
            view: $view,
            with: array_merge($this->viewData, [
                'user' => $this->user,
                'locale' => $this->user->preferredLocale(),
                'subjectText' => $this->subjectText,
            ]),
        );
    }
}
