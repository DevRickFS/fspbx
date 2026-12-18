<?php

namespace Tests\Unit;

use App\Http\Controllers\CdrsController;
use App\Services\CallRecordingUrlService;
use App\Services\CallTranscription\CallTranscriptionService;
use App\Services\CdrDataService;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory as AuthFactoryContract;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Session;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use PHPUnit\Framework\TestCase;

class CdrRecordingOptionsScopeTest extends TestCase
{
    private const DOMAIN_A = '11111111-1111-4111-8111-111111111111';
    private const DOMAIN_B = '22222222-2222-4222-8222-222222222222';
    private const EXT_A1 = '33333333-3333-4333-8333-333333333333';
    private const CDR_A1 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const CDR_B1 = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    private const MISSING_CDR = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
    private const TRANSCRIPTION_A1 = 'f1111111-1111-4111-8111-111111111111';
    private const TRANSCRIPTION_B1 = 'f2222222-2222-4222-8222-222222222222';
    private const TEXT_MARKER_A = 'SECRET_AUDIO_TEXT_MARKER_A';
    private const SUMMARY_MARKER_A = 'SECRET_SUMMARY_MARKER_A';
    private const TEXT_MARKER_B = 'SECRET_AUDIO_TEXT_MARKER_B';

    private Container $previousContainer;
    private $previousFacadeApplication;
    private $previousResolver;
    private Manager $db;
    private Store $session;
    private Container $app;
    private CdrRecordingOptionsFakeUrlService $urlService;
    private CdrRecordingOptionsFakeTranscriptionService $transcriptionService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();

        $app = new Container();
        $this->app = $app;
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstances();

        $translator = new Translator(new ArrayLoader(), 'en-us');
        $app->instance('translator', $translator);

        $responseFactory = new class extends ResponseFactory {
            public function __construct()
            {
            }
        };
        $app->instance(ResponseFactory::class, $responseFactory);
        $app->instance(ResponseFactoryContract::class, $responseFactory);

        $app->instance('url', new class {
            public function route($name, $parameters = [], $absolute = true)
            {
                return 'https://example.test/routes/' . $name;
            }
        });

        $this->urlService = new CdrRecordingOptionsFakeUrlService();
        $this->transcriptionService = new CdrRecordingOptionsFakeTranscriptionService();
        $this->transcriptionService->configs[self::DOMAIN_A] = ['enabled' => true];
        $this->transcriptionService->configs[self::DOMAIN_B] = ['enabled' => true];
        $app->instance(CallTranscriptionService::class, $this->transcriptionService);

        $this->db = new Manager($app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->bootEloquent();
        $schema = $this->db->getConnection()->getSchemaBuilder();

        $schema->create('v_xml_cdr', function (Blueprint $table) {
            $table->string('xml_cdr_uuid')->primary();
            $table->string('extension_uuid')->nullable();
            $table->string('domain_uuid')->nullable();
            $table->string('sip_call_id')->nullable();
            $table->string('direction')->nullable();
            $table->string('caller_id_name')->nullable();
            $table->string('caller_id_number')->nullable();
            $table->string('caller_destination')->nullable();
            $table->integer('start_epoch')->nullable();
            $table->integer('duration')->nullable();
            $table->string('status')->nullable();
            $table->string('record_path')->nullable();
            $table->string('record_name')->nullable();
            $table->integer('record_length')->nullable();
        });

        $schema->create('v_extensions', function (Blueprint $table) {
            $table->string('extension_uuid')->primary();
            $table->string('extension')->nullable();
            $table->string('effective_caller_id_name')->nullable();
        });

        $schema->create('call_transcriptions', function (Blueprint $table) {
            $table->string('uuid')->primary();
            $table->string('xml_cdr_uuid')->nullable();
            $table->string('domain_uuid')->nullable();
            $table->string('status')->nullable();
            $table->string('error_message')->nullable();
            $table->text('result_payload')->nullable();
            $table->string('summary_status')->nullable();
            $table->string('summary_error')->nullable();
            $table->text('summary_payload')->nullable();
            $table->timestamps();
        });

        $this->db->getConnection()->table('v_xml_cdr')->insert([
            [
                'xml_cdr_uuid' => self::CDR_A1,
                'extension_uuid' => self::EXT_A1,
                'domain_uuid' => self::DOMAIN_A,
                'sip_call_id' => 'sip-a1',
                'direction' => 'inbound',
                'caller_id_name' => 'Alice Caller',
                'caller_id_number' => null,
                'caller_destination' => null,
                'start_epoch' => null,
                'duration' => 30,
                'status' => 'answered',
                'record_path' => '/recordings/a1',
                'record_name' => 'a1.wav',
                'record_length' => 120,
            ],
            [
                'xml_cdr_uuid' => self::CDR_B1,
                'extension_uuid' => self::EXT_A1,
                'domain_uuid' => self::DOMAIN_B,
                'sip_call_id' => 'SECRET_SIP_ID_B',
                'direction' => 'inbound',
                'caller_id_name' => 'Bob Caller',
                'caller_id_number' => null,
                'caller_destination' => null,
                'start_epoch' => null,
                'duration' => 45,
                'status' => 'answered',
                'record_path' => '/recordings/b1',
                'record_name' => 'b1.wav',
                'record_length' => 180,
            ],
        ]);

        $this->db->getConnection()->table('call_transcriptions')->insert([
            [
                'uuid' => self::TRANSCRIPTION_A1,
                'xml_cdr_uuid' => self::CDR_A1,
                'domain_uuid' => self::DOMAIN_A,
                'status' => 'completed',
                'error_message' => null,
                'result_payload' => json_encode([
                    'text' => self::TEXT_MARKER_A,
                    'utterances' => [
                        ['text' => 'hello from a'],
                    ],
                ]),
                'summary_status' => 'completed',
                'summary_error' => null,
                'summary_payload' => json_encode([
                    'summary' => self::SUMMARY_MARKER_A,
                    'key_points' => ['point a'],
                    'action_items' => ['action a'],
                    'decisions_made' => ['decision a'],
                    'compliance_flags' => ['flag a'],
                    'sentiment_overall' => 'positive',
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'uuid' => self::TRANSCRIPTION_B1,
                'xml_cdr_uuid' => self::CDR_B1,
                'domain_uuid' => self::DOMAIN_B,
                'status' => 'completed',
                'error_message' => null,
                'result_payload' => json_encode([
                    'text' => self::TEXT_MARKER_B,
                    'utterances' => [
                        ['text' => 'hello from b'],
                    ],
                ]),
                'summary_status' => 'completed',
                'summary_error' => null,
                'summary_payload' => json_encode([
                    'summary' => 'Summary B',
                    'key_points' => ['point b'],
                    'action_items' => ['action b'],
                    'decisions_made' => ['decision b'],
                    'compliance_flags' => ['flag b'],
                    'sentiment_overall' => 'neutral',
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $this->session = new Store('testing', new ArraySessionHandler(120));
        $app->instance('session', $this->session);
        $this->session->put('domain_uuid', self::DOMAIN_A);

        $user = (object) ['extension_uuid' => self::EXT_A1];
        $auth = new class($user) {
            public function __construct(public object $user)
            {
            }

            public function user(): object
            {
                return $this->user;
            }
        };
        $app->instance(AuthFactoryContract::class, $auth);
    }

    protected function tearDown(): void
    {
        try {
            $this->db->getConnection()->disconnect();
            if ($this->previousResolver) {
                Model::setConnectionResolver($this->previousResolver);
            } else {
                Model::unsetConnectionResolver();
            }
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->previousFacadeApplication);
            Container::setInstance($this->previousContainer);
        } finally {
            parent::tearDown();
        }
    }

    private function setPermissions(array $names): void
    {
        $this->session->put('permissions', array_map(
            fn ($name) => (object) ['permission_name' => $name],
            $names
        ));
        Session::clearResolvedInstance('session');
    }

    private function fetchOptions(string $cdrUuid)
    {
        $request = Request::create('/api/call-detail-records/recording-options', 'GET', [
            'item_uuid' => $cdrUuid,
        ]);
        $this->app->instance('request', $request);

        return (new CdrsController(new CdrDataService()))->getRecordingOptions($this->urlService);
    }

    public function test_domain_user_cannot_fetch_other_domain_cdr_and_response_matches_missing(): void
    {
        $this->setPermissions([
            'call_recording_play',
            'call_recording_download',
            'transcription_view',
            'transcription_read',
        ]);

        $outOfScope = $this->fetchOptions(self::CDR_B1);
        $missing = $this->fetchOptions(self::MISSING_CDR);

        $expected = [
            'success' => false,
            'errors' => ['server' => ['Failed to fetch item details']],
        ];

        $this->assertSame(404, $outOfScope->getStatusCode());
        $this->assertSame($expected, $outOfScope->getData(true));
        $this->assertSame(404, $missing->getStatusCode());
        $this->assertSame($expected, $missing->getData(true));

        $json = json_encode($outOfScope->getData(true));
        $this->assertStringNotContainsString('audio_url', $json);
        $this->assertStringNotContainsString(self::TEXT_MARKER_B, $json);
        $this->assertStringNotContainsString(self::TEXT_MARKER_A, $json);
        $this->assertStringNotContainsString(self::SUMMARY_MARKER_A, $json);
        $this->assertStringNotContainsString('b1.wav', $json);
        $this->assertStringNotContainsString('SECRET_SIP_ID_B', $json);
        $this->assertStringNotContainsString(self::DOMAIN_B, $json);
        $this->assertCount(0, $this->urlService->calls);
    }

    public function test_same_domain_cdr_returns_audio_url_and_transcription(): void
    {
        $this->setPermissions([
            'call_recording_play',
            'call_recording_download',
            'transcription_view',
            'transcription_read',
        ]);

        $response = $this->fetchOptions(self::CDR_A1);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame(self::CDR_A1, $data['item']['xml_cdr_uuid']);
        $this->assertSame('https://example.test/audio/' . self::CDR_A1, $data['audio_url']);
        $this->assertSame('https://example.test/download/' . self::CDR_A1, $data['download_url']);
        $this->assertTrue($data['isCallTranscriptionServiceEnabled']);
        $this->assertSame(self::TRANSCRIPTION_A1, $data['transcription']['uuid']);
        $this->assertSame(self::TEXT_MARKER_A, $data['transcription']['text']);
        $this->assertSame(self::SUMMARY_MARKER_A, $data['transcription']['summary']);
        $this->assertArrayHasKey('routes', $data);
        $this->assertArrayHasKey('permissions', $data);
        $this->assertArrayNotHasKey('call_transcription', $data['item']);
        $this->assertCount(1, $this->urlService->calls);

        $itemJson = json_encode($data['item']);
        $this->assertStringNotContainsString('call_transcription', $itemJson);
        $this->assertStringNotContainsString('result_payload', $itemJson);
        $this->assertStringNotContainsString('summary_payload', $itemJson);
    }

    public function test_recording_urls_follow_permissions(): void
    {
        $this->setPermissions(['call_recording_download', 'transcription_view']);

        $withoutPlay = $this->fetchOptions(self::CDR_A1);
        $this->assertSame(200, $withoutPlay->getStatusCode());
        $withoutPlayData = $withoutPlay->getData(true);
        $this->assertNull($withoutPlayData['audio_url']);
        $this->assertSame('https://example.test/download/' . self::CDR_A1, $withoutPlayData['download_url']);
        $this->assertCount(1, $this->urlService->calls);

        $this->setPermissions(['call_recording_play', 'transcription_view']);

        $withoutDownload = $this->fetchOptions(self::CDR_A1);
        $this->assertSame(200, $withoutDownload->getStatusCode());
        $withoutDownloadData = $withoutDownload->getData(true);
        $this->assertSame('https://example.test/audio/' . self::CDR_A1, $withoutDownloadData['audio_url']);
        $this->assertNull($withoutDownloadData['download_url']);
        $this->assertCount(2, $this->urlService->calls);

        $this->setPermissions(['transcription_view']);
        $this->urlService->calls = [];

        $withoutAnyRecordingPermission = $this->fetchOptions(self::CDR_A1);
        $this->assertSame(200, $withoutAnyRecordingPermission->getStatusCode());
        $noUrlsData = $withoutAnyRecordingPermission->getData(true);
        $this->assertNull($noUrlsData['audio_url']);
        $this->assertNull($noUrlsData['download_url']);
        $this->assertCount(0, $this->urlService->calls);
    }

    public function test_transcription_content_requires_read_permission(): void
    {
        $this->setPermissions(['call_recording_play', 'transcription_view']);

        $response = $this->fetchOptions(self::CDR_A1);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $transcription = $data['transcription'];

        $this->assertIsArray($transcription);
        $this->assertSame(self::TRANSCRIPTION_A1, $transcription['uuid']);
        $this->assertSame('completed', $transcription['status']);
        $this->assertNull($transcription['error_message']);
        $this->assertSame('completed', $transcription['summary_status']);
        $this->assertNull($transcription['text']);
        $this->assertSame([], $transcription['utterances']);
        $this->assertNull($transcription['summary']);
        $this->assertNull($transcription['key_points']);
        $this->assertNull($transcription['action_items']);
        $this->assertNull($transcription['decisions_made']);
        $this->assertNull($transcription['compliance_flags']);
        $this->assertNull($transcription['sentiment_overall']);

        $json = json_encode($data);
        $this->assertStringNotContainsString(self::TEXT_MARKER_A, $json);
        $this->assertStringNotContainsString(self::SUMMARY_MARKER_A, $json);
        $this->assertStringNotContainsString('result_payload', $json);
        $this->assertStringNotContainsString('summary_payload', $json);
    }

    public function test_disabled_transcription_does_not_leak_payload(): void
    {
        $this->transcriptionService->configs[self::DOMAIN_A] = ['enabled' => false];
        $this->setPermissions([
            'call_recording_play',
            'call_recording_download',
            'transcription_view',
            'transcription_read',
        ]);

        $response = $this->fetchOptions(self::CDR_A1);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertFalse($data['isCallTranscriptionServiceEnabled']);
        $this->assertNull($data['transcription']);
        $this->assertArrayNotHasKey('call_transcription', $data['item']);

        $json = json_encode($data);
        $this->assertStringNotContainsString(self::TEXT_MARKER_A, $json);
        $this->assertStringNotContainsString(self::SUMMARY_MARKER_A, $json);
        $this->assertStringNotContainsString('result_payload', $json);
        $this->assertStringNotContainsString('summary_payload', $json);
    }

    public function test_user_with_xml_cdr_domain_fetches_other_domain_cdr(): void
    {
        $this->setPermissions([
            'xml_cdr_domain',
            'call_recording_play',
            'call_recording_download',
            'transcription_view',
            'transcription_read',
        ]);

        $response = $this->fetchOptions(self::CDR_B1);

        $this->assertSame(200, $response->getStatusCode());
        $data = $response->getData(true);
        $this->assertSame(self::CDR_B1, $data['item']['xml_cdr_uuid']);
        $this->assertSame(self::DOMAIN_B, $data['item']['domain_uuid']);
        $this->assertSame('https://example.test/audio/' . self::CDR_B1, $data['audio_url']);
        $this->assertSame(self::TEXT_MARKER_B, $data['transcription']['text']);
        $this->assertCount(1, $this->urlService->calls);
    }
}

class CdrRecordingOptionsFakeUrlService extends CallRecordingUrlService
{
    public array $calls = [];

    public function __construct()
    {
    }

    public function urlsForCdr(string $xmlCdrUuid, int $ttlSeconds = 600): array
    {
        $this->calls[] = [$xmlCdrUuid, $ttlSeconds];

        return [
            'audio_url' => 'https://example.test/audio/' . $xmlCdrUuid,
            'download_url' => 'https://example.test/download/' . $xmlCdrUuid,
            'filename' => 'recording-' . $xmlCdrUuid . '.wav',
        ];
    }
}

class CdrRecordingOptionsFakeTranscriptionService extends CallTranscriptionService
{
    public array $configs = [];

    public function __construct()
    {
    }

    public function getCachedConfig(?string $domainUuid = null): array
    {
        return $this->configs[$domainUuid] ?? ['enabled' => false];
    }
}
