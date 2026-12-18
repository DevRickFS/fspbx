<?php

namespace App\Services\CallTranscription;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Redis;

class GroqSummaryLimiter
{
    public const KEY_PREFIX = 'groq:summary_calls:';
    public const BLOCK_KEY_PREFIX = 'groq:summary_calls:blocked:';
    private const KEY_TTL_SECONDS = 129600; // 36 hours

    private ?int $dailyLimitCalls;

    public function __construct(?int $dailyLimitCalls = null)
    {
        $this->dailyLimitCalls = $dailyLimitCalls;
    }

    public function limit(): int
    {
        return $this->dailyLimitCalls ?? (int) config('services.groq.summary_daily_max', 80);
    }

    public function dayKey(?CarbonInterface $now = null): string
    {
        return self::KEY_PREFIX . $this->utcDay($now);
    }

    public function blockKey(?CarbonInterface $now = null): string
    {
        return self::BLOCK_KEY_PREFIX . $this->utcDay($now);
    }

    public function usedCalls(?CarbonInterface $now = null): int
    {
        return (int) Redis::get($this->dayKey($now));
    }

    public function isBlocked(?CarbonInterface $now = null): bool
    {
        return (bool) Redis::get($this->blockKey($now));
    }

    public function isExhausted(?CarbonInterface $now = null): bool
    {
        return $this->isBlocked($now) || $this->usedCalls($now) >= $this->limit();
    }

    /**
     * Atomically reserve one summary call in the UTC daily counter.
     * Returns false and rolls back this reservation when the limit would be exceeded.
     */
    public function reserve(?CarbonInterface $now = null): bool
    {
        if ($this->isBlocked($now)) {
            return false;
        }

        $key = $this->dayKey($now);
        $newValue = (int) Redis::incrby($key, 1);

        if ($newValue === 1) {
            Redis::expire($key, self::KEY_TTL_SECONDS);
        }

        if ($newValue > $this->limit()) {
            Redis::decrby($key, 1);
            return false;
        }

        return true;
    }

    public function release(?CarbonInterface $now = null): void
    {
        $key = $this->dayKey($now);
        $newValue = (int) Redis::decrby($key, 1);

        if ($newValue < 0) {
            Redis::incrby($key, -$newValue);
        }

        Redis::expire($key, self::KEY_TTL_SECONDS);
    }

    /**
     * Treat a long Retry-After as a daily limit and block until the next UTC day.
     */
    public function blockUntilNextUtcDay(?CarbonInterface $now = null): void
    {
        $now = $this->normalizeNow($now);
        $nextDay = $now->copy()->utc()->addDay()->startOfDay();
        $ttl = max(1, $nextDay->getTimestamp() - $now->getTimestamp() + 1);

        Redis::setex($this->blockKey($now), $ttl, '1');
    }

    private function utcDay(?CarbonInterface $now = null): string
    {
        return $this->normalizeNow($now)->format('Y-m-d');
    }

    private function normalizeNow(?CarbonInterface $now): Carbon
    {
        $now = $now ? Carbon::instance($now) : Carbon::now('UTC');

        return $now->copy()->utc();
    }
}
