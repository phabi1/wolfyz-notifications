<?php

namespace App\Mail;

interface Transport
{
    /**
     * @param Attachment[] $attachments
     *
     * @throws \Throwable when the email was not accepted (retried later)
     */
    public function send(Email $email, array $attachments): void;
}
