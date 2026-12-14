<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class NewsletterEdition extends Mailable
{
    public function __construct(
        public array $edition,
        public string $language,
        #[\SensitiveParameter] public ?string $unsubscribe = null,
        public bool $sandbox = false,
    ) {
        $this->locale($language);
    }

    public function envelope(): Envelope
    {
        $subject = (string) ($this->edition['copy']['subject'] ?? __('newsletter.title', [], $this->language));

        return new Envelope(subject: ($this->sandbox ? '[SANDBOX] ' : '').$subject);
    }

    public function content(): Content
    {
        return new Content(view: 'newsletter.mail.html', text: 'newsletter.mail.text');
    }
}
