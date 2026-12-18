<?php

use App\Services\CallTranscription\GroqSummaryLimiter;
use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\TestCase;

class GroqSummaryLimiterTest extends TestCase
{
    private Container $previousContainer;
    private $previousFacadeApplication;
    private FakeGroqSummaryRedis $redis;
    private GroqSummaryLimiter $limiter;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $app = new Container();
        Container::setInstance($app);
        Facade::setFacadeApplication($app);
        Facade::clearResolvedInstance('redis');

        Redis::swap($this->redis = new FakeGroqSummaryRedis());
        $this->limiter = new GroqSummaryLimiter(80);
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstance('redis');
        Facade::setFacadeApplication($this->previousFacadeApplication);
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    public function test_eighty_reservations_succeed_and_the_81st_is_rejected_without_changing_the_counter(): void
    {
        $now = Carbon::parse('2026-12-18 12:00:00', 'UTC');

        for ($i = 0; $i < 80; $i++) {
            $this->assertTrue($this->limiter->reserve($now), "Reservation #{$i} should succeed");
        }

        $this->assertSame(80, $this->limiter->usedCalls($now));
        $this->assertFalse($this->limiter->reserve($now));
        $this->assertSame(80, $this->limiter->usedCalls($now));
        $this->assertTrue($this->limiter->isExhausted($now));
        $this->assertSame(129600, $this->redis->expires[$this->limiter->dayKey($now)]);
    }

    public function test_release_never_makes_the_counter_negative(): void
    {
        $now = Carbon::parse('2026-12-18 12:00:00', 'UTC');

        $this->assertTrue($this->limiter->reserve($now));
        $this->limiter->release($now);
        $this->assertSame(0, $this->limiter->usedCalls($now));

        $this->limiter->release($now);
        $this->assertSame(0, $this->limiter->usedCalls($now));
        $this->assertSame(129600, $this->redis->expires[$this->limiter->dayKey($now)]);
    }

    public function test_block_prevents_reservations_until_the_next_utc_day(): void
    {
        $now = Carbon::parse('2026-12-18 12:00:00', 'UTC');

        $this->limiter->blockUntilNextUtcDay($now);

        $this->assertFalse($this->limiter->reserve($now));
        $this->assertSame(0, $this->limiter->usedCalls($now));
        $this->assertTrue($this->limiter->isExhausted($now));

        $blockKey = $this->limiter->blockKey($now);
        $this->assertSame('1', $this->redis->values[$blockKey]);
        $expectedTtl = Carbon::parse('2026-12-19 00:00:00', 'UTC')->getTimestamp() - $now->getTimestamp() + 1;
        $this->assertSame($expectedTtl, $this->redis->expires[$blockKey]);
    }

    public function test_next_day_starts_a_fresh_counter_and_is_not_blocked(): void
    {
        $now = Carbon::parse('2026-12-18 12:00:00', 'UTC');
        $nextDay = $now->copy()->addDay();

        for ($i = 0; $i < 80; $i++) {
            $this->limiter->reserve($now);
        }
        $this->limiter->blockUntilNextUtcDay($now);

        $this->assertFalse($this->limiter->reserve($now));
        $this->assertSame(0, $this->limiter->usedCalls($nextDay));
        $this->assertFalse($this->limiter->isExhausted($nextDay));
        $this->assertTrue($this->limiter->reserve($nextDay));
        $this->assertSame(1, $this->limiter->usedCalls($nextDay));
        $this->assertSame(80, $this->limiter->usedCalls($now));
    }
}

class FakeGroqSummaryRedis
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
}
