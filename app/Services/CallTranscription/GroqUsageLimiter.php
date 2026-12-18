<?php

namespace App\Services\CallTranscription;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Redis;

class GroqUsageLimiter
{
    public const KEY_PREFIX = 'groq:transcription:audio:';
    public const BLOCK_KEY_PREFIX = 'groq:transcription:daily-block:';
    private const KEY_TTL_SECONDS = 129600; // 36 hours

    private ?int $dailyLimitSeconds;

    public function __construct(?int $dailyLimitSeconds = null)
    {
        $this->dailyLimitSeconds = $dailyLimitSeconds;
    }

    public function limit(): int
    {
        return $this->dailyLimitSeconds ?? (int) config('services.groq.daily_audio_seconds', 24000);
    }

    public function dayKey(?CarbonInterface $now = null): string
    {
        return self::KEY_PREFIX . $this->utcDay($now);
    }

    public function blockKey(?CarbonInterface $now = null): string
    {
        return self::BLOCK_KEY_PREFIX . $this->utcDay($now);
    }

    public function usedSeconds(?CarbonInterface $now = null): int
    {
        return (int) Redis::get($this->dayKey($now));
    }

    public function isBlocked(?CarbonInterface $now = null): bool
    {
        return (bool) Redis::get($this->blockKey($now));
    }

    public function isExhausted(?CarbonInterface $now = null): bool
    {
        return $this->isBlocked($now) || $this->usedSeconds($now) >= $this->limit();
    }

    /**
     * Atomically reserve seconds in the UTC daily counter.
     * Returns false and rolls back this reservation when the limit would be exceeded.
     */
    public function reserve(int $seconds, ?CarbonInterface $now = null): bool
    {
        if ($seconds <= 0) {
            return true;
        }

        if ($this->isBlocked($now)) {
            return false;
        }

        $key = $this->dayKey($now);
        $newValue = (int) Redis::incrby($key, $seconds);

        if ($newValue === $seconds) {
            Redis::expire($key, self::KEY_TTL_SECONDS);
        }

        if ($newValue > $this->limit()) {
            Redis::decrby($key, $seconds);
            return false;
        }

        return true;
    }

    public function release(int $seconds, ?CarbonInterface $now = null): void
    {
        if ($seconds <= 0) {
            return;
        }

        $key = $this->dayKey($now);
        $newValue = (int) Redis::decrby($key, $seconds);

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
