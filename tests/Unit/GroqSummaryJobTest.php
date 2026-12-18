<?php

namespace Tests\Unit;

use App\Jobs\FetchTranscriptionSummary;
use App\Jobs\SendTranscriptionEmail;
use App\Jobs\SummarizeCallTranscription;
use App\Models\CallTranscription;
use App\Services\CallRecordingUrlService;
use App\Services\CallTranscription\CallTranscriptionService;
use App\Services\CallTranscription\GroqRateLimitedException;
use App\Services\CallTranscription\GroqSummaryLimiter;
use App\Services\CallTranscription\GroqSummaryService;
use App\Services\CallTranscription\TranscriptionProviderRegistry;
use App\Services\CallTranscriptionConfigService;
use App\Services\OpenAIService;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcherContract;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

class GroqSummaryJobTest extends TestCase
{
    private const MARKER = 'SEGREDO-MARCADOR-123';

    private Manager $db;
    private Container $previousContainer;
    private $previousFacadeApplication;
    private $previousResolver;
    private Container $app;
    private Repository $config;
    private GroqSummaryJobDispatcher $dispatcher;
    private GroqSummaryJobLogger $logger;
    private GroqSummaryJobRedis $redis;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();

        $this->app = new Container();
        Container::setInstance($this->app);
        Facade::setFacadeApplication($this->app);

        Carbon::setTestNow(Carbon::parse('2026-12-22 12:00:00', 'UTC'));

        $this->config = new Repository([
            'services' => [
                'openai' => ['api_key' => ''],
                'groq' => [
                    'api_key' => 'test-groq-key',
                    'summary_enabled' => true,
                    'summary_daily_max' => 80,
                ],
            ],
        ]);
        $this->app->instance('config', $this->config);

        $cache = new class {
            public function tags($name): self
            {
                return $this;
            }

            public function remember($key, $ttl, $callback)
            {
                return $callback();
            }
        };
        $this->app->instance('cache', $cache);
        Facade::clearResolvedInstance('cache');
        Facade::clearResolvedInstance('redis');
        Facade::clearResolvedInstance('log');

        Log::swap($this->logger = new GroqSummaryJobLogger());
        Redis::swap($this->redis = new GroqSummaryJobRedis());

        $this->dispatcher = new GroqSummaryJobDispatcher();
        $this->app->instance(BusDispatcherContract::class, $this->dispatcher);

        $this->db = new Manager($this->app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->bootEloquent();

        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('call_transcriptions', function (Blueprint $table) {
            $table->string('uuid')->primary();
            $table->string('xml_cdr_uuid')->nullable();
            $table->string('domain_uuid')->nullable();
            $table->string('provider_key')->nullable();
            $table->string('external_id')->nullable();
            $table->string('status')->nullable();
            $table->text('error_message')->nullable();
            $table->text('request_payload')->nullable();
            $table->text('response_payload')->nullable();
            $table->text('result_payload')->nullable();
            $table->string('summary_external_id')->nullable();
            $table->string('summary_status')->nullable();
            $table->text('summary_error')->nullable();
            $table->text('summary_payload')->nullable();
            $table->dateTime('summary_requested_at')->nullable();
            $table->dateTime('summary_completed_at')->nullable();
            $table->dateTime('requested_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
        });

        // Default service used by handleGroq() when completing a summary.
        $this->bindCallTranscriptionService([
            'enabled' => false,
            'provider_key' => 'groq',
            'provider_config' => [],
            'email_transcription' => false,
            'email' => null,
        ]);
    }

    protected function tearDown(): void
    {
        try {
            $this->assertNoMarkerLeaked();
            $this->addToAssertionCount(Mockery::getContainer()->mockery_getExpectationCount());
            Mockery::close();
        } finally {
            Carbon::setTestNow();
            $this->db->getConnection()->disconnect();
            if ($this->previousResolver) {
                Model::setConnectionResolver($this->previousResolver);
            } else {
                Model::unsetConnectionResolver();
            }
            Facade::clearResolvedInstance('cache');
            Facade::clearResolvedInstance('redis');
            Facade::clearResolvedInstance('log');
            Facade::setFacadeApplication($this->previousFacadeApplication);
            Container::setInstance($this->previousContainer);
            parent::tearDown();
        }
    }

    public function test_groq_row_uses_groq_summary_service_and_never_calls_openai(): void
    {
        $openAi = Mockery::mock(OpenAIService::class);
        $openAi->shouldNotReceive('createBackgroundSummary');
        $this->app->instance(OpenAIService::class, $openAi);

        $this->insertTranscription('groq-completed', [
            'provider_key' => 'groq',
            'summary_status' => 'pending',
        ]);

        $service = new GroqSummaryJobFakeService([
            'status' => 'completed',
            'payload' => [
                'summary' => 'Customer asked for account help.',
                'participants' => [],
                'key_points' => [],
                'decisions_made' => [],
                'action_items' => [],
                'follow_up_risks' => [],
                'sentiment_overall' => 'neutral',
                'compliance_flags' => [],
                'next_best_step' => null,
                'confidence' => 0.9,
                '_meta' => ['provider' => 'groq', 'model' => 'openai/gpt-oss-20b'],
            ],
        ]);

        $job = $this->makeJobWithGroqService('groq-completed', $service);
        $job->handle();

        $row = CallTranscription::find('groq-completed');
        $this->assertNotNull($row);
        $this->assertSame(1, $job->makeCalls);
        $this->assertCount(1, $service->summarizeCalls);
        $this->assertCount(2, $service->summarizeCalls[0]);
        $this->assertSame('completed', $row->summary_status);
        $this->assertSame('Customer asked for account help.', $row->summary_payload['summary']);
        $this->assertSame('groq', $row->summary_payload['_meta']['provider']);
        $this->assertNotNull($row->summary_completed_at);
        $this->assertTrue($row->summary_completed_at->equalTo(now()));
        $this->assertNull($row->summary_error);

        $fetchJobs = array_values(array_filter(
            $this->dispatcher->dispatched,
            static fn ($command) => $command instanceof FetchTranscriptionSummary
        ));
        $this->assertSame([], $fetchJobs);
    }

    #[DataProvider('nonGroqProviders')]
    public function test_non_groq_provider_uses_openai_path_and_never_creates_groq_service(string $provider): void
    {
        $openAi = Mockery::mock(OpenAIService::class);
        $openAi->shouldReceive('createBackgroundSummary')
            ->once()
            ->with([
                'A: Hello ' . self::MARKER,
                'B: Goodbye',
            ], 'gpt-5.6-luna')
            ->andReturn(['id' => 'resp-' . $provider, 'status' => 'queued']);
        $this->app->instance(OpenAIService::class, $openAi);

        $uuid = 'non-groq-' . $provider;
        $this->insertTranscription($uuid, [
            'provider_key' => $provider,
            'summary_status' => null,
        ]);

        $groqService = new GroqSummaryJobFakeService([
            'status' => 'completed',
            'payload' => ['summary' => 'Should never be used.'],
        ]);
        $job = $this->makeJobWithGroqService($uuid, $groqService);
        $job->handle();

        $row = CallTranscription::find($uuid);
        $this->assertNotNull($row);
        $this->assertSame(0, $job->makeCalls);
        $this->assertSame([], $groqService->summarizeCalls);
        $this->assertSame('resp-' . $provider, $row->summary_external_id);
        $this->assertSame('queued', $row->summary_status);
        $this->assertNull($row->summary_error);

        $this->assertCount(1, $this->dispatcher->dispatched);
        $fetch = $this->dispatcher->dispatched[0];
        $this->assertInstanceOf(FetchTranscriptionSummary::class, $fetch);
        $this->assertSame($uuid, $fetch->uuid);
        $this->assertSame('resp-' . $provider, $fetch->responseId);
        $this->assertSame('transcriptions', $fetch->queue);
        $this->assertNotNull($fetch->delay);
        $this->assertSame(now()->addMinutes(1)->getTimestamp(), $fetch->delay->getTimestamp());
    }

    public static function nonGroqProviders(): array
    {
        return [
            'assemblyai' => ['assemblyai'],
            'openai' => ['openai'],
        ];
    }

    public function test_groq_provider_with_summary_disabled_uses_openai_path(): void
    {
        $this->config->set('services.groq.summary_enabled', false);

        $openAi = Mockery::mock(OpenAIService::class);
        $openAi->shouldReceive('createBackgroundSummary')
            ->once()
            ->with([
                'A: Hello ' . self::MARKER,
                'B: Goodbye',
            ], 'gpt-5.6-luna')
            ->andReturn(['id' => 'resp-disabled', 'status' => 'queued']);
        $this->app->instance(OpenAIService::class, $openAi);

        $this->insertTranscription('groq-disabled', [
            'provider_key' => 'groq',
            'summary_status' => null,
        ]);

        $groqService = new GroqSummaryJobFakeService([
            'status' => 'completed',
            'payload' => ['summary' => 'Should never be used.'],
        ]);
        $job = $this->makeJobWithGroqService('groq-disabled', $groqService);
        $job->handle();

        $row = CallTranscription::find('groq-disabled');
        $this->assertNotNull($row);
        $this->assertSame(0, $job->makeCalls);
        $this->assertSame([], $groqService->summarizeCalls);
        $this->assertSame('resp-disabled', $row->summary_external_id);
        $this->assertSame('queued', $row->summary_status);

        $this->assertCount(1, $this->dispatcher->dispatched);
        $this->assertInstanceOf(FetchTranscriptionSummary::class, $this->dispatcher->dispatched[0]);
        $this->assertSame('groq-disabled', $this->dispatcher->dispatched[0]->uuid);
    }

    #[DataProvider('failedServiceResults')]
    public function test_failed_groq_summary_keeps_transcription_completed_and_intact(string $reason, string $message): void
    {
        $openAi = Mockery::mock(OpenAIService::class);
        $openAi->shouldNotReceive('createBackgroundSummary');
        $this->app->instance(OpenAIService::class, $openAi);

        $uuid = 'groq-failed-' . $reason;
        $payload = $this->resultPayloadWithMarker();
        $this->insertTranscription($uuid, [
            'provider_key' => 'groq',
            'status' => 'completed',
            'result_payload' => json_encode($payload),
            'summary_status' => 'pending',
        ]);

        $service = new GroqSummaryJobFakeService([
            'status' => 'failed',
            'reason' => $reason,
            'message' => $message,
        ]);
        $job = $this->makeJobWithGroqService($uuid, $service);
        $job->handle();

        $row = CallTranscription::find($uuid);
        $this->assertNotNull($row);
        $this->assertSame('failed', $row->summary_status);
        $this->assertSame('[' . $reason . '] ' . $message, $row->summary_error);
        $this->assertStringNotContainsString(self::MARKER, (string) $row->summary_error);
        $this->assertSame('completed', $row->status);
        $this->assertSame($payload, $row->result_payload);
        $this->assertNull($row->summary_completed_at);
        $this->assertSame([], $this->dispatcher->dispatched);
    }

    public static function failedServiceResults(): array
    {
        return [
            'daily_limit' => ['daily_limit', 'Daily Groq summary limit reached.'],
            'invalid_schema' => ['invalid_schema', 'Groq returned a summary outside the expected schema.'],
        ];
    }

    public function test_rate_limited_groq_summary_releases_job_and_keeps_row_pending(): void
    {
        $openAi = Mockery::mock(OpenAIService::class);
        $openAi->shouldNotReceive('createBackgroundSummary');
        $this->app->instance(OpenAIService::class, $openAi);

        $this->insertTranscription('groq-rate-limit', [
            'provider_key' => 'groq',
            'status' => 'completed',
            'summary_status' => 'pending',
        ]);

        $service = new GroqSummaryJobFakeService([], new GroqRateLimitedException(17));
        $job = $this->makeJobWithGroqService('groq-rate-limit', $service);

        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('release')->once()->with(17);
        $job->setJob($queueJob);

        $job->handle();

        $row = CallTranscription::find('groq-rate-limit');
        $this->assertNotNull($row);
        $this->assertSame('pending', $row->summary_status);
        $this->assertNotSame('failed', $row->summary_status);
        $this->assertNull($row->summary_error);
        $this->assertNull($row->summary_completed_at);
        $this->assertSame([], $this->dispatcher->dispatched);
    }

    public function test_runtime_exception_from_groq_service_propagates_and_row_is_not_completed(): void
    {
        $openAi = Mockery::mock(OpenAIService::class);
        $openAi->shouldNotReceive('createBackgroundSummary');
        $this->app->instance(OpenAIService::class, $openAi);

        $this->insertTranscription('groq-exception', [
            'provider_key' => 'groq',
            'status' => 'completed',
            'summary_status' => 'failed',
            'summary_error' => 'Previous failure',
        ]);

        $service = new GroqSummaryJobFakeService([], new RuntimeException('Groq summary request failed.'));
        $job = $this->makeJobWithGroqService('groq-exception', $service);

        $caught = null;
        try {
            $job->handle();
        } catch (Throwable $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('Groq summary request failed.', $caught->getMessage());

        $row = CallTranscription::find('groq-exception');
        $this->assertNotNull($row);
        $this->assertSame('pending', $row->summary_status);
        $this->assertNotSame('completed', $row->summary_status);
        $this->assertNull($row->summary_error);
        $this->assertNull($row->summary_completed_at);
        $this->assertSame([], $this->dispatcher->dispatched);
    }

    public function test_failed_row_goes_through_pending_before_completing_on_regenerate(): void
    {
        $this->insertTranscription('groq-regenerate', [
            'provider_key' => 'groq',
            'status' => 'completed',
            'summary_status' => 'failed',
            'summary_error' => 'Old summary failure',
        ]);

        $statusDuringCall = null;
        $errorDuringCall = null;
        $service = new GroqSummaryJobFakeService(
            [
                'status' => 'completed',
                'payload' => ['summary' => 'Regenerated summary.'],
            ],
            null,
            function () use (&$statusDuringCall, &$errorDuringCall) {
                $current = CallTranscription::find('groq-regenerate');
                $statusDuringCall = $current?->summary_status;
                $errorDuringCall = $current?->summary_error;
            }
        );

        $job = $this->makeJobWithGroqService('groq-regenerate', $service);
        $job->handle();

        $this->assertSame('pending', $statusDuringCall);
        $this->assertNull($errorDuringCall);

        $row = CallTranscription::find('groq-regenerate');
        $this->assertNotNull($row);
        $this->assertSame('completed', $row->summary_status);
        $this->assertNull($row->summary_error);
        $this->assertSame('Regenerated summary.', $row->summary_payload['summary']);
        $this->assertNotNull($row->summary_completed_at);
    }

    public function test_completed_row_is_idempotent_and_does_not_call_groq_service(): void
    {
        $completedAt = now()->subMinutes(5);
        $existingPayload = ['summary' => 'Existing summary.'];
        $this->insertTranscription('groq-idempotent', [
            'provider_key' => 'groq',
            'status' => 'completed',
            'summary_status' => 'completed',
            'summary_payload' => json_encode($existingPayload),
            'summary_completed_at' => $completedAt,
        ]);

        $service = new GroqSummaryJobFakeService([
            'status' => 'completed',
            'payload' => ['summary' => 'Replacement summary.'],
        ]);
        $job = $this->makeJobWithGroqService('groq-idempotent', $service);
        $job->handle();

        $this->assertSame(0, $job->makeCalls);
        $this->assertSame([], $service->summarizeCalls);

        $row = CallTranscription::find('groq-idempotent');
        $this->assertNotNull($row);
        $this->assertSame('completed', $row->summary_status);
        $this->assertSame($existingPayload, $row->summary_payload);
        $this->assertTrue($row->summary_completed_at->equalTo($completedAt));
        $this->assertSame([], $this->dispatcher->dispatched);
    }

    public function test_completed_groq_summary_dispatches_email_once_when_enabled(): void
    {
        $openAi = Mockery::mock(OpenAIService::class);
        $openAi->shouldNotReceive('createBackgroundSummary');
        $this->app->instance(OpenAIService::class, $openAi);

        $this->bindCallTranscriptionService([
            'enabled' => true,
            'provider_key' => 'groq',
            'provider_config' => [],
            'email_transcription' => true,
            'email' => 'billing@example.com',
        ]);

        $this->insertTranscription('groq-email-enabled', [
            'provider_key' => 'groq',
            'domain_uuid' => 'domain-1',
            'status' => 'completed',
            'summary_status' => 'pending',
        ]);

        $service = new GroqSummaryJobFakeService([
            'status' => 'completed',
            'payload' => ['summary' => 'Email this summary.'],
        ]);
        $job = $this->makeJobWithGroqService('groq-email-enabled', $service);
        $job->handle();

        $row = CallTranscription::find('groq-email-enabled');
        $this->assertNotNull($row);
        $this->assertSame('completed', $row->summary_status);

        $emails = array_values(array_filter(
            $this->dispatcher->dispatched,
            static fn ($command) => $command instanceof SendTranscriptionEmail
        ));
        $this->assertCount(1, $emails);
        $this->assertSame('groq-email-enabled', $emails[0]->transcriptionUuid);
        $this->assertSame('billing@example.com', $emails[0]->email);
    }

    public function test_completed_groq_summary_does_not_dispatch_email_when_disabled(): void
    {
        $this->bindCallTranscriptionService([
            'enabled' => true,
            'provider_key' => 'groq',
            'provider_config' => [],
            'email_transcription' => false,
            'email' => 'billing@example.com',
        ]);

        $this->insertTranscription('groq-email-disabled', [
            'provider_key' => 'groq',
            'domain_uuid' => 'domain-1',
            'status' => 'completed',
            'summary_status' => 'pending',
        ]);

        $service = new GroqSummaryJobFakeService([
            'status' => 'completed',
            'payload' => ['summary' => 'No email for this summary.'],
        ]);
        $job = $this->makeJobWithGroqService('groq-email-disabled', $service);
        $job->handle();

        $this->assertSame('completed', CallTranscription::find('groq-email-disabled')->summary_status);
        $this->assertSame([], $this->dispatcher->dispatched);
    }

    public function test_failed_groq_summary_does_not_dispatch_email(): void
    {
        $this->bindCallTranscriptionService([
            'enabled' => true,
            'provider_key' => 'groq',
            'provider_config' => [],
            'email_transcription' => true,
            'email' => 'billing@example.com',
        ]);

        $this->insertTranscription('groq-email-failed', [
            'provider_key' => 'groq',
            'domain_uuid' => 'domain-1',
            'status' => 'completed',
            'summary_status' => 'pending',
        ]);

        $service = new GroqSummaryJobFakeService([
            'status' => 'failed',
            'reason' => 'daily_limit',
            'message' => 'Daily Groq summary limit reached.',
        ]);
        $job = $this->makeJobWithGroqService('groq-email-failed', $service);
        $job->handle();

        $row = CallTranscription::find('groq-email-failed');
        $this->assertSame('failed', $row->summary_status);
        $this->assertSame([], $this->dispatcher->dispatched);
    }

    public function test_constructor_and_retry_until_depend_on_provider_and_summary_enabled(): void
    {
        $this->insertTranscription('ctor-groq', [
            'provider_key' => 'groq',
            'summary_status' => 'pending',
        ]);
        $groqJob = new SummarizeCallTranscription('ctor-groq');
        $this->assertSame(80, $groqJob->timeout);
        $retryUntil = $groqJob->retryUntil();
        $this->assertNotNull($retryUntil);
        $this->assertSame(now()->addHours(2)->getTimestamp(), $retryUntil->getTimestamp());
        $this->assertGreaterThan(now()->getTimestamp(), $retryUntil->getTimestamp());

        $this->insertTranscription('ctor-assemblyai', [
            'provider_key' => 'assemblyai',
            'summary_status' => 'pending',
        ]);
        $assemblyJob = new SummarizeCallTranscription('ctor-assemblyai');
        $this->assertSame(300, $assemblyJob->timeout);
        $this->assertNull($assemblyJob->retryUntil());

        $this->config->set('services.groq.summary_enabled', false);
        $this->insertTranscription('ctor-groq-disabled', [
            'provider_key' => 'groq',
            'summary_status' => 'pending',
        ]);
        $disabledJob = new SummarizeCallTranscription('ctor-groq-disabled');
        $this->assertSame(300, $disabledJob->timeout);
        $this->assertNull($disabledJob->retryUntil());
    }

    public function test_failed_marks_summary_failed_but_does_not_overwrite_completed(): void
    {
        $this->insertTranscription('failed-pending', [
            'provider_key' => 'groq',
            'summary_status' => 'pending',
        ]);
        $pendingJob = new SummarizeCallTranscription('failed-pending');
        $pendingJob->failed(new RuntimeException('Worker crashed.'));

        $pendingRow = CallTranscription::find('failed-pending');
        $this->assertSame('failed', $pendingRow->summary_status);
        $this->assertStringContainsString('Worker crashed.', (string) $pendingRow->summary_error);

        $existingPayload = ['summary' => 'Already done.'];
        $this->insertTranscription('failed-completed', [
            'provider_key' => 'groq',
            'summary_status' => 'completed',
            'summary_payload' => json_encode($existingPayload),
        ]);
        $completedJob = new SummarizeCallTranscription('failed-completed');
        $completedJob->failed(new RuntimeException('Late worker failure.'));

        $completedRow = CallTranscription::find('failed-completed');
        $this->assertSame('completed', $completedRow->summary_status);
        $this->assertNull($completedRow->summary_error);
        $this->assertSame($existingPayload, $completedRow->summary_payload);
    }

    public function test_complete_synchronous_with_groq_summary_enabled_dispatches_job_without_openai_key(): void
    {
        $this->config->set('services.groq.summary_enabled', true);
        $this->config->set('services.openai.api_key', '');

        $this->insertTranscription('sync-groq-enabled', [
            'provider_key' => 'groq',
            'status' => 'pending',
            'summary_status' => null,
        ]);

        $outcome = [
            'id' => 'groq:11111111-1111-1111-1111-111111111111',
            'status' => 'completed',
            'result' => $this->resultPayloadWithMarker(),
        ];

        $this->makeTranscriptionService(['enabled' => false])
            ->completeSynchronous(CallTranscription::find('sync-groq-enabled'), $outcome);

        $row = CallTranscription::find('sync-groq-enabled');
        $this->assertNotNull($row);
        $this->assertSame('completed', $row->status);
        $this->assertSame($outcome['result'], $row->result_payload);
        $this->assertSame('pending', $row->summary_status);
        $this->assertNull($row->summary_error);
        $this->assertNotNull($row->summary_requested_at);
        $this->assertTrue($row->summary_requested_at->equalTo(now()));

        $this->assertCount(1, $this->dispatcher->dispatched);
        $job = $this->dispatcher->dispatched[0];
        $this->assertInstanceOf(SummarizeCallTranscription::class, $job);
        $this->assertSame('sync-groq-enabled', $job->uuid);
        $this->assertSame('transcriptions', $job->queue);
    }

    public function test_complete_synchronous_with_groq_summary_disabled_keeps_old_openai_key_failure(): void
    {
        $this->config->set('services.groq.summary_enabled', false);
        $this->config->set('services.openai.api_key', '');

        $this->insertTranscription('sync-groq-disabled', [
            'provider_key' => 'groq',
            'status' => 'pending',
            'summary_status' => null,
        ]);

        $outcome = [
            'id' => 'groq:22222222-2222-2222-2222-222222222222',
            'status' => 'completed',
            'result' => $this->resultPayloadWithMarker(),
        ];

        $this->makeTranscriptionService(['enabled' => false])
            ->completeSynchronous(CallTranscription::find('sync-groq-disabled'), $outcome);

        $row = CallTranscription::find('sync-groq-disabled');
        $this->assertNotNull($row);
        $this->assertSame('completed', $row->status);
        $this->assertSame($outcome['result'], $row->result_payload);
        $this->assertSame('failed', $row->summary_status);
        $this->assertSame(
            'OpenAI API key is not configured. Call summary was not generated.',
            $row->summary_error
        );
        $this->assertNull($row->summary_requested_at);
        $this->assertSame([], $this->dispatcher->dispatched);
    }

    private function insertTranscription(string $uuid, array $overrides = []): void
    {
        $defaults = [
            'uuid' => $uuid,
            'domain_uuid' => 'domain-1',
            'provider_key' => 'groq',
            'status' => 'completed',
            'result_payload' => json_encode($this->resultPayloadWithMarker()),
            'summary_status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ];

        $this->db->getConnection()->table('call_transcriptions')->insert(array_merge($defaults, $overrides));
    }

    private function resultPayloadWithMarker(): array
    {
        return [
            'provider' => 'groq',
            'utterances' => [
                ['speaker' => 'A', 'text' => 'Hello ' . self::MARKER],
                ['speaker' => 'B', 'text' => 'Goodbye'],
            ],
            'text' => 'Hello ' . self::MARKER,
        ];
    }

    private function makeJobWithGroqService(string $uuid, GroqSummaryService $service): SummarizeCallTranscription
    {
        return new class($uuid, $service) extends SummarizeCallTranscription {
            public int $makeCalls = 0;

            public function __construct(string $uuid, private GroqSummaryService $fakeService)
            {
                parent::__construct($uuid);
            }

            protected function makeGroqSummaryService(): GroqSummaryService
            {
                $this->makeCalls++;

                return $this->fakeService;
            }
        };
    }

    private function makeTranscriptionService(array $effectiveConfig): CallTranscriptionService
    {
        $configService = new class($effectiveConfig) extends CallTranscriptionConfigService {
            public function __construct(private array $effectiveConfig)
            {
            }

            public function effective(?string $domainUuid): array
            {
                return $this->effectiveConfig;
            }
        };

        return new CallTranscriptionService(
            Mockery::mock(TranscriptionProviderRegistry::class),
            Mockery::mock(CallRecordingUrlService::class),
            $configService
        );
    }

    private function bindCallTranscriptionService(array $effectiveConfig): void
    {
        $this->app->instance(CallTranscriptionService::class, $this->makeTranscriptionService($effectiveConfig));
    }

    private function assertNoMarkerLeaked(): void
    {
        $capturedLogs = (string) json_encode($this->logger->records, JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString(self::MARKER, $capturedLogs);

        $errors = $this->db->getConnection()->table('call_transcriptions')->pluck('summary_error');
        foreach ($errors as $error) {
            $this->assertStringNotContainsString(self::MARKER, (string) $error);
        }
    }
}

class GroqSummaryJobFakeService extends GroqSummaryService
{
    public array $summarizeCalls = [];

    private array $result;
    private ?Throwable $throw;
    /** @var callable|null */
    private $onSummarize;

    public function __construct(array $result = [], ?Throwable $throw = null, ?callable $onSummarize = null)
    {
        parent::__construct(
            ['api_key' => 'fake-groq-key'],
            new GroqSummaryLimiter(10),
            static function (callable $callback) {
                return $callback();
            }
        );

        $this->result = $result ?: [
            'status' => 'completed',
            'payload' => ['summary' => 'Default summary.'],
        ];
        $this->throw = $throw;
        $this->onSummarize = $onSummarize;
    }

    public function summarize(array $utterances): array
    {
        $this->summarizeCalls[] = $utterances;

        if ($this->onSummarize !== null) {
            ($this->onSummarize)($utterances, $this);
        }

        if ($this->throw !== null) {
            throw $this->throw;
        }

        return $this->result;
    }
}

class GroqSummaryJobDispatcher implements BusDispatcherContract
{
    public array $dispatched = [];

    public function dispatch($command)
    {
        $this->dispatched[] = $command;

        return null;
    }

    public function dispatchSync($command, $handler = null)
    {
        $this->dispatched[] = $command;

        return null;
    }

    public function dispatchNow($command, $handler = null)
    {
        $this->dispatched[] = $command;

        return null;
    }

    public function hasCommandHandler($command)
    {
        return false;
    }

    public function getCommandHandler($command)
    {
        return null;
    }

    public function pipeThrough(array $pipes)
    {
        return $this;
    }

    public function map(array $map)
    {
        return $this;
    }
}

class GroqSummaryJobLogger
{
    public array $records = [];

    public function __call(string $name, array $arguments): void
    {
        $this->records[] = [
            'level' => $name,
            'arguments' => $arguments,
        ];
    }
}

class GroqSummaryJobRedis
{
    public bool $blocked = false;

    public function throttle($name): self
    {
        return $this;
    }

    public function allow($count): self
    {
        return $this;
    }

    public function every($seconds): self
    {
        return $this;
    }

    public function block($seconds): self
    {
        return $this;
    }

    public function then($allowed, $blocked = null): void
    {
        if ($this->blocked && $blocked !== null) {
            $blocked();
            return;
        }

        $allowed();
    }

    public function get(string $key): mixed
    {
        return null;
    }

    public function incrby(string $key, int $by): int
    {
        return 0;
    }

    public function decrby(string $key, int $by): int
    {
        return 0;
    }

    public function expire(string $key, int $seconds): bool
    {
        return true;
    }

    public function setex(string $key, int $seconds, string $value): bool
    {
        return true;
    }
}
