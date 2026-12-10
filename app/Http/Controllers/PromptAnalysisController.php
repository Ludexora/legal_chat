<?php

namespace App\Http\Controllers;

use App\Models\Chat;
use App\Services\BackendApiClient;
use App\Services\PromptAnalysis\PromptComparison;
use App\Services\PromptAnalysis\PromptLogSanitizer;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Prompt History & Analysis. Every query is restricted to chats in the signed-in user's own
 * sessions; other users' chats are indistinguishable from missing ones (404).
 */
class PromptAnalysisController extends Controller
{
    private const RECONSTRUCTED_TURNS = 10;

    private function owned(): Builder
    {
        return Chat::withComparisons()->whereHas('chatSession', fn (Builder $q) => $q->where('user_id', Auth::id()));
    }

    private function find(int $id): Chat
    {
        return $this->owned()->whereKey($id)->firstOrFail();
    }

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'mode' => ['nullable', 'in:light,advanced'],
            'captured' => ['nullable', 'boolean'],
        ]);
        $chats = $this->owned()
            ->when($filters['mode'] ?? null, fn (Builder $q, $mode) => $q->where('context_mode', $mode))
            ->when(isset($filters['captured']), fn (Builder $q) => $filters['captured']
                ? $q->whereNotNull('llm_prompt_messages') : $q->whereNull('llm_prompt_messages'))
            ->latest('id')
            ->paginate(25, ['id', 'user_message', 'context_mode', 'context_status', 'prompt_metadata',
                'llm_prompt_messages', 'comparison_group', 'comparison_of_chat_id', 'chat_session_id', 'created_at'])
            ->withQueryString();

        return view('prompt-analysis.index', ['chats' => $chats, 'filters' => $filters]);
    }

    public function show(int $chat, PromptComparison $comparison): View
    {
        $record = $comparison->record($this->find($chat));
        $chatModel = $record['chat'];
        $related = $chatModel->comparison_group
            ? $this->owned()->where('comparison_group', $chatModel->comparison_group)->whereKeyNot($chatModel->id)
                ->get(['id', 'context_mode', 'comparison_of_chat_id', 'created_at'])
            : collect();

        return view('prompt-analysis.show', ['record' => $record, 'related' => $related]);
    }

    public function compare(Request $request, PromptComparison $comparison): View|RedirectResponse
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'size:2'],
            'ids.*' => ['integer', 'distinct'],
        ])['ids'];
        $chats = collect($ids)->map(fn ($id) => $this->find((int) $id));
        // Light on the left, Advanced on the right, when the pair has one of each.
        $chats = $chats->sortBy(fn (Chat $c) => $c->context_mode === 'advanced' ? 1 : 0)->values();

        return view('prompt-analysis.compare', $comparison->compare($chats[0], $chats[1]));
    }

    /**
     * Explicit user action: answer the same saved question again in the other mode, with the
     * history snapshot captured for the original answer. The new answer is stored as a separate
     * comparison row that never joins the conversation or its history.
     */
    public function runComparison(int $chat, BackendApiClient $apiClient, PromptLogSanitizer $sanitizer): RedirectResponse
    {
        $original = $this->find($chat);
        abort_if($original->comparison_of_chat_id !== null || ! in_array($original->context_mode, ['light', 'advanced'], true), 422);
        $mode = $original->context_mode === 'light' ? 'advanced' : 'light';
        [$history, $historySource] = $this->historySnapshot($original);

        $result = $apiClient->sendChatRequest(
            $original->user_message, Auth::id(), $original->chat_session_id, $mode, ['comparison' => ['history' => $history]]
        );
        $record = $result['comparison_record'] ?? null;
        if (isset($result['error']) || ! is_array($record)) {
            return redirect()->route('prompt-analysis.show', $original->id)
                ->withErrors(['comparison' => $result['answer'] ?? BackendApiClient::UNAVAILABLE_MESSAGE]);
        }

        [$messages, $metadata] = $sanitizer->sanitize($record['llm_prompt_messages'] ?? null, $record['prompt_metadata'] ?? null);
        $group = $original->comparison_group ?: (string) Str::uuid();
        if (! $original->comparison_group) {
            // Only the grouping column changes; the original answer is never modified.
            Chat::withComparisons()->whereKey($original->id)->update(['comparison_group' => $group]);
        }
        $comparisonRow = Chat::create([
            'chat_session_id' => $original->chat_session_id,
            'user_message' => $original->user_message,
            'ai_response' => (string) $result['answer'],
            'is_summarized' => true,
            'context_mode' => $mode,
            'context_status' => $record['context_status'] ?? null,
            'context_details' => $record['context_details'] ?? null,
            'llm_prompt_messages' => $messages,
            'prompt_metadata' => ($metadata ?? []) + ['comparison' => [
                'of_chat_id' => $original->id, 'history_source' => $historySource,
            ]],
            'comparison_group' => $group,
            'comparison_of_chat_id' => $original->id,
        ]);

        return redirect()->route('prompt-analysis.compare', ['ids' => [$original->id, $comparisonRow->id]]);
    }

    /** @return array{0: array, 1: string} */
    private function historySnapshot(Chat $original): array
    {
        $snapshot = $original->prompt_metadata['history_snapshot'] ?? null;
        $turns = $snapshot['recent_chats'] ?? null;
        $complete = is_array($snapshot) && is_array($turns)
            && collect($turns)->every(fn ($t) => is_string($t['user_message'] ?? null) && is_string($t['ai_response'] ?? null));
        if ($complete) {
            return [[
                'use_history' => (bool) ($snapshot['use_history'] ?? false),
                // Rebuilt explicitly: only the two expected fields, in a fixed order.
                'recent_chats' => array_map(fn (array $t) => [
                    'user_message' => $t['user_message'], 'ai_response' => $t['ai_response'],
                ], array_slice($turns, -50)),
                'summary' => is_string($snapshot['summary'] ?? null) ? $snapshot['summary'] : null,
            ], 'captured_snapshot'];
        }

        // Older answer without a usable snapshot: rebuild from the turns that preceded it.
        $previous = Chat::where('chat_session_id', $original->chat_session_id)->where('id', '<', $original->id)
            ->latest('id')->take(self::RECONSTRUCTED_TURNS)->get(['user_message', 'ai_response'])->reverse()
            ->map(fn (Chat $c) => ['user_message' => $c->user_message, 'ai_response' => $c->ai_response])->values()->all();

        return [['use_history' => null, 'recent_chats' => $previous, 'summary' => null], 'reconstructed'];
    }
}
