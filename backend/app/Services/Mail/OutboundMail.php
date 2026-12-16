<?php

namespace App\Services\Mail;

final readonly class OutboundMail
{
    /** @param list<string> $ccEmails */
    public function __construct(public string $id, public string $fromEmail, public string $fromName, public string $toEmail, public string $subject, public string $text, public ?string $html = null, public ?\Closure $beforeSend = null, public array $ccEmails = []) {}
}
