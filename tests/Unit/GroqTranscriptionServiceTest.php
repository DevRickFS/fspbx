<?php

namespace Tests\Unit;

use App\Models\CDR;
use App\Services\CallTranscription\GroqAudioPreparer;
use App\Services\CallTranscription\GroqRateLimitedException;
use App\Services\CallTranscription\GroqTranscriptionService;
use App\Services\CallTranscription\GroqUsageLimiter;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

class GroqTranscriptionServiceTest extends TestCase
{
    private const TEST_KEY = 'test-groq-secret-key-12345';
    private const AUDIO_URL = 'https://audio.example/recordings/test.wav?signature=signed-token-xyz-987';
    private const GROQ_URL = 'https://api.groq.com/openai/v1/audio/transcriptions';
    private const SECRET_TEXTS = [
        'Hello from left',
        'Right answer',
        'Hi from A',
        'Tie from B',
        'Solo speech',
        'Real speech',
        'Kept high no-speech',
        'Kept low logprob',
        'Hidden hallucination',
    ];

    private Container $previousContainer;
    private $previousFacadeApplication;
    private HttpFactory $http;
    private FakeGroqLogger $logger;
    private InMemoryGroqRedis $redis;
    private RecordingGroqPreparer $preparer;
    private string $fixtureDir;
    private array $downloadRequests = [];
    private array $groqRequests = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireFfmpeg();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $this->http = new HttpFactory();
        $app->instance(HttpFactory::class, $this->http);
        Facade::clearResolvedInstance(HttpFactory::class);
        Facade::clearResolvedInstance('log');
        Facade::clearResolvedInstance('redis');

        Log::swap($this->logger = new FakeGroqLogger());
        Redis::swap($this->redis = new InMemoryGroqRedis());

        $this->preparer = new RecordingGroqPreparer();

        $this->fixtureDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'fspbx-groq-test-' . bin2hex(random_bytes(6));
        mkdir($this->fixtureDir, 0700, true);
    }

    protected function tearDown(): void
    {
        try {
            $this->assertLogsAreSafe();

            if (isset($this->fixtureDir) && is_dir($this->fixtureDir)) {
                $this->deleteTree($this->fixtureDir);
            }
        } finally {
            Facade::clearResolvedInstance(HttpFactory::class);
            Facade::clearResolvedInstance('log');
            Facade::clearResolvedInstance('redis');
            Facade::setFacadeApplication($this->previousFacadeApplication);
            Container::setInstance($this->previousContainer);
            parent::tearDown();
        }
    }

    public function test_eligibility_requires_a_bridge_uuid(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        $service = $this->makeService();

        $cdr = new CDR();
        $cdr->bridge_uuid = '';

        $result = $service->eligibilityFor($cdr);

        $this->assertSame([
            'eligible' => false,
            'category' => 'not_eligible',
            'reason' => 'not_connected',
            'message' => 'Call was not connected.',
        ], $result);
        $this->assertSame(0, count($this->groqRequests));
        $this->assertSame(0, count($this->downloadRequests));

        $connected = new CDR();
        $connected->bridge_uuid = 'bridge-123';

        $this->assertSame(['eligible' => true], $service->eligibilityFor($connected));
    }

    public function test_stereo_transcribes_channels_a_and_b_with_multipart_and_ordering(): void
    {
        $fixture = $this->fixtureDir . '/stereo.wav';
        $this->generateStereo($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function (int $callIndex) {
            if ($callIndex === 0) {
                return Http::response([
                    'segments' => [
                        [
                            'start' => 2.0,
                            'end' => 4.2,
                            'text' => '  Hello from left  ',
                            'no_speech_prob' => 0.1,
                            'avg_logprob' => -0.2,
                        ],
                        [
                            'start' => 0.5,
                            'end' => 1.5,
                            'text' => 'Hi from A',
                            'no_speech_prob' => 0.1,
                            'avg_logprob' => -0.2,
                        ],
                    ],
                ], 200);
            }

            return Http::response([
                'segments' => [
                    [
                        'start' => 0.5,
                        'end' => 1.8,
                        'text' => 'Tie from B',
                        'no_speech_prob' => 0.1,
                        'avg_logprob' => -0.2,
                    ],
                    [
                        'start' => 3.0,
                        'end' => 5.0,
                        'text' => 'Right answer',
                        'no_speech_prob' => 0.1,
                        'avg_logprob' => -0.2,
                    ],
                ],
            ], 200);
        });

        $service = $this->makeService();
        $response = $service->transcribe(self::AUDIO_URL);

        $this->assertTrue($response['synchronous']);
        $this->assertSame('completed', $response['status']);
        $this->assertMatchesRegularExpression('/^groq:[0-9a-f-]{36}$/', $response['id']);

        $result = $response['result'];
        $this->assertSame('groq', $result['provider']);
        $this->assertSame('whisper-large-v3-turbo', $result['model']);
        $this->assertSame('pt', $result['language_code']);
        $this->assertSame(2, $result['channels']);
        $this->assertIsFloat($result['audio_duration']);
        $this->assertEqualsWithDelta(21.0, $result['audio_duration'], 0.25);
        $this->assertSame((int) ceil($result['audio_duration']) * 2, $result['audio_seconds_sent']);

        $utterances = $result['utterances'];
        $this->assertCount(4, $utterances);
        $this->assertSame(['A', 'B', 'A', 'B'], array_column($utterances, 'speaker'));
        $this->assertSame([500, 500, 2000, 3000], array_column($utterances, 'start'));
        $this->assertSame([1500, 1800, 4200, 5000], array_column($utterances, 'end'));
        $this->assertSame(
            ['Hi from A', 'Tie from B', 'Hello from left', 'Right answer'],
            array_column($utterances, 'text')
        );

        foreach ($utterances as $utterance) {
            $this->assertIsInt($utterance['start']);
            $this->assertIsInt($utterance['end']);
            $this->assertNotSame('', $utterance['text']);
            $this->assertContains($utterance['speaker'], ['A', 'B']);
        }

        $this->assertSame('Hi from A Tie from B Hello from left Right answer', $result['text']);
        $this->assertSame(2, count($this->groqRequests));

        $this->assertSame([
            'provider',
            'model',
            'language',
            'channels',
            'audio_seconds',
        ], array_keys($service->payload));
        $this->assertSame(2, $service->payload['channels']);
        $this->assertSame($result['audio_seconds_sent'], $service->payload['audio_seconds']);
        $this->assertStringNotContainsString('audio.example', json_encode($service->payload));
        $this->assertStringNotContainsString(self::TEST_KEY, json_encode($service->payload));

        $this->assertMultipartRequest($this->groqRequests[0], 0, true);
        $this->assertMultipartRequest($this->groqRequests[1], 1, false);

        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
        $this->assertCount(1, $this->logger->records);
        $context = $this->logger->records[0]['context'];
        $this->assertSame(4, $context['kept']);
        $this->assertSame(0, $context['dropped']);
        $this->assertSame(2, $context['channels']);
        $this->assertSame($result['audio_seconds_sent'], $context['audio_seconds_sent']);
    }

    public function test_mono_sends_one_request_and_labels_every_utterance_a(): void
    {
        $fixture = $this->fixtureDir . '/mono.wav';
        $this->generateMono($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response([
                'segments' => [
                    ['start' => 0.25, 'end' => 1.75, 'text' => 'Solo speech', 'no_speech_prob' => 0.1, 'avg_logprob' => -0.2],
                    ['start' => 2.0, 'end' => 3.25, 'text' => 'Solo speech', 'no_speech_prob' => 0.1, 'avg_logprob' => -0.2],
                ],
            ], 200);
        });

        $service = $this->makeService();
        $response = $service->transcribe(self::AUDIO_URL);

        $this->assertSame('completed', $response['status']);
        $this->assertSame(1, count($this->groqRequests));
        $this->assertSame(1, $response['result']['channels']);
        $this->assertSame(
            (int) ceil($response['result']['audio_duration']),
            $response['result']['audio_seconds_sent']
        );
        $this->assertSame(['A', 'A'], array_column($response['result']['utterances'], 'speaker'));
        $this->assertSame([250, 2000], array_column($response['result']['utterances'], 'start'));
        $this->assertSame(1, $service->payload['channels']);
        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
    }

    public function test_short_audio_is_not_eligible_and_options_are_ignored(): void
    {
        $fixture = $this->fixtureDir . '/short.wav';
        $this->generateMono($fixture, 5);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response(['segments' => []], 200);
        });

        $service = $this->makeService();
        $response = $service->transcribe(self::AUDIO_URL, [
            'min_seconds' => 0,
            'max_audio_seconds' => 99999,
            'daily_audio_seconds' => 999999,
            'api_key' => 'override-key',
        ]);

        $this->assertSame('failed', $response['status']);
        $this->assertSame('not_eligible', $response['category']);
        $this->assertSame('too_short', $response['reason']);
        $this->assertArrayNotHasKey('result', $response);
        $this->assertSame(0, count($this->groqRequests));
        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
        $this->assertSame('too_short', $this->logger->records[0]['context']['reason']);
    }

    public function test_real_duration_above_maximum_is_rejected_even_when_billsec_is_low(): void
    {
        $fixture = $this->fixtureDir . '/long.flac';
        $this->generateLongMono($fixture, 1801);

        $cdr = new CDR();
        $cdr->bridge_uuid = 'bridge-1';
        $cdr->billsec = 5;

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response(['segments' => []], 200);
        });

        $response = $this->makeService()->transcribe(self::AUDIO_URL);

        $this->assertSame('failed', $response['status']);
        $this->assertSame('not_eligible', $response['category']);
        $this->assertSame('too_long', $response['reason']);
        $this->assertSame(0, count($this->groqRequests));
        $this->assertSame(5, $cdr->billsec);
        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
    }

    public function test_download_over_limit_is_too_large_and_sends_nothing(): void
    {
        $fixture = $this->fixtureDir . '/mono.wav';
        $this->generateMono($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response(['segments' => []], 200);
        });

        $response = $this->makeService(['max_download_bytes' => 100])->transcribe(self::AUDIO_URL);

        $this->assertSame('failed', $response['status']);
        $this->assertSame('not_eligible', $response['category']);
        $this->assertSame('too_large', $response['reason']);
        $this->assertSame(0, count($this->groqRequests));
        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
    }

    public function test_flac_over_upload_limit_is_too_large_and_sends_nothing(): void
    {
        $fixture = $this->fixtureDir . '/stereo.wav';
        $this->generateStereo($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response(['segments' => []], 200);
        });

        $response = $this->makeService(['max_upload_bytes' => 1000])->transcribe(self::AUDIO_URL);

        $this->assertSame('failed', $response['status']);
        $this->assertSame('not_eligible', $response['category']);
        $this->assertSame('too_large', $response['reason']);
        $this->assertSame(0, count($this->groqRequests));
        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
    }

    public function test_exhausted_daily_limit_fails_before_download_or_groq_request(): void
    {
        $fixture = $this->fixtureDir . '/mono.wav';
        $this->generateMono($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response(['segments' => []], 200);
        });

        $limiter = new GroqUsageLimiter(10);
        $this->assertTrue($limiter->reserve(10));

        $response = $this->makeService([], null, $limiter)->transcribe(self::AUDIO_URL);

        $this->assertSame('failed', $response['status']);
        $this->assertSame('daily_limit', $response['category']);
        $this->assertSame('daily_limit', $response['reason']);
        $this->assertSame(0, count($this->downloadRequests));
        $this->assertSame(0, count($this->groqRequests));
        $this->assertSame(10, $limiter->usedSeconds());
        $this->assertNull($this->preparer->lastWorkDir);
    }

    public function test_second_channel_daily_limit_stops_without_partial_completed_result(): void
    {
        $fixture = $this->fixtureDir . '/stereo.wav';
        $this->generateStereo($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response([
                'segments' => [
                    ['start' => 0.5, 'end' => 1.5, 'text' => 'Hi from A', 'no_speech_prob' => 0.1, 'avg_logprob' => -0.2],
                ],
            ], 200);
        });

        $limiter = new GroqUsageLimiter(30);
        $service = $this->makeService([], null, $limiter);
        $response = $service->transcribe(self::AUDIO_URL);

        $this->assertSame('failed', $response['status']);
        $this->assertSame('daily_limit', $response['category']);
        $this->assertSame('daily_limit', $response['reason']);
        $this->assertArrayNotHasKey('result', $response);
        $this->assertSame(1, count($this->groqRequests));
        $this->assertSame($service->payload['audio_seconds'], $limiter->usedSeconds());
        $this->assertGreaterThan(0, $limiter->usedSeconds());
        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
    }

    public function test_rate_limit_429_with_retry_after_releases_reservation_and_throws(): void
    {
        $fixture = $this->fixtureDir . '/mono.wav';
        $this->generateMono($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response('rate limited', 429, ['Retry-After' => '17']);
        });

        $limiter = new GroqUsageLimiter(24000);
        $service = $this->makeService([], null, $limiter);

        $caught = null;

        try {
            $service->transcribe(self::AUDIO_URL);
        } catch (GroqRateLimitedException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(GroqRateLimitedException::class, $caught);
        $this->assertSame(17, $caught->retryAfterSeconds);
        $this->assertSame(17, $caught->getRetryAfterSeconds());
        $this->assertSame(0, $limiter->usedSeconds());
        $this->assertSame(1, count($this->groqRequests));
        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
        $this->assertSame('rate_limited', $this->logger->records[0]['context']['reason']);
    }

    public function test_rate_limit_429_with_long_retry_after_fails_daily_limit_and_blocks_day(): void
    {
        $fixture = $this->fixtureDir . '/mono.wav';
        $this->generateMono($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response('rate limited', 429, ['Retry-After' => '7200']);
        });

        $limiter = new GroqUsageLimiter(24000);
        $response = $this->makeService([], null, $limiter)->transcribe(self::AUDIO_URL);

        $this->assertSame('failed', $response['status']);
        $this->assertSame('daily_limit', $response['category']);
        $this->assertSame('daily_limit', $response['reason']);
        $this->assertSame(0, $limiter->usedSeconds());
        $this->assertTrue($limiter->isBlocked());
        $this->assertTrue($limiter->isExhausted());
        $this->assertSame(1, count($this->groqRequests));
        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
    }

    public function test_hallucination_filter_drops_empty_and_both_threshold_segments(): void
    {
        $fixture = $this->fixtureDir . '/mono.wav';
        $this->generateMono($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response([
                'segments' => [
                    ['start' => 0.5, 'end' => 1.0, 'text' => 'Real speech', 'no_speech_prob' => 0.1, 'avg_logprob' => -0.2],
                    ['start' => 1.0, 'end' => 1.5, 'text' => '   ', 'no_speech_prob' => 0.1, 'avg_logprob' => -0.2],
                    ['start' => 1.5, 'end' => 2.0, 'text' => 'Hidden hallucination', 'no_speech_prob' => 0.7, 'avg_logprob' => -1.1],
                    ['start' => 2.0, 'end' => 2.5, 'text' => 'Kept high no-speech', 'no_speech_prob' => 0.7, 'avg_logprob' => -0.5],
                    ['start' => 2.5, 'end' => 3.0, 'text' => 'Kept low logprob', 'no_speech_prob' => 0.2, 'avg_logprob' => -1.1],
                ],
            ], 200);
        });

        $response = $this->makeService()->transcribe(self::AUDIO_URL);

        $this->assertSame('completed', $response['status']);
        $this->assertSame(
            ['Real speech', 'Kept high no-speech', 'Kept low logprob'],
            array_column($response['result']['utterances'], 'text')
        );
        $context = $this->logger->records[0]['context'];
        $this->assertSame(3, $context['kept']);
        $this->assertSame(2, $context['dropped']);
    }

    public function test_all_dropped_segments_still_complete_with_empty_utterances(): void
    {
        $fixture = $this->fixtureDir . '/mono.wav';
        $this->generateMono($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response([
                'segments' => [
                    ['start' => 0.5, 'end' => 1.0, 'text' => '', 'no_speech_prob' => 0.1, 'avg_logprob' => -0.2],
                    ['start' => 1.0, 'end' => 1.5, 'text' => 'Hidden hallucination', 'no_speech_prob' => 0.99, 'avg_logprob' => -2.0],
                ],
            ], 200);
        });

        $response = $this->makeService()->transcribe(self::AUDIO_URL);

        $this->assertSame('completed', $response['status']);
        $this->assertSame([], $response['result']['utterances']);
        $this->assertSame('', $response['result']['text']);
        $this->assertSame(2, $this->logger->records[0]['context']['dropped']);
    }

    public function test_http_500_throws_short_message_releases_reservation_and_removes_temp_dir(): void
    {
        $fixture = $this->fixtureDir . '/mono.wav';
        $this->generateMono($fixture, 21);

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response('secret-body-from-groq', 500);
        });

        $limiter = new GroqUsageLimiter(24000);
        $caught = null;

        try {
            $this->makeService([], null, $limiter)->transcribe(self::AUDIO_URL);
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertStringContainsString('500', $caught->getMessage());
        $this->assertStringNotContainsString('secret-body-from-groq', $caught->getMessage());
        $this->assertStringNotContainsString('https://', $caught->getMessage());
        $this->assertStringNotContainsString(self::TEST_KEY, $caught->getMessage());
        $this->assertSame(0, $limiter->usedSeconds());
        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
        $this->assertCount(1, $this->logger->records);
    }

    public function test_ffmpeg_failure_removes_temp_dir_without_sending(): void
    {
        $fixture = $this->fixtureDir . '/garbage.bin';
        file_put_contents($fixture, 'not audio at all');

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response(['segments' => []], 200);
        });

        $caught = null;

        try {
            $this->makeService()->transcribe(self::AUDIO_URL);
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame(0, count($this->groqRequests));
        $this->assertDirectoryDoesNotExist($this->preparer->lastWorkDir);
        $this->assertCount(1, $this->logger->records);
    }

    public function test_two_slow_channels_stop_at_budget_before_sending_second_channel(): void
    {
        $fixture = $this->fixtureDir . '/stereo.wav';
        $this->generateStereo($fixture, 21);

        $now = 1000.0;
        $clock = function () use (&$now): float {
            return $now;
        };

        $advancing = new AdvancingGroqPreparer(function (string $step) use (&$now): void {
            $now += match ($step) {
                'download' => 10.0,
                'probe' => 5.0,
                'extract:0' => 10.0,
                'extract:1' => 45.0,
                default => 0.0,
            };
        });

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response([
                'segments' => [
                    ['start' => 0.5, 'end' => 1.0, 'text' => 'Hi from A', 'no_speech_prob' => 0.1, 'avg_logprob' => -0.2],
                ],
            ], 200);
        });

        $limiter = new GroqUsageLimiter(24000);
        $caught = null;

        try {
            $this->makeService([], $advancing, $limiter, $clock)->transcribe(self::AUDIO_URL);
        } catch (RuntimeException $exception) {
            $caught = $exception;
        }

        $this->assertInstanceOf(RuntimeException::class, $caught);
        $this->assertSame('Groq transcription time budget exceeded.', $caught->getMessage());
        $this->assertSame(1, count($this->groqRequests));
        $this->assertSame(1070.0, $now);
        $this->assertEqualsWithDelta(15.0, $this->groqRequests[0]['options']['timeout'] ?? null, 0.01);
        $this->assertSame(21, $limiter->usedSeconds());
        $this->assertDirectoryDoesNotExist($advancing->lastWorkDir);
        $this->assertCount(1, $this->logger->records);
    }

    public function test_groq_http_timeout_is_capped_by_remaining_budget(): void
    {
        $fixture = $this->fixtureDir . '/mono.wav';
        $this->generateMono($fixture, 21);

        $now = 2000.0;
        $clock = function () use (&$now): float {
            return $now;
        };

        $advancing = new AdvancingGroqPreparer(function (string $step) use (&$now): void {
            $now += match ($step) {
                'download' => 60.0,
                'probe' => 2.0,
                'extract:0' => 3.0,
                default => 0.0,
            };
        });

        $this->fakeAudioAndGroq($fixture, function () {
            return Http::response([
                'segments' => [
                    ['start' => 0.5, 'end' => 1.0, 'text' => 'Solo speech', 'no_speech_prob' => 0.1, 'avg_logprob' => -0.2],
                ],
            ], 200);
        });

        $response = $this->makeService([], $advancing, null, $clock)->transcribe(self::AUDIO_URL);

        $this->assertSame('completed', $response['status']);
        $this->assertSame(1, count($this->groqRequests));
        $this->assertEqualsWithDelta(5.0, $this->groqRequests[0]['options']['timeout'] ?? null, 0.01);
        $this->assertDirectoryDoesNotExist($advancing->lastWorkDir);
    }

    public function test_fetch_transcript_is_never_supported(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Groq transcription is synchronous; there is no remote transcript to fetch.');

        $this->makeService()->fetchTranscript('groq:123');
    }

    public function test_empty_api_key_is_rejected_by_constructor(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Groq API key is not configured.');

        $this->makeService(['api_key' => '']);
    }

    private function makeService(
        array $overrides = [],
        ?GroqAudioPreparer $preparer = null,
        ?GroqUsageLimiter $limiter = null,
        ?callable $clock = null,
        ?callable $throttle = null
    ): GroqTranscriptionService {
        $conn = array_merge([
            'api_key' => self::TEST_KEY,
            'base_url' => 'https://api.groq.com/openai/v1',
            'model' => 'whisper-large-v3-turbo',
            'language' => 'pt',
            'min_audio_seconds' => 20,
            'max_audio_seconds' => 1800,
            'max_upload_bytes' => 25165824,
            'max_download_bytes' => 41943040,
            'daily_audio_seconds' => 24000,
            'calls_per_minute' => 8,
            'no_speech_prob' => 0.6,
            'min_avg_logprob' => -1.0,
        ], $overrides);

        $limiter ??= new GroqUsageLimiter((int) ($conn['daily_audio_seconds'] ?? 24000));
        $clock ??= static fn (): float => 1000.0;
        $throttle ??= static function (callable $callback) {
            return $callback();
        };

        return new GroqTranscriptionService(
            $conn,
            $preparer ?? $this->preparer,
            $limiter,
            $clock,
            $throttle
        );
    }

    private function fakeAudioAndGroq(string $fixturePath, callable $groqResponder): void
    {
        $bytes = file_get_contents($fixturePath);
        $this->downloadRequests = [];
        $this->groqRequests = [];

        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $request, array $options) use ($bytes, $groqResponder) {
            if (str_starts_with($request->url(), 'https://audio.example/')) {
                $this->downloadRequests[] = [
                    'url' => $request->url(),
                    'options' => $options,
                ];

                return Http::response($bytes, 200, [
                    'Content-Length' => (string) strlen($bytes),
                ]);
            }

            if ($request->url() === self::GROQ_URL) {
                $index = count($this->groqRequests);
                $this->groqRequests[] = [
                    'request' => $request,
                    'options' => $options,
                ];

                return $groqResponder($index, $request, $options);
            }

            throw new RuntimeException('Unexpected fake HTTP request.');
        });
    }

    private function assertMultipartRequest(array $entry, int $channelIndex, bool $expectAudio): void
    {
        /** @var ClientRequest $request */
        $request = $entry['request'];
        $this->assertSame('POST', $request->method());
        $this->assertSame(self::GROQ_URL, $request->url());
        $this->assertTrue($request->hasHeader('Authorization', 'Bearer ' . self::TEST_KEY));
        $this->assertTrue($request->isMultipart());

        $fields = [];
        $file = null;

        foreach ($request->data() as $item) {
            if (!is_array($item) || !isset($item['name'])) {
                continue;
            }

            if ($item['name'] === 'file') {
                $file = $item;
            } else {
                $fields[$item['name']] = $item['contents'] ?? null;
            }
        }

        $this->assertSame('whisper-large-v3-turbo', $fields['model'] ?? null);
        $this->assertSame('pt', $fields['language'] ?? null);
        $this->assertSame('verbose_json', $fields['response_format'] ?? null);
        $this->assertSame(0, $fields['temperature'] ?? null);
        $this->assertNotNull($file);
        $this->assertSame('channel-' . $channelIndex . '.flac', $file['filename'] ?? null);

        $contents = $file['contents'] ?? '';
        $this->assertIsString($contents);
        $this->assertStringStartsWith('fLaC', $contents);

        $uploadedPath = $this->fixtureDir . '/uploaded-' . $channelIndex . '.flac';
        file_put_contents($uploadedPath, $contents);

        $json = $this->ffprobeJson($uploadedPath);
        $stream = $json['streams'][0] ?? [];
        $this->assertSame('flac', $stream['codec_name'] ?? null);
        $this->assertSame(1, (int) ($stream['channels'] ?? 0));
        $this->assertSame('8000', (string) ($stream['sample_rate'] ?? ''));

        $volume = $this->meanVolumeDb($uploadedPath);
        if ($expectAudio) {
            $this->assertGreaterThan(-30.0, $volume);
        } else {
            $this->assertLessThan(-80.0, $volume);
        }
    }

    private function assertLogsAreSafe(): void
    {
        if (!isset($this->logger)) {
            return;
        }

        $serialized = json_encode($this->logger->records, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';

        $this->assertStringNotContainsString(self::TEST_KEY, $serialized);
        $this->assertStringNotContainsString(self::AUDIO_URL, $serialized);
        $this->assertStringNotContainsString('signed-token-xyz-987', $serialized);
        $this->assertStringNotContainsString('audio.example', $serialized);

        foreach (self::SECRET_TEXTS as $text) {
            $this->assertStringNotContainsString($text, $serialized);
        }
    }

    private function requireFfmpeg(): void
    {
        foreach ([['ffmpeg', '-version'], ['ffprobe', '-version']] as $command) {
            try {
                $process = new Process($command);
                $process->setTimeout(5);
                $process->run();

                if (!$process->isSuccessful()) {
                    $this->markTestSkipped('ffmpeg/ffprobe is not available.');
                }
            } catch (Throwable) {
                $this->markTestSkipped('ffmpeg/ffprobe is not available.');
            }
        }
    }

    private function generateStereo(string $output, int $seconds): void
    {
        $process = new Process([
            'ffmpeg', '-nostdin', '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=' . $seconds . ':sample_rate=8000',
            '-f', 'lavfi', '-i', 'anullsrc=r=8000:cl=mono',
            '-filter_complex', '[0:a][1:a]amerge=inputs=2[out]',
            '-map', '[out]', '-t', (string) $seconds, '-ac', '2', '-c:a', 'pcm_s16le',
            $output,
        ]);
        $process->setTimeout(30);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'Could not generate the stereo fixture.');
    }

    private function generateMono(string $output, int $seconds): void
    {
        $process = new Process([
            'ffmpeg', '-nostdin', '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'sine=frequency=440:duration=' . $seconds . ':sample_rate=8000',
            '-t', (string) $seconds, '-ac', '1', '-c:a', 'pcm_s16le',
            $output,
        ]);
        $process->setTimeout(30);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'Could not generate the mono fixture.');
    }

    private function generateLongMono(string $output, int $seconds): void
    {
        $process = new Process([
            'ffmpeg', '-nostdin', '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'anullsrc=r=8000:cl=mono',
            '-t', (string) $seconds, '-ac', '1', '-c:a', 'flac',
            $output,
        ]);
        $process->setTimeout(30);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'Could not generate the long mono fixture.');
    }

    private function ffprobeJson(string $file): array
    {
        $process = new Process([
            'ffprobe', '-v', 'error',
            '-show_entries', 'stream=codec_name,channels,sample_rate:format=duration',
            '-of', 'json',
            $file,
        ]);
        $process->setTimeout(5);
        $process->run();
        $this->assertTrue($process->isSuccessful(), 'ffprobe failed for extracted audio.');

        return json_decode($process->getOutput(), true) ?: [];
    }

    private function meanVolumeDb(string $file): float
    {
        $process = new Process([
            'ffmpeg', '-nostdin', '-hide_banner', '-i', $file,
            '-af', 'volumedetect', '-f', 'null', '-',
        ]);
        $process->setTimeout(10);
        $process->run();

        if (preg_match('/mean_volume:\s*(-?[0-9.]+)\s*dB/', $process->getErrorOutput(), $matches) !== 1) {
            $this->fail('Could not parse volumedetect output.');
        }

        return (float) $matches[1];
    }

    private function deleteTree(string $path): void
    {
        if (is_file($path) || is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $child = $path . DIRECTORY_SEPARATOR . $entry;

            if (is_dir($child) && !is_link($child)) {
                $this->deleteTree($child);
            } else {
                @unlink($child);
            }
        }

        @rmdir($path);
    }
}

class RecordingGroqPreparer extends GroqAudioPreparer
{
    public ?string $lastWorkDir = null;

    public function makeWorkDir(): string
    {
        return $this->lastWorkDir = parent::makeWorkDir();
    }
}

class AdvancingGroqPreparer extends RecordingGroqPreparer
{
    /** @var callable */
    private $onStep;

    public function __construct(callable $onStep)
    {
        $this->onStep = $onStep;
    }

    public function download(string $url, string $dir, int $maxBytes, int $timeoutSeconds): string
    {
        $path = parent::download($url, $dir, $maxBytes, $timeoutSeconds);
        ($this->onStep)('download');

        return $path;
    }

    public function probe(string $file, int $timeout = 5): array
    {
        $metadata = parent::probe($file, $timeout);
        ($this->onStep)('probe');

        return $metadata;
    }

    public function extractChannel(
        string $file,
        int $channelIndex,
        int $channels,
        string $dir,
        int $sampleRate,
        int $timeout
    ): string {
        $path = parent::extractChannel($file, $channelIndex, $channels, $dir, $sampleRate, $timeout);
        ($this->onStep)('extract:' . $channelIndex);

        return $path;
    }
}

class FakeGroqLogger
{
    public array $records = [];

    public function info($message, array $context = []): void
    {
        $this->records[] = [
            'message' => $message,
            'context' => $context,
        ];
    }

    public function __call(string $name, array $arguments): void
    {
        $this->records[] = [
            'message' => $name,
            'context' => $arguments,
        ];
    }
}

class InMemoryGroqRedis
{
    public array $values = [];
    public array $expires = [];

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function incrby(string $key, int $by): int
    {
        $this->values[$key] = (int) ($this->values[$key] ?? 0) + $by;

        return (int) $this->values[$key];
    }

    public function decrby(string $key, int $by): int
    {
        return $this->incrby($key, -$by);
    }

    public function expire(string $key, int $seconds): bool
    {
        $this->expires[$key] = $seconds;

        return true;
    }

    public function setex(string $key, int $seconds, string $value): bool
    {
        $this->values[$key] = $value;
        $this->expires[$key] = $seconds;

        return true;
    }

    public function set(string $key, string $value): bool
    {
        $this->values[$key] = $value;

        return true;
    }

    public function del(string $key): int
    {
        $existed = array_key_exists($key, $this->values);
        unset($this->values[$key], $this->expires[$key]);

        return $existed ? 1 : 0;
    }
}
