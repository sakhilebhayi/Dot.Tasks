<?php

namespace Tests\Feature\Ea3;

use App\Jobs\SendNotifyEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** EA-3 E-11: an event Dot.Notify never accepts ends in failed_jobs, through a real database queue worker. */
class NotifyFailedJobsTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_abandoned_event_lands_in_failed_jobs(): void
    {
        config([
            'queue.default' => 'database',
            'services.notify' => ['url' => 'https://notify.test/api/ingest/events', 'secret' => 'secret-for-tests', 'platform' => 'tasks', 'timeout' => 2],
        ]);
        Cache::flush();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('down', 503)]);

        dispatch(new SendNotifyEvent(['platform' => 'tasks', 'event' => 'task.due_soon', 'recipient' => ['email' => 'a@b.test'], 'data' => [], 'idempotency_key' => 'k']));

        foreach ([0, 61, 301] as $wait) {
            $this->travel($wait + 60)->seconds(); // past the backoff and the circuit breaker's pause
            $this->artisan('queue:work', ['--once' => true, '--stop-when-empty' => true])->assertSuccessful();
        }

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringContainsString('did not accept the task.due_soon event', (string) DB::table('failed_jobs')->value('exception'));
    }
}
