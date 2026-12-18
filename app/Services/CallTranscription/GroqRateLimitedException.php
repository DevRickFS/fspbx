<?php

namespace App\Services\CallTranscription;

use RuntimeException;

class GroqRateLimitedException extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds)
    {
        parent::__construct('Groq transcription rate limit reached.');
    }

    public function getRetryAfterSeconds(): int
    {
        return $this->retryAfterSeconds;
    }
}
