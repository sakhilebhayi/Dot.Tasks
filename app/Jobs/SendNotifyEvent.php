<?php

namespace App\Jobs;

use App\Services\Notify\NotifyClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Delivers one event to Dot.Notify off the request path, and only after the transaction that raised it has
 * committed. Retries (3 tries, with backoff) while Notify is down, gives up quietly on a refusal, and never
 * throws: an email that cannot be sent must not break anything. After the last try it is marked failed, so it
 * lands in failed_jobs for the Guardian's watch (EA-3 E-11).
 * Needs a queue worker (php artisan queue:work); with QUEUE_CONNECTION=sync it runs inline.
 */
class SendNotifyEvent implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public int $timeout = 15;

    /**
     * The payload is fixed when the event is raised (it carries the recipient address, the only place one
     * travels); the signature and timestamp are made at send time.
     *
     * @param  array<string, mixed>  $payload
     */
    public function __construct(public array $payload)
    {
        $this->afterCommit();
    }

    /**
     * Longer than the circuit breaker's one minute pause, so a retry after an outage finds it closed.
     *
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(NotifyClient $client): void
    {
        try {
            $outcome = $client->deliver($this->payload);
        } catch (Throwable) {
            $outcome = NotifyClient::RETRY;
        }

        if ($outcome !== NotifyClient::RETRY) {
            return;
        }

        try {
            if ($this->job && $this->attempts() < $this->tries) {
                $this->release($this->backoff()[min($this->attempts() - 1, count($this->backoff()) - 1)] ?? 60);

                return;
            }

            if ($this->job) {
                Log::warning('Dot.Notify event abandoned after repeated failures.', ['event' => $this->payload['event'] ?? null]);
                // EA-3 E-11: recorded in failed_jobs (the worker logs it), where the Guardian's failed-jobs check sees
                // it. fail() marks the job failed without throwing, so nothing else is disturbed.
                $this->fail(new RuntimeException('Dot.Notify did not accept the '.($this->payload['event'] ?? 'unknown').' event after '.$this->tries.' tries.'));
            }
        } catch (Throwable) {
            // Nothing a notification email does may fail the worker.
        }
    }
}
