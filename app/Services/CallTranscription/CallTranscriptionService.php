<?php

namespace App\Services\CallTranscription;

use RuntimeException;
use Illuminate\Support\Facades\Cache;
use App\Services\CallRecordingUrlService;
use App\Services\CallTranscriptionConfigService;
use App\Services\CallTranscription\TranscriptionProviderRegistry;

class CallTranscriptionService
{
    public array $payload = [];

    public function __construct(
        private TranscriptionProviderRegistry $registry,
        private CallRecordingUrlService $recordingUrlService,
        private CallTranscriptionConfigService $configService,
    ) {}

    /**
     * Start a transcription for a given CDR UUID within optional domain scope.
     */
    public function transcribeCdr(string $xmlCdrUuid, ?string $domainUuid = null, array $overrides = []): array
    {
        try {

            $config = $this->transcriptionConfigCached($domainUuid);

            if (empty($config['enabled'])) {
                return [];
            }

            $providerKey  = $config['provider_key']    ?? null;
            $providerCfg  = (array)($config['provider_config'] ?? []);
            if (!$providerKey) {
                return [];
            }

            $provider = $this->registry->make($providerKey, $providerCfg);

            if ($provider instanceof \App\Services\Interfaces\SynchronousTranscriptionProviderInterface) {
                $cdr = \App\Models\CDR::query()
                    ->select('xml_cdr_uuid', 'domain_uuid', 'bridge_uuid', 'record_name')
                    ->where('xml_cdr_uuid', $xmlCdrUuid)
                    ->first();

                if (!$cdr) {
                    throw new RuntimeException('CDR not found.');
                }

                $check = $provider->eligibilityFor($cdr);
                if (($check['eligible'] ?? false) !== true) {
                    $this->payload = $provider->payload;

                    return [
                        'synchronous' => true,
                        'id' => 'groq:' . \Illuminate\Support\Str::uuid(),
                        'status' => 'failed',
                        'category' => $check['category'] ?? 'not_eligible',
                        'reason' => $check['reason'] ?? 'not_eligible',
                        'message' => $check['message'] ?? 'Call is not eligible for transcription.',
                    ];
                }
            }

            // Resolve recording URL (signed, expiring)
            $urls = $this->recordingUrlService->urlsForCdr($xmlCdrUuid, 600);
            $audioUrl = $urls['audio_url'] ?? null;
            if (!$audioUrl) {
                throw new RuntimeException("Recording URL not available for CDR {$xmlCdrUuid}");
            }

            $response =  $provider->transcribe($audioUrl, $overrides);
            $this->payload = $provider->payload;

            return $response;
        } catch (GroqRateLimitedException $e) {
            throw $e;
        } catch (\Exception $e) {
            logger($e->getMessage());
            throw new \Exception($e->getMessage());
        }
    }

    public function completeSynchronous(\App\Models\CallTranscription $row, array $outcome): void
    {
        if (($outcome['status'] ?? null) === 'completed') {
            $row->update([
                'status' => 'completed',
                'result_payload' => $outcome['result'] ?? null,
                'completed_at' => now(),
                'external_id' => $outcome['id'] ?? null,
                'error_message' => null,
                'request_payload' => $this->payload ?: null,
                'response_payload' => ['provider' => 'groq', 'status' => 'completed'],
            ]);

            if (config('services.groq.summary_enabled')) {
                $row->update([
                    'summary_status' => 'pending',
                    'summary_error' => null,
                    'summary_requested_at' => now(),
                ]);

                dispatch(new \App\Jobs\SummarizeCallTranscription($row->uuid))->onQueue('transcriptions');

                return;
            }

            if (trim((string) config('services.openai.api_key')) === '') {
                $row->update([
                    'summary_status' => 'failed',
                    'summary_error' => 'OpenAI API key is not configured. Call summary was not generated.',
                ]);

                return;
            }

            $row->update([
                'summary_status' => 'pending',
                'summary_error' => null,
                'summary_requested_at' => now(),
            ]);

            dispatch(new \App\Jobs\SummarizeCallTranscription($row->uuid))->onQueue('transcriptions');

            return;
        }

        $category = $outcome['category'] ?? 'not_eligible';

        $update = [
            'status' => 'failed',
            'error_message' => $outcome['message'] ?? 'Transcription failed.',
            'completed_at' => now(),
            'request_payload' => $this->payload ?: null,
            'response_payload' => [
                'category' => $category,
                'reason' => $outcome['reason'] ?? null,
            ],
        ];

        if ($category !== 'daily_limit') {
            $update['external_id'] = $outcome['id'] ?? null;
        }

        $row->update($update);
    }

    /** Build provider instance for read paths */
    public function providerForScope(?string $domainUuid)
    {
        $config = $this->transcriptionConfigCached($domainUuid);
        $providerKey = $config['provider_key'] ?? null;
        $providerCfg = (array)($config['provider_config'] ?? []);
        if (!$providerKey) {
            throw new RuntimeException('No transcription provider selected.');
        }
        return $this->registry->make($providerKey, $providerCfg);
    }

    /** Cached policy+config  */
    private function transcriptionConfigCached(?string $domainUuid): array
    {
        $cacheKey = 'call-transcription:config:' . ($domainUuid ?: 'system');

        return Cache::tags('ct-config')
            ->remember($cacheKey, now()->addHours(24), function () use ($domainUuid) {
                // Service should return:
                // ['enabled'=>bool,'provider_key'=>'assemblyai','provider_uuid'=>'...','provider_config'=>array]
                return $this->configService->effective($domainUuid);
            });
    }

    public function getCachedConfig(?string $domainUuid = null): array
    {
        return $this->transcriptionConfigCached($domainUuid);
    }

    public function currentProviderKey(?string $domainUuid): ?string
    {
        $cfg = $this->transcriptionConfigCached($domainUuid);
        return $cfg['provider_key'] ?? null;
    }

    public function shouldAutoTranscribe(?string $domainUuid): bool
    {
        $config = $this->getCachedConfig($domainUuid);
        return ! empty($config['enabled']) && ! empty($config['auto_transcribe']);
    }

    public function dispatchTranscriptionEmailIfEnabled(\App\Models\CallTranscription $row): void
    {
        $cfg = $this->emailDeliveryConfig($row->domain_uuid ?? null);

        if ($cfg['enabled'] && !empty($cfg['email'])) {
            \App\Jobs\SendTranscriptionEmail::dispatch($row->uuid, $cfg['email']);
        }
    }

    public function emailDeliveryConfig(?string $domainUuid): array
    {
        $cfg = $this->transcriptionConfigCached($domainUuid);

        $enabled = (bool) ($cfg['email_transcription'] ?? false);
        $email   = isset($cfg['email']) ? trim((string) $cfg['email']) : '';

        return [
            'enabled' => $enabled,
            'email'   => ($email !== '') ? $email : null,
        ];
    }
}
