<?php

namespace Tests\Unit;

use App\Http\Controllers\CallTranscriptionController;
use App\Jobs\SummarizeCallTranscription;
use App\Jobs\TranscribeCdrJob;
use App\Models\CallTranscription;
use App\Services\CallTranscription\CallTranscriptionService;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Factory as AuthFactoryContract;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcherContract;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\Validation\Factory as ValidationFactoryContract;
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
use Illuminate\Validation\Factory as ValidationFactory;
use PHPUnit\Framework\TestCase;

class CallTranscriptionDomainScopeTest extends TestCase
{
    private const DOMAIN_A = '11111111-1111-4111-8111-111111111111';
    private const DOMAIN_B = '22222222-2222-4222-8222-222222222222';
    private const EXT_A1 = '33333333-3333-4333-8333-333333333333';
    private const EXT_A2 = '44444444-4444-4444-8444-444444444444';
    private const CDR_A1 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const CDR_A2 = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    private const CDR_B1 = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    private const CDR_NO_RECORD = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeee1';
    private const MISSING_CDR = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
    private const TRANSCRIPTION_A1 = 'f1111111-1111-4111-8111-111111111111';
    private const TRANSCRIPTION_B1 = 'f2222222-2222-4222-8222-222222222222';
    private const MISSING_TRANSCRIPTION = 'f3333333-3333-4333-8333-333333333333';

    private Container $previousContainer;
    private $previousFacadeApplication;
    private $previousResolver;
    private Manager $db;
    private Store $session;
    private object $user;
    private CallTranscriptionDomainScopeDispatcher $dispatcher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();

        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstances();

        $translator = new Translator(new ArrayLoader(), 'en-us');
        $app->instance('translator', $translator);
        $validation = new ValidationFactory($translator, $app);
        $app->instance('validator', $validation);
        $app->instance(ValidationFactory::class, $validation);
        $app->instance(ValidationFactoryContract::class, $validation);

        $responseFactory = new class extends ResponseFactory {
            public function __construct()
            {
            }
        };
        $app->instance(ResponseFactory::class, $responseFactory);
        $app->instance(ResponseFactoryContract::class, $responseFactory);

        if (! Request::hasMacro('validate')) {
            Request::macro('validate', function (array $rules, ...$params) {
                return validator($this->all(), $rules, ...$params)->validate();
            });
        }

        $app->instance(CallTranscriptionService::class, new class extends CallTranscriptionService {
            public function __construct()
            {
            }

            public function currentProviderKey(?string $domainUuid): ?string
            {
                return 'assemblyai';
            }
        });

        $this->dispatcher = new CallTranscriptionDomainScopeDispatcher();
        $app->instance(BusDispatcherContract::class, $this->dispatcher);

        $this->db = new Manager($app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->bootEloquent();
        $schema = $this->db->getConnection()->getSchemaBuilder();
        $schema->create('v_xml_cdr', function (Blueprint $table) {
            $table->string('xml_cdr_uuid')->primary();
            $table->string('domain_uuid')->nullable();
            $table->string('extension_uuid')->nullable();
            $table->string('record_name')->nullable();
            $table->string('record_path')->nullable();
        });
        $schema->create('call_transcriptions', function (Blueprint $table) {
            $table->string('uuid')->primary();
            $table->string('xml_cdr_uuid')->nullable();
            $table->string('domain_uuid')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
        });
        $this->db->getConnection()->table('v_xml_cdr')->insert([
            [
                'xml_cdr_uuid' => self::CDR_A1,
                'domain_uuid' => self::DOMAIN_A,
                'extension_uuid' => self::EXT_A1,
                'record_name' => 'a1.wav',
                'record_path' => '/recordings/a1.wav',
            ],
            [
                'xml_cdr_uuid' => self::CDR_A2,
                'domain_uuid' => self::DOMAIN_A,
                'extension_uuid' => self::EXT_A2,
                'record_name' => 'a2.wav',
                'record_path' => '/recordings/a2.wav',
            ],
            [
                'xml_cdr_uuid' => self::CDR_B1,
                'domain_uuid' => self::DOMAIN_B,
                'extension_uuid' => self::EXT_A1,
                'record_name' => 'b1.wav',
                'record_path' => '/recordings/b1.wav',
            ],
            [
                'xml_cdr_uuid' => self::CDR_NO_RECORD,
                'domain_uuid' => self::DOMAIN_A,
                'extension_uuid' => self::EXT_A1,
                'record_name' => null,
                'record_path' => '/recordings/no-record.wav',
            ],
        ]);

        $this->session = new Store('testing', new ArraySessionHandler(120));
        $app->instance('session', $this->session);
        $this->session->put('domain_uuid', self::DOMAIN_A);

        $this->user = (object) ['extension_uuid' => self::EXT_A1];
        $user = $this->user;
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

    private function insertTranscription(string $uuid, string $xmlCdrUuid, string $domainUuid): void
    {
        $this->db->getConnection()->table('call_transcriptions')->insert([
            'uuid' => $uuid,
            'xml_cdr_uuid' => $xmlCdrUuid,
            'domain_uuid' => $domainUuid,
            'status' => 'completed',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function transcribe(array $payload)
    {
        $request = Request::create('/call-transcriptions/transcribe', 'POST', $payload);

        return (new CallTranscriptionController())->transcribe($request);
    }

    private function summarize(array $payload)
    {
        $request = Request::create('/call-transcriptions/summarize', 'POST', $payload);

        return (new CallTranscriptionController())->summarize($request);
    }

    public function test_domain_user_cannot_transcribe_cdr_from_other_domain(): void
    {
        $this->setPermissions(['transcription_create']);

        foreach ([null, self::DOMAIN_A, self::DOMAIN_B] as $domainUuid) {
            $payload = ['uuid' => self::CDR_B1];
            if ($domainUuid !== null) {
                $payload['domain_uuid'] = $domainUuid;
            }

            $response = $this->transcribe($payload);

            $this->assertSame(404, $response->getStatusCode());
            $this->assertSame([
                'messages' => ['error' => ['Recording not found.']],
            ], $response->getData(true));
        }

        $this->assertCount(0, $this->dispatcher->dispatched);
        $this->assertSame(0, CallTranscription::count());
    }

    public function test_domain_user_transcribes_own_cdr_using_cdr_domain_not_body_domain(): void
    {
        $this->setPermissions(['transcription_create']);

        $response = $this->transcribe([
            'uuid' => self::CDR_A1,
            'domain_uuid' => self::DOMAIN_B,
            'options' => ['language_code' => 'en'],
        ]);

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame([
            'messages' => ['success' => ['Transcription request queued.']],
        ], $response->getData(true));
        $this->assertCount(1, $this->dispatcher->dispatched);
        $job = $this->dispatcher->dispatched[0];
        $this->assertInstanceOf(TranscribeCdrJob::class, $job);
        $this->assertSame(self::CDR_A1, $job->xmlCdrUuid);
        $this->assertSame(self::DOMAIN_A, $job->domainUuid);
        $this->assertSame(['language_code' => 'en'], $job->overrides);
        $this->assertSame('transcriptions', $job->queue);
    }

    public function test_transcribe_requires_permission(): void
    {
        $this->setPermissions([]);

        $response = $this->transcribe(['uuid' => self::CDR_A1]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([
            'messages' => ['error' => ['You do not have permission to transcribe recordings.']],
        ], $response->getData(true));
        $this->assertCount(0, $this->dispatcher->dispatched);
        $this->assertSame(0, CallTranscription::count());
    }

    public function test_cdr_without_record_name_is_not_transcribed(): void
    {
        $this->setPermissions(['transcription_create']);

        $response = $this->transcribe(['uuid' => self::CDR_NO_RECORD]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([
            'messages' => ['error' => ['Recording not found.']],
        ], $response->getData(true));
        $this->assertCount(0, $this->dispatcher->dispatched);
    }

    public function test_missing_cdr_matches_out_of_scope_response(): void
    {
        $this->setPermissions(['transcription_create']);

        $outOfScope = $this->transcribe(['uuid' => self::CDR_B1]);
        $missing = $this->transcribe(['uuid' => self::MISSING_CDR]);

        $this->assertSame(404, $outOfScope->getStatusCode());
        $this->assertSame($outOfScope->getStatusCode(), $missing->getStatusCode());
        $this->assertSame($outOfScope->getData(true), $missing->getData(true));
        $this->assertCount(0, $this->dispatcher->dispatched);
    }

    public function test_summarize_rejects_transcription_whose_cdr_is_in_other_domain(): void
    {
        $this->setPermissions(['transcription_summary']);
        $this->insertTranscription(self::TRANSCRIPTION_B1, self::CDR_B1, self::DOMAIN_B);

        $response = $this->summarize(['uuid' => self::TRANSCRIPTION_B1]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([
            'messages' => ['error' => ['Transcription not found.']],
        ], $response->getData(true));
        $this->assertCount(0, $this->dispatcher->dispatched);
    }

    public function test_summarize_dispatches_job_for_accessible_transcription(): void
    {
        $this->setPermissions(['transcription_summary']);
        $this->insertTranscription(self::TRANSCRIPTION_A1, self::CDR_A1, self::DOMAIN_A);

        $response = $this->summarize(['uuid' => self::TRANSCRIPTION_A1]);

        $this->assertSame(202, $response->getStatusCode());
        $this->assertSame([
            'messages' => ['success' => ['Summarization request queued.']],
        ], $response->getData(true));
        $this->assertCount(1, $this->dispatcher->dispatched);
        $job = $this->dispatcher->dispatched[0];
        $this->assertInstanceOf(SummarizeCallTranscription::class, $job);
        $this->assertSame(self::TRANSCRIPTION_A1, $job->uuid);
        $this->assertSame('transcriptions', $job->queue);
    }

    public function test_summarize_requires_permission(): void
    {
        $this->setPermissions([]);
        $this->insertTranscription(self::TRANSCRIPTION_A1, self::CDR_A1, self::DOMAIN_A);

        $response = $this->summarize(['uuid' => self::TRANSCRIPTION_A1]);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame([
            'messages' => ['error' => ['You do not have permission to summarize recordings.']],
        ], $response->getData(true));
        $this->assertCount(0, $this->dispatcher->dispatched);
    }

    public function test_missing_transcription_matches_inaccessible_transcription_response(): void
    {
        $this->setPermissions(['transcription_summary']);
        $this->insertTranscription(self::TRANSCRIPTION_B1, self::CDR_B1, self::DOMAIN_B);

        $inaccessible = $this->summarize(['uuid' => self::TRANSCRIPTION_B1]);
        $missing = $this->summarize(['uuid' => self::MISSING_TRANSCRIPTION]);

        $this->assertSame(404, $inaccessible->getStatusCode());
        $this->assertSame($inaccessible->getStatusCode(), $missing->getStatusCode());
        $this->assertSame($inaccessible->getData(true), $missing->getData(true));
        $this->assertCount(0, $this->dispatcher->dispatched);
    }

    public function test_user_with_xml_cdr_domain_transcribes_other_domain_cdr(): void
    {
        $this->setPermissions(['transcription_create', 'xml_cdr_domain']);

        $response = $this->transcribe([
            'uuid' => self::CDR_B1,
            'domain_uuid' => self::DOMAIN_A,
        ]);

        $this->assertSame(202, $response->getStatusCode());
        $this->assertCount(1, $this->dispatcher->dispatched);
        $job = $this->dispatcher->dispatched[0];
        $this->assertInstanceOf(TranscribeCdrJob::class, $job);
        $this->assertSame(self::CDR_B1, $job->xmlCdrUuid);
        $this->assertSame(self::DOMAIN_B, $job->domainUuid);
    }

    public function test_self_only_user_cannot_transcribe_other_extension_in_same_domain(): void
    {
        $this->setPermissions(['transcription_create', 'xml_cdr_view_self_records']);

        $response = $this->transcribe(['uuid' => self::CDR_A2]);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([
            'messages' => ['error' => ['Recording not found.']],
        ], $response->getData(true));
        $this->assertCount(0, $this->dispatcher->dispatched);
    }
}

class CallTranscriptionDomainScopeDispatcher implements BusDispatcherContract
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
