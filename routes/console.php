<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Prompt Analysis retention: reduce prompt logs older than PROMPT_LOG_RETENTION_DAYS to
// metadata (identifiers, modes, counts, timings). Chat answers themselves are untouched.
Artisan::command('prompts:prune {--days= : Override PROMPT_LOG_RETENTION_DAYS}', function (\App\Services\PromptAnalysis\PromptLogSanitizer $sanitizer) {
    $days = $this->option('days') ?? config('prompt_analysis.retention_days');
    if ($days === null || $days === '') {
        $this->info('No retention period configured; nothing pruned.');

        return;
    }
    $pruned = 0;
    \App\Models\Chat::withComparisons()->whereNotNull('prompt_metadata')
        ->where('created_at', '<', now()->subDays((int) $days))
        ->where(fn ($q) => $q->whereNotNull('llm_prompt_messages')->orWhere('prompt_metadata->capture', '!=', 'pruned'))
        ->chunkById(200, function ($chats) use ($sanitizer, &$pruned) {
            foreach ($chats as $chat) {
                $chat->forceFill([
                    'llm_prompt_messages' => null,
                    'prompt_metadata' => ['capture' => 'pruned'] + $sanitizer->stripText($chat->prompt_metadata ?? []),
                ])->saveQuietly();
                $pruned++;
            }
        });
    $this->info("Pruned prompt text from {$pruned} chat(s).");
})->purpose('Remove stored prompt text older than the retention period');

if (config('prompt_analysis.retention_days') !== null) {
    \Illuminate\Support\Facades\Schedule::command('prompts:prune')->daily();
}
