<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use App\Models\CallTranscription;
use Illuminate\Support\Facades\Redis;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use App\Services\CallTranscription\CallTranscriptionService;
use App\Services\CallTranscription\GroqRateLimitedException;
use Carbon\Carbon;
use Exception;

class TranscribeCdrJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public string $xmlCdrUuid;
    public ?string $domainUuid;
    public array $overrides;
    public ?int $retryDeadline = null;

    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */

    public $tries   = 10;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var int
     */
    public $backoff = [30, 60, 120, 300, 1800, 3600];

    /**
     * The maximum number of unhandled exceptions to allow before failing.
     *
     * @var int
     */
    public $maxExceptions = 3;

    /**
     * The number of seconds the job can run before timing out.
     *
     * @var int
     */
    public $timeout = 120;

    /**
     * Indicate if the job should be marked as failed on timeout.
     *
     * @var bool
     */
    public $failOnTimeout = true;


    /**
     * Delete the job if its models no longer exist.
     *
     * @var bool
     */
    public $deleteWhenMissingModels = true;


    public function __construct(string $xmlCdrUuid, ?string $domainUuid = null, array $overrides = [])
    {
        $this->xmlCdrUuid = $xmlCdrUuid;
        $this->domainUuid = $domainUuid;
        $this->overrides  = $overrides;
        $this->onQueue('transcriptions');

        try {
            if (app(CallTranscriptionService::class)->currentProviderKey($domainUuid) === 'groq') {
                $this->timeout = 80;
                $this->retryDeadline = now()->addHours(6)->getTimestamp();
            }
        } catch (\Throwable) {
            // Keep the AssemblyAI defaults when the provider cannot be resolved.
        }
    }

    public function retryUntil(): ?\DateTimeInterface
    {
        if ($this->retryDeadline === null) {
            return null;
        }

        return Carbon::createFromTimestamp($this->retryDeadline);
    }

    public function handle(CallTranscriptionService $service): void
    {
        Redis::throttle('transcriptions')->allow(1)->every(1)->then(function () use ($service) {
    
            $providerKey = $service->currentProviderKey($this->domainUuid);

            if (!$providerKey) {
                throw new Exception("No transcription provider defined");
            }

            $row = \App\Models\CallTranscription::updateOrCreate(
                ['xml_cdr_uuid' => $this->xmlCdrUuid],         
                [
                    'domain_uuid'     => $this->domainUuid,
                    'provider_key'    => $providerKey,
                    'status'          => 'pending',
                    'request_payload' => $this->overrides ?: null,
                    'requested_at'    => now(),
                    'provider_job_id' => null,
                    'started_at'      => null,
                    'completed_at'    => null,
                    'failed_at'       => null,
                    'error_message'   => null,
                ]
            );
    
            // 2) Kick off provider
            try {
                $result = $service->transcribeCdr($this->xmlCdrUuid, $this->domainUuid, $this->overrides);
            } catch (GroqRateLimitedException $e) {
                CallTranscription::where('xml_cdr_uuid', $this->xmlCdrUuid)->update(['status' => 'pending']);
                $this->release($e->getRetryAfterSeconds());

                return;
            }

            if (data_get($result, 'synchronous') === true) {
                $service->completeSynchronous($row, $result);

                return;
            }

            CallTranscription::where('xml_cdr_uuid', $this->xmlCdrUuid)->update([
                'external_id'      => data_get($result, 'id'),
                'status'           => data_get($result, 'status'),
                'request_payload'  => $service->payload ?? null,
                'response_payload' => $result ?: null,
            ]);
    
        }, function () {
            $this->release(30);
        });
    }

    public function failed(\Throwable $e): void
    {
        if ($this->retryDeadline === null) {
            return;
        }

        try {
            CallTranscription::where('xml_cdr_uuid', $this->xmlCdrUuid)
                ->where('status', '!=', 'completed')
                ->update([
                'status' => 'failed',
                'error_message' => 'Transcription failed after retries.',
                'completed_at' => now(),
                'response_payload' => ['category' => 'provider_error'],
            ]);
        } catch (\Throwable) {
            report($e);
        }
    }
}
