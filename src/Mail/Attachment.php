<?php

namespace App\Mail;

final class Attachment
{
    public function __construct(
        public readonly string $filename,
        public readonly string $contentType,
        public readonly string $content,
    ) {
    }
}
