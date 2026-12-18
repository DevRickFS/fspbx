<?php

namespace Tests\Unit;

use App\Models\CDR;
use App\Services\CallTranscription\AccessibleCdrResolver;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;

class AccessibleCdrResolverTest extends TestCase
{
    private const DOMAIN_A = '11111111-1111-4111-8111-111111111111';
    private const DOMAIN_B = '22222222-2222-4222-8222-222222222222';
    private const EXT_A1 = '33333333-3333-4333-8333-333333333333';
    private const EXT_A2 = '44444444-4444-4444-8444-444444444444';
    private const CDR_A1 = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const CDR_A2 = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    private const CDR_B1 = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';
    private const MISSING_CDR = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';

    private Container $previousContainer;
    private $previousFacadeApplication;
    private $previousResolver;
    private Manager $db;
    private Store $session;
    private object $auth;
    private object $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->previousResolver = Model::getConnectionResolver();

        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);

        $this->db = new Manager($app);
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $this->db->bootEloquent();
        $this->db->getConnection()->getSchemaBuilder()->create('v_xml_cdr', function (Blueprint $table) {
            $table->string('xml_cdr_uuid')->primary();
            $table->string('domain_uuid')->nullable();
            $table->string('extension_uuid')->nullable();
            $table->string('record_name')->nullable();
            $table->string('record_path')->nullable();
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
        ]);

        $this->session = new Store('testing', new ArraySessionHandler(120));
        $app->instance('session', $this->session);
        $this->session->put('domain_uuid', self::DOMAIN_A);

        $this->user = (object) ['extension_uuid' => self::EXT_A1];
        $user = $this->user;
        $this->auth = new class($user) {
            public function __construct(public object $user)
            {
            }

            public function user(): object
            {
                return $this->user;
            }
        };
        $app->instance(\Illuminate\Contracts\Auth\Factory::class, $this->auth);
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
    }

    public function test_domain_user_finds_cdr_from_own_domain(): void
    {
        $this->setPermissions([]);

        $cdr = (new AccessibleCdrResolver())->find(self::CDR_A1, ['record_name']);

        $this->assertInstanceOf(CDR::class, $cdr);
        $this->assertSame(self::CDR_A1, $cdr->xml_cdr_uuid);
        $this->assertSame(self::DOMAIN_A, $cdr->domain_uuid);
        $this->assertSame(self::EXT_A1, $cdr->extension_uuid);
        $this->assertSame('a1.wav', $cdr->record_name);
    }

    public function test_domain_user_cannot_find_cdr_from_other_domain(): void
    {
        $this->setPermissions([]);

        $this->assertNull((new AccessibleCdrResolver())->find(self::CDR_B1));
    }

    public function test_user_with_xml_cdr_domain_finds_cdr_from_other_domain(): void
    {
        $this->setPermissions(['xml_cdr_domain']);

        $cdr = (new AccessibleCdrResolver())->find(self::CDR_B1);

        $this->assertInstanceOf(CDR::class, $cdr);
        $this->assertSame(self::DOMAIN_B, $cdr->domain_uuid);
    }

    public function test_session_without_domain_and_without_domain_permission_returns_null(): void
    {
        $this->setPermissions([]);
        $this->session->forget('domain_uuid');

        $this->assertNull((new AccessibleCdrResolver())->find(self::CDR_A1));
    }

    public function test_invalid_or_missing_uuid_returns_null(): void
    {
        $this->setPermissions(['xml_cdr_domain']);

        $resolver = new AccessibleCdrResolver();
        $this->assertNull($resolver->find('not-a-uuid'));
        $this->assertNull($resolver->find(self::MISSING_CDR));
    }

    public function test_self_only_user_limited_to_own_extension_within_domain(): void
    {
        $this->setPermissions(['xml_cdr_view_self_records']);

        $resolver = new AccessibleCdrResolver();
        $own = $resolver->find(self::CDR_A1);
        $this->assertInstanceOf(CDR::class, $own);
        $this->assertSame(self::CDR_A1, $own->xml_cdr_uuid);

        $this->assertNull($resolver->find(self::CDR_A2));
    }

    public function test_self_only_user_without_extension_returns_null(): void
    {
        $this->setPermissions(['xml_cdr_view_self_records']);
        $this->user->extension_uuid = null;

        $this->assertNull((new AccessibleCdrResolver())->find(self::CDR_A1));
    }

    public function test_user_with_self_and_all_records_view_finds_any_cdr_in_own_domain(): void
    {
        $this->setPermissions(['xml_cdr_view_self_records', 'xml_cdr_view_all_records']);

        $resolver = new AccessibleCdrResolver();
        $own = $resolver->find(self::CDR_A1);
        $other = $resolver->find(self::CDR_A2);

        $this->assertInstanceOf(CDR::class, $own);
        $this->assertInstanceOf(CDR::class, $other);
        $this->assertSame(self::CDR_A2, $other->xml_cdr_uuid);
        $this->assertNull($resolver->find(self::CDR_B1));
    }
}
