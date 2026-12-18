<?php

namespace App\Services\CallTranscription;

use RuntimeException;

class GroqAudioTooLargeException extends RuntimeException
{
    public function __construct(string $message = 'Audio exceeds the maximum allowed size.')
    {
        parent::__construct($message);
    }
}
