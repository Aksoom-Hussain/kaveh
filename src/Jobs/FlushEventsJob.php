<?php

declare(strict_types=1);

namespace Kaveh\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kaveh\Contracts\EventEnvelope;
use Kaveh\Contracts\IngestBatch;
use Kaveh\Support\Silencer;
use Kaveh\Transport\PendingFlush;
use Kaveh\Transport\RemoteTransport;
use RuntimeException;

final class FlushEventsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 120, 600];

    /**
     * @param  list<array<string, mixed>>  $events
     */
    public function __construct(
        public readonly array $events = [],
    ) {}

    public function handle(RemoteTransport $transport): void
    {
        $pending = $this->pending();
        $payloads = $this->events;
        $drained = [];

        if ($pending instanceof PendingFlush && $pending->supported()) {
            $drained = $pending->drain(IngestBatch::MAX_EVENTS);
            $payloads = array_merge($payloads, $drained);
        }

        $rateLimited = false;
        $shipped = false;

        try {
            $rateLimited = ! $this->ship($transport, $payloads);
            $shipped = ! $rateLimited;
            if ($rateLimited && $pending instanceof PendingFlush && $drained !== []) {
                $pending->requeue($drained);
            }
        } catch (\Throwable $e) {
            if ($pending instanceof PendingFlush && $drained !== []) {
                $pending->requeue($drained);
            }

            throw $e;
        } finally {
            // A failed job is retried by the queue; scheduling another drain here
            // would recurse on the sync driver and double-dispatch on Redis.
            if ($pending instanceof PendingFlush && $pending->supported() && ! $rateLimited) {
                $pending->unlock();
                if ($shipped && $pending->count() > 0) {
                    $pending->schedule();
                }
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $payloads
     * @return bool false when ingest asked us to back off (HTTP 429)
     */
    private function ship(RemoteTransport $transport, array $payloads): bool
    {
        foreach (array_chunk($payloads, IngestBatch::MAX_EVENTS) as $chunk) {
            $envelopes = [];
            foreach ($chunk as $payload) {
                try {
                    $envelopes[] = EventEnvelope::fromArray($payload);
                } catch (\Throwable $e) {
                    // A single unparseable payload must not cost the rest of the batch.
                    Silencer::report($e);
                }
            }

            if ($envelopes === []) {
                continue;
            }

            if (! $transport->send(new IngestBatch($envelopes, gmdate('c')))) {
                $reason = $transport->lastFailure();
                $detail = $reason !== null && $reason !== '' ? " ({$reason})" : '';

                // Rate-limited by the server — requeue with backoff instead of burning
                // a retry attempt and flooding the dashboard with exception events.
                if ($reason !== null && str_contains($reason, 'HTTP 429')) {
                    $this->release(60);

                    return false;
                }

                // Queue worker, not the host request path: throwing is what the
                // retry/backoff machinery is for, and failed_jobs is the dead letter.
                throw new RuntimeException('Kaveh: ingest send failed for '.count($envelopes).' events.'.$detail);
            }
        }

        return true;
    }

    private function pending(): ?PendingFlush
    {
        if (! function_exists('app') || ! app()->bound(PendingFlush::class)) {
            return null;
        }

        $pending = app(PendingFlush::class);

        return $pending instanceof PendingFlush ? $pending : null;
    }
}
