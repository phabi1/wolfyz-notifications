<?php

namespace App\Mail;

/**
 * Sends nothing: writes the email to the PHP error log (development).
 */
final class LogTransport implements Transport
{
    public function send(Email $email, array $attachments): void
    {
        error_log(sprintf(
            '[notifications] email #%d to %s: %s (%d attachment(s))',
            $email->id,
            $email->toEmail,
            $email->subject,
            count($attachments),
        ));
    }
}
