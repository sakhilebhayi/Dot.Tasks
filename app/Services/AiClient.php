<?php

namespace App\Services;

use App\Models\AiBreakdownLog;
use App\Models\Task;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The one way out to the AI model. It stays off until there is both a key and a monthly token cap; a company past its
 * cap for the month stops, and each person is limited to a few calls a minute. Every call that goes out is logged with what it used. It only ever hands text back: nothing here changes a
 * task, so a person always decides.
 */
class AiClient
{
    private const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    public function isConfigured(): bool
    {
        return filled(config('services.anthropic.api_key')) && (int) config('services.anthropic.monthly_token_cap') > 0;
    }

    /**
     * Whether a company has used its allowance this month. ANTHROPIC_MONTHLY_TOKEN_CAP is per company (team), so one
     * company using its share never switches AI off for the others (EA-1, S-04).
     */
    public function overCap(int $teamId): bool
    {
        $teamTasks = DB::table('tasks')
            ->join('task_lists', 'task_lists.id', '=', 'tasks.task_list_id')
            ->where('task_lists.team_id', $teamId)
            ->select('tasks.id');

        return AiBreakdownLog::where('created_at', '>=', Carbon::now()->startOfMonth())
            ->whereIn('task_id', $teamTasks)
            ->sum('tokens_used') >= (int) config('services.anthropic.monthly_token_cap');
    }

    /** One person's calls a minute (ANTHROPIC_PER_USER_PER_MINUTE, default 10), counted whether or not they go out. */
    private function tooFast(int $userId): bool
    {
        $key = 'ai:'.$userId;

        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('services.anthropic.per_user_per_minute', 10)))) {
            return true;
        }

        RateLimiter::hit($key, 60);

        return false;
    }

    /**
     * @param  array<string, mixed>  $schema  the JSON shape the answer must take
     * @return array{ok: bool, text?: string, reason?: string}
     */
    public function ask(Task $task, int $userId, string $prompt, array $schema): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'reason' => 'not_configured'];
        }

        if ($this->tooFast($userId)) {
            return ['ok' => false, 'reason' => 'rate_limited'];
        }

        if ($this->overCap((int) DB::table('task_lists')->where('id', $task->task_list_id)->value('team_id'))) {
            return ['ok' => false, 'reason' => 'over_cap'];
        }

        try {
            $response = Http::withHeaders([
                'x-api-key' => (string) config('services.anthropic.api_key'),
                'anthropic-version' => (string) config('services.anthropic.version'),
                'anthropic-beta' => 'server-side-fallback-2026-07-01',
            ])
                ->acceptJson()
                ->timeout((int) config('services.anthropic.timeout', 60))
                ->post(self::ENDPOINT, [
                    'model' => config('services.anthropic.model'),
                    'fallbacks' => 'default',
                    'max_tokens' => 4000,
                    'output_config' => ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => $schema]],
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                ]);
        } catch (ConnectionException $e) {
            Log::error('Ai API unreachable', ['task_id' => $task->id, 'error' => $e->getMessage()]);
            $this->record($task, $userId, $prompt, '[unavailable:unreachable]');

            return ['ok' => false, 'reason' => 'unreachable'];
        }

        if (! $response->successful()) {
            Log::error('Ai API error', ['task_id' => $task->id, 'status' => $response->status(), 'error_type' => $response->json('error.type')]);
            $this->record($task, $userId, $prompt, trim('[unavailable:api_error] HTTP '.$response->status().' '.$response->json('error.type')));

            return ['ok' => false, 'reason' => 'api_error'];
        }

        $used = (int) $response->json('usage.input_tokens') + (int) $response->json('usage.output_tokens');

        if ($response->json('stop_reason') === 'refusal') {
            $this->record($task, $userId, $prompt, '[unavailable:refusal]', $used);

            return ['ok' => false, 'reason' => 'refused'];
        }

        $text = $this->text($response->json('content', []));
        $this->record($task, $userId, $prompt, $text, $used);

        return ['ok' => true, 'text' => $text];
    }

    public function note(Task $task, int $userId, string $prompt, string $text): void
    {
        AiBreakdownLog::where('task_id', $task->id)->where('user_id', $userId)->latest('id')->first()?->update(['response' => $text]);
    }

    private function record(Task $task, int $userId, string $prompt, string $response, ?int $used = null): void
    {
        AiBreakdownLog::create(['task_id' => $task->id, 'user_id' => $userId, 'prompt' => $prompt, 'response' => $response, 'tokens_used' => $used]);
    }

    /** @param  array<int, mixed>  $content */
    private function text(array $content): string
    {
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'text') {
                return (string) ($block['text'] ?? '');
            }
        }

        return '';
    }
}
