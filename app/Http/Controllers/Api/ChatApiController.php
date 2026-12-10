<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Chat;
use App\Models\ChatSession;
use App\Models\ChatSummary;
use App\Services\BackendApiClient;
use App\Services\PromptAnalysis\PromptLogSanitizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ChatApiController extends Controller
{
    private function serviceUserId(Request $request): int
    {
        return (int) $request->attributes->get('service_user_id');
    }

    private function ownedSession(Request $request, string $sessionId): ChatSession
    {
        return ChatSession::where('session_id', $sessionId)
            ->where('user_id', $this->serviceUserId($request))
            ->firstOrFail();
    }

    /**
     * Create a new chat session.
     * POST /api/chat/sessions
     * Body: { user_id }
     */
    public function createSession(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        abort_unless($validated['user_id'] === $this->serviceUserId($request), 403);

        $sessionId = $validated['user_id'].'_'.now()->format('YmdHisu');

        $session = ChatSession::create([
            'session_id' => $sessionId,
            'user_id'    => $validated['user_id'],
            'chat_title' => null,
        ]);

        return response()->json([
            'id'         => $session->id,
            'session_id' => $session->session_id,
            'chat_title' => $session->chat_title,
            'user_id'    => $session->user_id,
            'created_at' => $session->created_at,
        ], 201);
    }

    /**
     * Update chat session title.
     * PATCH /api/chat/sessions/{session_id}/title
     * Body: { title }
     */
    public function updateTitle(Request $request, string $sessionId): JsonResponse
    {
        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
        ]);

        $session = $this->ownedSession($request, $sessionId);
        $session->update(['chat_title' => $validated['title']]);

        return response()->json([
            'id'         => $session->id,
            'session_id' => $session->session_id,
            'chat_title' => $session->chat_title,
        ]);
    }

    /**
     * Send message to AI and return response.
     * POST /api/chat/sessions/{session_id}/ask
     * Body: { user_message, chat_id? }
     */
    public function ask(Request $request, string $sessionId, BackendApiClient $apiClient): JsonResponse
    {
        $validated = $request->validate([
            'user_message' => ['required', 'string', 'max:3000'],
            'chat_id'      => ['nullable', 'integer', 'exists:chats,id'],
            'context_mode' => ['sometimes', 'required', 'string', 'in:light,advanced'],
        ]);

        $session = $this->ownedSession($request, $sessionId);

        $contextMode = $validated['context_mode'] ?? 'advanced';
        $aiResult = $apiClient->sendChatRequest(
            $validated['user_message'],
            $session->user_id,
            $sessionId,
            $contextMode
        );
        if (isset($aiResult['error'])) {
            return response()->json([
                'message'      => $aiResult['answer'],
                'session_id'   => $sessionId,
                'context_mode' => $contextMode,
                'executed_mode' => 'error',
            ], 503);
        }

        $aiResponse = (string) $aiResult['answer'];

        return response()->json([
            'session_id'   => $sessionId,
            'chat_id'      => $validated['chat_id'] ?? null,
            'ai_response'  => $aiResponse,
            'context_mode' => $aiResult['context_mode'] ?? $contextMode,
            'executed_mode' => $aiResult['diagnostics']['executed_mode'] ?? null,
            'retrieved_items' => $aiResult['retrieved_items'] ?? null,
            'context_items' => $aiResult['context_items'] ?? null,
            'diagnostics' => $aiResult['diagnostics'] ?? null,
            'sources'     => $aiResult['full_laws'] ?? [],
        ]);
    }

    /**
     * Save a chat entry (user message + AI response) to the chats table.
     * POST /api/chat/sessions/{session_id}/chats
     * Body: { user_message, ai_response }
     */
    public function createChat(Request $request, string $sessionId, PromptLogSanitizer $sanitizer): JsonResponse
    {
        $validated = $request->validate([
            'user_message' => ['required', 'string'],
            'ai_response'  => ['required', 'string'],
            'context_mode' => ['sometimes', 'required', 'string', 'in:light,advanced'],
            'context_status' => ['sometimes', 'required', 'string', 'max:32'],
            'context_details' => ['sometimes', 'array:sources,diagnostics'],
            'context_details.sources' => ['array', 'max:64'],
            'context_details.diagnostics' => ['array'],
        ]);

        $this->ownedSession($request, $sessionId);

        // A repeated question with an explicit mode is a new answer.
        $existing = isset($validated['context_mode']) ? null : Chat::where('chat_session_id', $sessionId)
            ->whereNull('context_mode')
            ->where('user_message', $validated['user_message'])
            ->where('created_at', '>=', now()->subMinutes(2))
            ->first();

        if ($existing) {
            return response()->json([
                'id'              => $existing->id,
                'chat_session_id' => $existing->chat_session_id,
                'user_message'    => $existing->user_message,
                'ai_response'     => $existing->ai_response,
                'created_at'      => $existing->created_at,
            ]);
        }

        // Prompt data is optional diagnostics: it is sanitised separately and can never cause
        // the answer itself to be rejected or lost.
        [$promptMessages, $promptMetadata] = $sanitizer->sanitize(
            $request->input('llm_prompt_messages'), $request->input('prompt_metadata')
        );
        try {
            $chat = Chat::create($validated + [
                'chat_session_id' => $sessionId,
                'llm_prompt_messages' => $promptMessages,
                'prompt_metadata' => $promptMetadata,
            ]);
        } catch (\Throwable $error) {
            report($error);
            $chat = Chat::create($validated + [
                'chat_session_id' => $sessionId,
                'prompt_metadata' => ['version' => 1, 'capture' => 'failed', 'stage' => 'chat_storage'],
            ]);
        }

        return response()->json([
            'id'              => $chat->id,
            'chat_session_id' => $chat->chat_session_id,
            'user_message'    => $chat->user_message,
            'ai_response'     => $chat->ai_response,
            'context_mode'    => $chat->context_mode,
            'context_status'  => $chat->context_status,
            'created_at'      => $chat->created_at,
        ], 201);
    }

    /**
     * Get chat history (all sessions) for a user.
     * GET /api/chat/history/{user_id}
     */
    public function history(Request $request, int $userId): JsonResponse
    {
        abort_unless($userId === $this->serviceUserId($request), 403);
        $sessions = ChatSession::where('user_id', $userId)
            ->latest('id')
            ->get(['id', 'session_id', 'chat_title', 'created_at']);

        return response()->json($sessions);
    }

    /**
     * Get all chats for a session (user_id verified via session ownership).
     * GET /api/chat/sessions/{session_id}/chats?user_id=
     */
    public function getChats(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->ownedSession($request, $sessionId);

        $chats = $session->chats()
            ->where('is_summarized', false)
            ->orderBy('created_at')
            ->get(['id', 'user_message', 'ai_response', 'context_mode', 'context_status', 'is_summarized', 'created_at']);

        return response()->json([
            'session_id' => $sessionId,
            'chat_title' => $session->chat_title,
            'chats'      => $chats,
        ]);
    }

    /**
     * Update (or create) the chat summary for a session.
     * PATCH /api/chat/sessions/{session_id}/summary
     * Body: { summary }
     */
    public function updateSummary(Request $request, string $sessionId): JsonResponse
    {
        $validated = $request->validate([
            'summary' => ['required', 'string'],
        ]);

        $session = $this->ownedSession($request, $sessionId);

        $summary = ChatSummary::updateOrCreate(
            ['chat_session_id' => $session->id],
            ['chat_summary'    => $validated['summary']]
        );

        return response()->json([
            'session_id' => $sessionId,
            'summary'    => $summary->chat_summary,
            'updated_at' => $summary->updated_at,
        ]);
    }

    /**
     * Clear all chats for a session.
     * DELETE /api/chat/sessions/{session_id}/chats
     */
    public function clearChats(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->ownedSession($request, $sessionId);
        $deleted = $session->chats()->delete();

        return response()->json([
            'session_id'   => $sessionId,
            'deleted_count' => $deleted,
        ]);
    }

    /**
     * Count chats for a session.
     * GET /api/chat/sessions/{session_id}/count
     */
    public function countChats(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->ownedSession($request, $sessionId);
        $count = $session->chats()->where('is_summarized', false)->count();

        return response()->json([
            'session_id' => $sessionId,
            'count'      => $count,
        ]);
    }

    /**
     * Get the summary for a session.
     * GET /api/chat/sessions/{session_id}/summary
     */
    public function getSummary(Request $request, string $sessionId): JsonResponse
    {
        $session = $this->ownedSession($request, $sessionId);

        $summary = ChatSummary::where('chat_session_id', $session->id)->first();

        return response()->json([
            'session_id' => $sessionId,
            'summary'    => $summary?->chat_summary ?? null,
        ]);
    }

    /**
     * Mark given chat IDs as summarized.
     * PATCH /api/chat/mark-summarized
     * Body: { chat_ids: [1, 2, 3] }
     */
    public function markAsSummarized(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'chat_ids'   => ['required', 'array', 'min:1'],
            'chat_ids.*' => ['integer', 'exists:chats,id'],
        ]);

        $sessionIds = Chat::whereIn('id', $validated['chat_ids'])->pluck('chat_session_id')->unique();
        $ownedCount = ChatSession::whereIn('session_id', $sessionIds)
            ->where('user_id', $this->serviceUserId($request))->count();
        abort_unless($ownedCount === $sessionIds->count(), 403);

        $updated = Chat::whereIn('id', $validated['chat_ids'])
            ->update(['is_summarized' => true]);

        return response()->json([
            'marked_count' => $updated,
            'chat_ids'     => $validated['chat_ids'],
        ]);
    }
}
