<?php

declare(strict_types=1);

namespace Kaveh\Transport;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Kaveh\Jobs\FlushEventsJob;
use Kaveh\Support\Silencer;

/**
 * Cross-request holding list for queued telemetry.
 *
 * Octane and PHP-FPM flush the in-memory buffer at the end of every request, so
 * a batch of 50 never fills and each request used to enqueue its own
 * FlushEventsJob. Events land here first; one scheduled job drains them.
 */
final class PendingFlush
{
    public const KEY = 'kaveh:pending';

    public const LOCK = 'kaveh:flush-scheduled';

    public const LOCK_TTL = 30;

    /** ponytail: Redis list ceiling; a dead worker drops oldest events instead of filling Redis. */
    public const MAX_EVENTS = 5000;

    private static ?bool $redisReady = null;

    /** @var list<string> */
    private array $memory = [];

    private bool $useMemory = false;

    public static function memory(): self
    {
        $pending = new self;
        $pending->useMemory = true;

        return $pending;
    }

    public static function resetRedisProbe(): void
    {
        self::$redisReady = null;
    }

    public function supported(): bool
    {
        if (! (bool) config('kaveh.batch.coalesce', true)) {
            return false;
        }

        return $this->useMemory || $this->redisReady();
    }

    /**
     * @param  list<array<string, mixed>>  $payloads
     */
    public function push(array $payloads): void
    {
        foreach ($payloads as $payload) {
            $encoded = json_encode($payload);
            if ($encoded === false) {
                continue;
            }

            if ($this->useMemory) {
                $this->memory[] = $encoded;

                continue;
            }

            Redis::rpush(self::KEY, $encoded);
        }

        $this->trim();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function drain(int $limit): array
    {
        $payloads = [];

        for ($i = 0; $i < $limit; $i++) {
            $raw = $this->pop();
            if ($raw === null) {
                break;
            }

            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $payloads[] = $decoded;
            }
        }

        return $payloads;
    }

    /**
     * Put drained events back at the head so a failed send can retry them.
     *
     * @param  list<array<string, mixed>>  $payloads
     */
    public function requeue(array $payloads): void
    {
        foreach (array_reverse($payloads) as $payload) {
            $encoded = json_encode($payload);
            if ($encoded === false) {
                continue;
            }

            if ($this->useMemory) {
                array_unshift($this->memory, $encoded);

                continue;
            }

            Redis::lpush(self::KEY, $encoded);
        }
    }

    public function count(): int
    {
        if ($this->useMemory) {
            return count($this->memory);
        }

        return (int) Redis::llen(self::KEY);
    }

    public function schedule(): void
    {
        $queue = (string) config('kaveh.batch.queue', 'default');

        try {
            if (! Cache::add(self::LOCK, 1, self::LOCK_TTL)) {
                return;
            }
        } catch (\Throwable $e) {
            Silencer::report($e);
        }

        try {
            $delay = max(0, (int) config('kaveh.batch.coalesce_delay', 1));
            $job = FlushEventsJob::dispatch([])->onQueue($queue);
            if ($delay > 0) {
                $job->delay(now()->addSeconds($delay));
            }
        } catch (\Throwable $e) {
            $this->unlock();

            throw $e;
        }
    }

    public function unlock(): void
    {
        try {
            Cache::forget(self::LOCK);
        } catch (\Throwable $e) {
            Silencer::report($e);
        }
    }

    private function pop(): ?string
    {
        if ($this->useMemory) {
            $raw = array_shift($this->memory);

            return is_string($raw) ? $raw : null;
        }

        $raw = Redis::lpop(self::KEY);

        return is_string($raw) && $raw !== '' ? $raw : null;
    }

    private function trim(): void
    {
        $extra = $this->count() - self::MAX_EVENTS;
        if ($extra <= 0) {
            return;
        }

        for ($i = 0; $i < $extra; $i++) {
            $this->pop();
        }
    }

    private function redisReady(): bool
    {
        if (self::$redisReady !== null) {
            return self::$redisReady;
        }

        try {
            if (! function_exists('app') || ! app()->bound('redis')) {
                return self::$redisReady = false;
            }

            $pong = Redis::connection()->ping();

            return self::$redisReady = $pong === true || $pong === 'PONG' || $pong === '+PONG';
        } catch (\Throwable) {
            return self::$redisReady = false;
        }
    }
}
