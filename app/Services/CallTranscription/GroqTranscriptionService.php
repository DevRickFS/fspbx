<?php

namespace App\Services\CallTranscription;

use App\Models\CDR;
use App\Services\Interfaces\SynchronousTranscriptionProviderInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class GroqTranscriptionService implements SynchronousTranscriptionProviderInterface
{
    public const TIME_BUDGET_SECONDS = 70.0;
    private const DOWNLOAD_TIMEOUT_SECONDS = 12;
    private const PROBE_TIMEOUT_SECONDS = 5;
    private const FFMPEG_TIMEOUT_SECONDS = 10;
    private const GROQ_TIMEOUT_SECONDS = 15.0;

    public array $payload = [
        'provider' => 'groq',
        'model' => null,
        'language' => null,
        'channels' => null,
        'audio_seconds' => null,
    ];

    private string $apiKey;
    private string $baseUrl;
    private string $model;
    private string $language;
    private int $minAudioSeconds;
    private int $maxAudioSeconds;
    private int $maxUploadBytes;
    private int $maxDownloadBytes;
    private int $callsPerMinute;
    private float $noSpeechProb;
    private float $minAvgLogprob;

    /** @var callable */
    private $clock;

    /** @var callable */
    private $throttle;

    public function __construct(
        array $conn,
        private GroqAudioPreparer $preparer,
        private GroqUsageLimiter $limiter,
        ?callable $clock = null,
        ?callable $throttle = null,
    ) {
        $this->apiKey = (string) ($conn['api_key'] ?? '');

        if ($this->apiKey === '') {
            throw new RuntimeException('Groq API key is not configured.');
        }

        $this->baseUrl = rtrim((string) ($conn['base_url'] ?? 'https://api.groq.com/openai/v1'), '/');
        $this->model = (string) ($conn['model'] ?? $conn['transcription_model'] ?? 'whisper-large-v3-turbo');
        $this->language = (string) ($conn['language'] ?? $conn['transcription_language'] ?? 'pt');
        $this->minAudioSeconds = (int) ($conn['min_audio_seconds'] ?? 20);
        $this->maxAudioSeconds = (int) ($conn['max_audio_seconds'] ?? 1800);
        $this->maxUploadBytes = (int) ($conn['max_upload_bytes'] ?? 25165824);
        $this->maxDownloadBytes = (int) ($conn['max_download_bytes'] ?? 41943040);
        $this->callsPerMinute = max(1, (int) ($conn['calls_per_minute'] ?? 8));
        $this->noSpeechProb = (float) ($conn['no_speech_prob'] ?? 0.6);
        $this->minAvgLogprob = (float) ($conn['min_avg_logprob'] ?? -1.0);

        $this->clock = $clock !== null
            ? \Closure::fromCallable($clock)
            : static fn (): float => microtime(true);

        $callsPerMinute = $this->callsPerMinute;
        $this->throttle = $throttle !== null
            ? \Closure::fromCallable($throttle)
            : static function (callable $callback) use ($callsPerMinute) {
                return Redis::throttle('groq-transcription')
                    ->allow($callsPerMinute)
                    ->every(60)
                    ->block(10)
                    ->then($callback, static function (): void {
                        throw new GroqRateLimitedException(60);
                    });
            };

        $this->payload = $this->basePayload();
    }

    public function eligibilityFor(CDR $cdr): array
    {
        $bridgeUuid = $cdr->bridge_uuid ?? null;

        if ($bridgeUuid === null || trim((string) $bridgeUuid) === '') {
            return [
                'eligible' => false,
                'category' => 'not_eligible',
                'reason' => 'not_connected',
                'message' => 'Call was not connected.',
            ];
        }

        return ['eligible' => true];
    }

    public function transcribe(string $audioUrl, array $options = []): array
    {
        // Per-call options come from the request and must never change guards or limits.
        unset($options);

        $uuid = (string) Str::uuid();
        $deadline = $this->now() + self::TIME_BUDGET_SECONDS;
        $workDir = null;
        $kept = 0;
        $dropped = 0;
        $channelCount = null;
        $audioSecondsSent = 0;
        $skipReason = null;

        $this->payload = $this->basePayload();

        try {
            if ($this->limiter->isExhausted()) {
                $skipReason = 'daily_limit';

                return $this->failed(
                    $uuid,
                    'daily_limit',
                    'daily_limit',
                    'Daily Groq transcription audio limit reached.'
                );
            }

            $workDir = $this->preparer->makeWorkDir();

            try {
                $downloadTimeout = $this->intStepTimeout($deadline, self::DOWNLOAD_TIMEOUT_SECONDS);
                $audioFile = $this->preparer->download(
                    $audioUrl,
                    $workDir,
                    $this->maxDownloadBytes,
                    $downloadTimeout
                );
            } catch (GroqAudioTooLargeException) {
                $skipReason = 'too_large';

                return $this->failed(
                    $uuid,
                    'not_eligible',
                    'too_large',
                    'Audio exceeds the maximum allowed size.'
                );
            }

            $probeTimeout = $this->intStepTimeout($deadline, self::PROBE_TIMEOUT_SECONDS);
            $metadata = $this->preparer->probe($audioFile, $probeTimeout);
            $duration = (float) $metadata['duration'];
            $sourceChannels = (int) $metadata['channels'];

            if ($duration < (float) $this->minAudioSeconds) {
                $skipReason = 'too_short';

                return $this->failed(
                    $uuid,
                    'not_eligible',
                    'too_short',
                    'Audio is shorter than the minimum duration.'
                );
            }

            if ($duration > (float) $this->maxAudioSeconds) {
                $skipReason = 'too_long';

                return $this->failed(
                    $uuid,
                    'not_eligible',
                    'too_long',
                    'Audio is longer than the maximum duration.'
                );
            }

            $channelCount = $sourceChannels > 1 ? 2 : 1;
            $this->payload = $this->basePayload($channelCount, 0);

            $channelSeconds = (int) ceil($duration);
            $utterances = [];

            for ($channelIndex = 0; $channelIndex < $channelCount; $channelIndex++) {
                $ffmpegTimeout = $this->intStepTimeout($deadline, self::FFMPEG_TIMEOUT_SECONDS);
                $flacPath = $this->preparer->extractChannel(
                    $audioFile,
                    $channelIndex,
                    $sourceChannels,
                    $workDir,
                    8000,
                    $ffmpegTimeout
                );

                if (is_file($flacPath) && filesize($flacPath) > $this->maxUploadBytes) {
                    $skipReason = 'too_large';

                    return $this->failed(
                        $uuid,
                        'not_eligible',
                        'too_large',
                        'Audio exceeds the maximum allowed size.'
                    );
                }

                $this->assertTimeRemaining($deadline);

                if (!$this->limiter->reserve($channelSeconds)) {
                    $skipReason = 'daily_limit';

                    return $this->failed(
                        $uuid,
                        'daily_limit',
                        'daily_limit',
                        'Daily Groq transcription audio limit reached.'
                    );
                }

                try {
                    $response = $this->runThrottled(function () use ($deadline, $flacPath) {
                        $this->assertTimeRemaining($deadline);
                        $timeout = min(self::GROQ_TIMEOUT_SECONDS, $this->remainingSeconds($deadline));

                        try {
                            return Http::timeout($timeout)
                                ->withToken($this->apiKey)
                                ->attach(
                                    'file',
                                    (string) file_get_contents($flacPath),
                                    basename($flacPath),
                                    ['Content-Type' => 'audio/flac']
                                )
                                ->post($this->baseUrl . '/audio/transcriptions', [
                                    'model' => $this->model,
                                    'language' => $this->language,
                                    'response_format' => 'verbose_json',
                                    'temperature' => 0,
                                ]);
                        } catch (Throwable) {
                            throw new RuntimeException('Groq transcription request failed.');
                        }
                    });
                } catch (GroqRateLimitedException $exception) {
                    $this->limiter->release($channelSeconds);
                    $skipReason = 'rate_limited';

                    throw $exception;
                } catch (Throwable $exception) {
                    $this->limiter->release($channelSeconds);
                    $skipReason = $skipReason ?? 'error';

                    if ($exception instanceof RuntimeException) {
                        throw $exception;
                    }

                    throw new RuntimeException('Groq transcription request failed.');
                }

                if ($response->status() === 429) {
                    $this->limiter->release($channelSeconds);
                    $retryAfter = $this->parseRetryAfter($response->header('Retry-After'));

                    if ($retryAfter > 3600) {
                        $this->limiter->blockUntilNextUtcDay();
                        $skipReason = 'daily_limit';

                        return $this->failed(
                            $uuid,
                            'daily_limit',
                            'daily_limit',
                            'Daily Groq transcription audio limit reached.'
                        );
                    }

                    $skipReason = 'rate_limited';

                    throw new GroqRateLimitedException($retryAfter);
                }

                if ($response->failed()) {
                    $this->limiter->release($channelSeconds);
                    $skipReason = 'error';

                    throw new RuntimeException(
                        'Groq transcription failed with HTTP ' . $response->status() . '.'
                    );
                }

                $segments = $response->json('segments');

                if (!is_array($segments)) {
                    $skipReason = 'error';

                    throw new RuntimeException('Groq transcription returned an invalid response.');
                }

                // The audio was accepted by Groq; keep the reservation counted.
                $audioSecondsSent += $channelSeconds;
                $this->payload = $this->basePayload($channelCount, $audioSecondsSent);

                $speaker = CallChannelSpeakers::labelForChannel($channelIndex);

                foreach ($segments as $segment) {
                    if (!is_array($segment)) {
                        $dropped++;
                        continue;
                    }

                    $text = trim((string) ($segment['text'] ?? ''));

                    if ($text === '') {
                        $dropped++;
                        continue;
                    }

                    $noSpeechProb = (float) ($segment['no_speech_prob'] ?? 0.0);
                    $avgLogprob = (float) ($segment['avg_logprob'] ?? 0.0);

                    if ($noSpeechProb > $this->noSpeechProb && $avgLogprob < $this->minAvgLogprob) {
                        $dropped++;
                        continue;
                    }

                    $kept++;
                    $utterances[] = [
                        'speaker' => $speaker,
                        'start' => (int) round(((float) ($segment['start'] ?? 0.0)) * 1000),
                        'end' => (int) round(((float) ($segment['end'] ?? 0.0)) * 1000),
                        'text' => $text,
                    ];
                }
            }

            usort($utterances, static function (array $left, array $right): int {
                return [$left['start'], $left['speaker']] <=> [$right['start'], $right['speaker']];
            });

            $texts = array_map(static fn (array $utterance): string => $utterance['text'], $utterances);

            $result = [
                'provider' => 'groq',
                'model' => $this->model,
                'language_code' => $this->language,
                'channels' => $channelCount,
                'audio_seconds_sent' => $audioSecondsSent,
                'audio_duration' => (float) $duration,
                'text' => implode(' ', $texts),
                'utterances' => $utterances,
            ];

            return [
                'synchronous' => true,
                'id' => 'groq:' . $uuid,
                'status' => 'completed',
                'result' => $result,
            ];
        } catch (GroqRateLimitedException $exception) {
            $skipReason = 'rate_limited';

            throw $exception;
        } catch (Throwable $exception) {
            if ($skipReason === null) {
                $skipReason = 'error';
            }

            throw $exception;
        } finally {
            if ($workDir !== null) {
                $this->preparer->removeDir($workDir);
            }

            $this->logSummary($kept, $dropped, $channelCount, $audioSecondsSent, $skipReason);
        }
    }

    public function fetchTranscript(string $transcriptId): array
    {
        throw new RuntimeException('Groq transcription is synchronous; there is no remote transcript to fetch.');
    }

    private function basePayload(?int $channels = null, ?int $audioSeconds = null): array
    {
        return [
            'provider' => 'groq',
            'model' => $this->model,
            'language' => $this->language,
            'channels' => $channels,
            'audio_seconds' => $audioSeconds,
        ];
    }

    private function failed(string $uuid, string $category, string $reason, string $message): array
    {
        return [
            'synchronous' => true,
            'id' => 'groq:' . $uuid,
            'status' => 'failed',
            'category' => $category,
            'reason' => $reason,
            'message' => $message,
        ];
    }

    private function runThrottled(callable $callback)
    {
        return ($this->throttle)($callback);
    }

    private function now(): float
    {
        return (float) ($this->clock)();
    }

    private function remainingSeconds(float $deadline): float
    {
        return $deadline - $this->now();
    }

    private function assertTimeRemaining(float $deadline): void
    {
        if ($this->remainingSeconds($deadline) <= 0.0) {
            throw new RuntimeException('Groq transcription time budget exceeded.');
        }
    }

    private function intStepTimeout(float $deadline, int $maxSeconds): int
    {
        $this->assertTimeRemaining($deadline);

        return max(1, (int) floor(min((float) $maxSeconds, $this->remainingSeconds($deadline))));
    }

    private function parseRetryAfter(?string $header): int
    {
        $value = trim((string) $header);

        if ($value === '') {
            return 60;
        }

        if (is_numeric($value)) {
            $seconds = (int) $value;

            return $seconds > 0 ? $seconds : 60;
        }

        $timestamp = strtotime($value);

        if ($timestamp !== false) {
            $seconds = $timestamp - time();

            return $seconds > 0 ? $seconds : 60;
        }

        return 60;
    }

    private function logSummary(
        int $kept,
        int $dropped,
        ?int $channels,
        int $audioSecondsSent,
        ?string $reason
    ): void {
        $context = [
            'kept' => $kept,
            'dropped' => $dropped,
            'channels' => $channels,
            'audio_seconds_sent' => $audioSecondsSent,
        ];

        if ($reason !== null) {
            $context['reason'] = $reason;
        }

        try {
            Log::info('Groq transcription summary', $context);
        } catch (Throwable) {
            // Logging must not change transcription outcomes.
        }
    }
}
