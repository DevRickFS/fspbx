<?php

namespace App\Services\CallTranscription;

final class CallChannelSpeakers
{
    /**
     * Map a zero-based audio channel index to the speaker label used in transcripts.
     * Channel 0 (left) is always A and channel 1 (right) is always B.
     */
    public static function labelForChannel(int $index): string
    {
        return $index === 0 ? 'A' : 'B';
    }
}
