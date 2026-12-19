<?php

namespace App\Jobs;

use Carbon\Carbon;
use Throwable;
use Illuminate\Support\Str;
use Illuminate\Bus\Queueable;
use App\Models\CallTranscription;
use Illuminate\Support\Facades\Redis;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use App\Jobs\FetchTranscriptionSummary;
use App\Services\CallTranscription\GroqSummaryService;
use App\Services\CallTranscription\GroqSummaryLimiter;
use App\Services\CallTranscription\GroqRateLimitedException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class SummarizeCallTranscription implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries   = 10;
    public $backoff = [10, 30, 60, 120];
    public $timeout = 300;
    public $maxExceptions = 3;
    public ?int $retryDeadline = null;

    public function __construct(public string $uuid)
    {
        try {
            $row = CallTranscription::find($uuid);

            if ($row && $row->provider_key === 'groq' && config('services.groq.summary_enabled')) {
                $this->timeout = 80;
                $this->retryDeadline = now()->addHours(2)->getTimestamp();
            }
        } catch (Throwable) {
            // Keep the default timeout/retry settings when the row cannot be loaded.
        }
    }

    public function retryUntil(): ?\DateTimeInterface
    {
        if ($this->retryDeadline === null) {
            return null;
        }

        return Carbon::createFromTimestamp($this->retryDeadline);
    }

    public function handle(): void
    {
        $row = CallTranscription::find($this->uuid);
        if (!$row) return;

        if ($row->provider_key === 'groq' && config('services.groq.summary_enabled')) {
            $this->handleGroq($row);
            return;
        }

        // Allow only 2 tasks every 1 second
        Redis::throttle('summaries')->allow(2)->every(1)->then(function () {

            $row = CallTranscription::find($this->uuid);
            if (!$row) return;

            $full = (array) $row->result_payload;

            // Build compact utterance lines (trim long calls if needed)
            $utterances = (array) data_get($full, 'utterances', []);
            $lines = [];
            foreach ($utterances as $u) {
                $speaker = data_get($u, 'speaker');
                $text    = trim((string) data_get($u, 'text', ''));
                if ($speaker && $text !== '') {
                    $lines[] = "{$speaker}: {$text}";
                }
            }

            if (!$lines) {
                // nothing to summarize
                $row->update([
                    'summary_status' => 'failed',
                    'summary_error'  => 'No utterances available for summarization.',
                ]);
                return;
            }

            // Kick off OpenAI background task
            $openAiService = app(\App\Services\OpenAIService::class);
            $start  = $openAiService->createBackgroundSummary($lines, 'gpt-5.6-luna');

            $responseId = $start['id'] ?? null;
            $status     = $start['status'] ?? 'queued';

            if (!$responseId) {
                $row->update([
                    'summary_status' => 'failed',
                    'summary_error'  => 'OpenAI did not return response id.',
                ]);
                return;
            }

            $row->update([
                'summary_provider'   => 'openai',
                'summary_external_id'=> $responseId,
                'summary_status'     => in_array($status, ['queued','in_progress']) ? $status : 'queued',
                'summary_error'      => null,
            ]);


            // Schedule the polling job
            FetchTranscriptionSummary::dispatch($row->uuid, $responseId)->delay(now()->addMinutes(1))->onQueue('transcriptions');;

        }, function () {
            return $this->release(30); // If locked, retry in 30 seconds
        });
    }

    private function handleGroq(CallTranscription $row): void
    {
        if ($row->summary_status === 'completed') {
            return;
        }

        if ($row->summary_status !== 'pending') {
            $row->update([
                'summary_status' => 'pending',
                'summary_error' => null,
            ]);
        }

        $full = (array) $row->result_payload;
        $utterances = (array) data_get($full, 'utterances', []);

        $service = $this->makeGroqSummaryService();

        try {
            $result = $service->summarize($utterances);
        } catch (GroqRateLimitedException $e) {
            $this->release($e->retryAfterSeconds);
            return;
        }

        if (($result['status'] ?? null) === 'completed') {
            $row->update([
                'summary_status' => 'completed',
                'summary_error' => null,
                'summary_payload' => $result['payload'] ?? null,
                'summary_completed_at' => now(),
                'summary_external_id' => null,
            ]);

            $fresh = $row->fresh();
            if ($fresh) {
                app(\App\Services\CallTranscription\CallTranscriptionService::class)
                    ->dispatchTranscriptionEmailIfEnabled($fresh);
            }

            return;
        }

        $error = '[' . ($result['reason'] ?? 'failed') . '] ' . ($result['message'] ?? 'Summary failed.');

        $row->update([
            'summary_status' => 'failed',
            'summary_error' => Str::limit($error, 1000),
        ]);
    }

    protected function makeGroqSummaryService(): GroqSummaryService
    {
        return new GroqSummaryService((array) config('services.groq'), new GroqSummaryLimiter());
    }

    public function failed(\Throwable $e): void
    {
        try {
            $row = CallTranscription::find($this->uuid);
            if (!$row) {
                // Nothing to update; still log for visibility
                report($e);
                return;
            }

            if ($row->summary_status === 'completed') {
                return;
            }

            // Compose a concise error (avoid gigantic traces in DB)
            $message = trim($e->getMessage());
            if ($message === '' || $message === null) {
                $message = class_basename($e) . ' thrown with empty message';
            }
            // Optionally include code + short file:line
            $short = sprintf('[%s] %s at %s:%d',
                $e->getCode() ?: 0,
                $message,
                basename($e->getFile()),
                $e->getLine()
            );

            $row->update([
                'summary_status' => 'failed',
                'summary_error'  => Str::limit($short, 1000), // cap length for DB
            ]);

        } catch (\Throwable $inner) {
            // Never let failed() crash; log both
            report($inner);
            report($e);
        }
    }
}
