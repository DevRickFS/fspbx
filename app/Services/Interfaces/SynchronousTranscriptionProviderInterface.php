<?php

namespace App\Services\Interfaces;

use App\Models\CDR;

interface SynchronousTranscriptionProviderInterface extends TranscriptionProviderInterface
{
    /**
     * Preflight eligibility check before any network access or audio download.
     *
     * Returns ['eligible' => bool] or
     * ['eligible' => false, 'category' => string, 'reason' => string, 'message' => string].
     */
    public function eligibilityFor(CDR $cdr): array;
}
