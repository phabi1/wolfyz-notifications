<?php

namespace App\Mail;

use PHPMailer\PHPMailer\PHPMailer;

final class SmtpTransport implements Transport
{
    /**
     * @param array{email?: string, name?: string} $from
     * @param array{host?: string, port?: int|string, username?: string, password?: string, encryption?: string} $smtp
     */
    public function __construct(private array $from, private array $smtp)
    {
    }

    public function send(Email $email, array $attachments): void
    {
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = (string) ($this->smtp['host'] ?? 'localhost');
        $mail->Port = (int) ($this->smtp['port'] ?? 25);
        $mail->Timeout = 20;
        $username = (string) ($this->smtp['username'] ?? '');
        $password = (string) ($this->smtp['password'] ?? '');
        if ($username !== '' && $password !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = $username;
            $mail->Password = $password;
        }
        $encryption = (string) ($this->smtp['encryption'] ?? '');
        $mail->SMTPSecure = $encryption;
        // No STARTTLS attempt when no encryption is asked (local mail catchers)
        $mail->SMTPAutoTLS = $encryption !== '';

        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->setFrom((string) ($this->from['email'] ?? ''), (string) ($this->from['name'] ?? ''));
        $mail->addAddress($email->toEmail, (string) $email->toName);
        if ($email->replyTo !== null) {
            $mail->addReplyTo($email->replyTo['email'], $email->replyTo['name'] ?? '');
        }
        foreach ($email->cc as $address) {
            $mail->addCC($address);
        }
        foreach ($email->bcc as $address) {
            $mail->addBCC($address);
        }
        foreach ($attachments as $attachment) {
            $mail->addStringAttachment($attachment->content, $attachment->filename, PHPMailer::ENCODING_BASE64, $attachment->contentType);
        }

        $mail->Subject = $email->subject;
        if ($email->html !== null && $email->html !== '') {
            $mail->isHTML(true);
            $mail->Body = $email->html;
            $mail->AltBody = (string) $email->text;
        } else {
            $mail->isHTML(false);
            $mail->Body = (string) $email->text;
        }

        $mail->send();
    }
}
