<?php

namespace App\Services\PromptAnalysis;

use App\Models\Chat;

/**
 * Normalises saved answers for display and compares two of them. Only reads stored data;
 * it never calls the model. Size of prompts or answers is never treated as quality.
 */
class PromptComparison
{
    public function record(Chat $chat): array
    {
        $meta = $chat->prompt_metadata ?? [];
        $diagnostics = $chat->context_details['diagnostics'] ?? [];
        $sections = $meta['sections'] ?? [];
        $answerCall = $chat->llm_prompt_messages['answer'] ?? null;
        $capture = $meta['capture'] ?? null;

        return [
            'chat' => $chat,
            'has_prompt' => is_array($answerCall) && ! empty($answerCall['messages']),
            'capture' => $capture,
            'capture_label' => $this->captureLabel($capture, $chat),
            'question' => $chat->user_message,
            'answer' => $chat->ai_response,
            'requested_mode' => $chat->context_mode ?? ($meta['requested_mode'] ?? null),
            'executed_mode' => $meta['executed_mode'] ?? ($diagnostics['executed_mode'] ?? null),
            'route' => $meta['route'] ?? ($diagnostics['route'] ?? null),
            'status' => $meta['status'] ?? $chat->context_status,
            'provider' => $meta['provider'] ?? ($answerCall['provider'] ?? null),
            'model' => $meta['model'] ?? ($answerCall['model'] ?? null),
            'messages' => $answerCall['messages'] ?? [],
            'auxiliary' => $chat->llm_prompt_messages['auxiliary'] ?? [],
            'system' => $sections['system'] ?? null,
            'history' => $sections['history'] ?? [],
            'question_block' => $sections['question'] ?? null,
            'evidence' => $sections['evidence'] ?? ($chat->context_details['sources'] ?? []),
            'evidence_from_capture' => isset($sections['evidence']),
            'evidence_blocks' => $sections['evidence_blocks'] ?? [],
            'retrieved' => $meta['retrieved_chunks'] ?? [],
            'omitted' => $meta['omitted_sources'] ?? ($diagnostics['omitted_sources'] ?? []),
            'issues' => $meta['issues'] ?? ($diagnostics['issues'] ?? []),
            'citations' => $meta['citations'] ?? ($diagnostics['citations'] ?? []),
            'unsupported' => $meta['unsupported_citation_labels'] ?? ($diagnostics['unsupported_citation_labels'] ?? []),
            'context_tokens' => $meta['estimates']['legal_context_tokens'] ?? ($diagnostics['estimated_legal_context_tokens'] ?? null),
            'prompt_tokens' => $meta['estimates']['prompt_tokens'] ?? null,
            'input_tokens' => $meta['provider_usage']['answer_input_tokens'] ?? null,
            'output_tokens' => $meta['provider_usage']['answer_output_tokens'] ?? null,
            'timing' => $meta['timing_ms'] ?? array_intersect_key($diagnostics, array_flip(['retrieval_ms', 'expansion_ms', 'generation_ms', 'total_ms'])),
            'history_snapshot' => $meta['history_snapshot'] ?? null,
        ];
    }

    private function captureLabel(?string $capture, Chat $chat): string
    {
        return match ($capture) {
            'full' => 'Exact prompt stored',
            'redacted' => 'Exact prompt stored (secrets redacted)',
            'metadata_only' => 'Metadata only (prompt text not stored by configuration)',
            'omitted_size_limit' => 'Prompt omitted: larger than the storage limit',
            'no_llm_call' => 'No model call (answered without the LLM)',
            'disabled' => 'Prompt logging disabled',
            'failed', 'rejected_invalid' => 'Prompt capture failed',
            'pruned' => 'Prompt text removed by retention policy',
            default => $chat->prompt_metadata === null ? 'Not captured (answer saved before prompt logging)' : 'Unknown capture state',
        };
    }

    public function compare(Chat $a, Chat $b): array
    {
        $left = $this->record($a);
        $right = $this->record($b);

        return [
            'left' => $left,
            'right' => $right,
            'evidence' => $this->diff($left['evidence'], $right['evidence'], fn ($item) => $this->sourceKey($item)),
            'retrieved' => $this->diff($left['retrieved'], $right['retrieved'], fn ($item) => $this->sourceKey($item).'|'.md5((string) ($item['text'] ?? ''))),
            'answer' => $this->answerDiff($left['answer'], $right['answer']),
            'warnings' => $this->warnings($left, $right),
        ];
    }

    private function sourceKey(array $item): string
    {
        if (! empty($item['node_id'])) {
            return 'node:'.$item['node_id'];
        }
        if (! empty($item['case_law_id'])) {
            return 'case:'.$item['case_law_id'];
        }

        return 'text:'.md5((string) ($item['text'] ?? ''));
    }

    /** Rows of [key, left item|null, right item|null, state] with state common|changed|left_only|right_only. */
    private function diff(array $left, array $right, callable $key): array
    {
        $byKey = [];
        foreach ([0 => $left, 1 => $right] as $side => $items) {
            foreach ($items as $item) {
                if (is_array($item)) {
                    $byKey[$key($item)][$side] ??= $item;
                }
            }
        }
        $rows = [];
        foreach ($byKey as $k => $pair) {
            [$l, $r] = [$pair[0] ?? null, $pair[1] ?? null];
            $state = match (true) {
                $l && ! $r => 'left_only',
                $r && ! $l => 'right_only',
                ($l['text'] ?? null) === ($r['text'] ?? null) => 'common',
                default => 'changed',
            };
            $rows[] = ['key' => $k, 'left' => $l, 'right' => $r, 'state' => $state];
        }

        return $rows;
    }

    private function answerDiff(string $left, string $right): array
    {
        $split = fn (string $text) => array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?])\s+|\n+/', $text) ?: [])));
        [$l, $r] = [$split($left), $split($right)];

        return [
            'identical' => trim($left) === trim($right),
            'left' => array_map(fn ($s) => ['text' => $s, 'shared' => in_array($s, $r, true)], $l),
            'right' => array_map(fn ($s) => ['text' => $s, 'shared' => in_array($s, $l, true)], $r),
        ];
    }

    private function warnings(array $left, array $right): array
    {
        $warnings = [];
        if (trim($left['question']) !== trim($right['question'])) {
            $warnings[] = 'The two answers are for different questions.';
        }
        if ($left['requested_mode'] === $right['requested_mode']) {
            $warnings[] = 'Both answers used the same requested mode.';
        }
        if ($left['route'] && $right['route'] && $left['route'] !== $right['route']) {
            $warnings[] = "Different pipelines ran ({$left['route']} vs {$right['route']}): differences are not only due to context strategy.";
        }
        if ($left['model'] && $right['model'] && ($left['model'] !== $right['model'] || $left['provider'] !== $right['provider'])) {
            $warnings[] = 'Different model configuration was used.';
        }
        if (! $left['has_prompt'] || ! $right['has_prompt']) {
            $warnings[] = 'At least one answer has no stored prompt, so prompt-level fairness cannot be verified.';
        } elseif ($left['history'] !== $right['history']) {
            $warnings[] = 'The conversation history in the two prompts differs.';
        }
        $leftRetrieved = array_map(fn ($c) => ($c['node_id'] ?? '').'|'.($c['text'] ?? ''), $left['retrieved']);
        $rightRetrieved = array_map(fn ($c) => ($c['node_id'] ?? '').'|'.($c['text'] ?? ''), $right['retrieved']);
        if ($left['retrieved'] && $right['retrieved'] && $leftRetrieved !== $rightRetrieved) {
            $warnings[] = 'Retrieval returned different chunks for the two runs (index or data may have changed).';
        }
        $versions = fn (array $record) => collect($record['evidence'])->filter(fn ($e) => ! empty($e['node_id']))
            ->mapWithKeys(fn ($e) => [$e['node_id'] => [$e['version_no'] ?? null, $e['updated_at'] ?? null]]);
        $lv = $versions($left);
        $rv = $versions($right);
        foreach ($lv as $node => $version) {
            if (isset($rv[$node]) && $rv[$node] !== $version && $version !== [null, null] && $rv[$node] !== [null, null]) {
                $warnings[] = 'Legal source data changed between the two runs (different version or update time).';
                break;
            }
        }

        return $warnings;
    }
}
