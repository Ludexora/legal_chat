<?php

namespace App\Http\Controllers;

use App\Models\ChatSession;
use App\Services\BackendApiClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ChatController extends Controller
{
    public function index(Request $request)
    {
        $userId = Auth::id();
        $sessionId = $request->query('session');

        $session = $sessionId
            ? ChatSession::where('session_id', $sessionId)->where('user_id', $userId)->first()
            : ChatSession::where('user_id', $userId)->latest('id')->first();

        $chats = $session
            ? $session->chats()->orderBy('created_at')->take(100)->get()
            : collect();

        return view('chat.index', [
            'chats'   => $chats,
            'history' => $this->getHistory($userId),
            'session' => $session,
        ]);
    }

    public function create(): \Illuminate\View\View
    {
        return view('chat.index', [
            'chats'   => collect(),
            'history' => $this->getHistory(Auth::id()),
            'session' => null,
        ]);
    }

    public function store(Request $request, BackendApiClient $apiClient)
    {
        $validated = $request->validate([
            'message'    => ['required', 'string', 'max:3000'],
            'session_id' => ['nullable', 'string'],
            'context_mode' => ['sometimes', 'required', 'string', 'in:light,advanced'],
        ]);

        $userId = Auth::id();

        $session = null;
        if (! empty($validated['session_id'])) {
            $session = ChatSession::where('session_id', $validated['session_id'])
                ->where('user_id', $userId)
                ->first();
        }

        if (! $session) {
            $newSessionId = $userId.'_'.now()->format('YmdHisu');
            $session = ChatSession::create([
                'session_id' => $newSessionId,
                'user_id'    => $userId,
                'chat_title' => mb_substr($validated['message'], 0, 60),
            ]);
        }

        $contextMode = $validated['context_mode'] ?? 'advanced';

        $startedAt = microtime(true);
        $aiResult = $apiClient->sendChatRequest(
            $validated['message'],
            $userId,
            $session->session_id,
            $contextMode
        );
        $elapsedMs = (int) round((microtime(true) - $startedAt) * 1000);

        if (isset($aiResult['error'])) {
            // The RAG service saves nothing on failure, so nothing is shown as an answer either.
            if ($request->expectsJson()) {
                return response()->json([
                    'message'      => $aiResult['answer'],
                    'session_id'   => $session->session_id,
                    'context_mode' => $contextMode,
                    'executed_mode' => 'error',
                ], 503);
            }

            return redirect()->route('chat.index', ['session' => $session->session_id])
                ->withErrors(['message' => $aiResult['answer']]);
        }

        $aiResponse = (string) $aiResult['answer'];
        $diagnostics = is_array($aiResult['diagnostics'] ?? null) ? $aiResult['diagnostics'] : [];

        if ($request->expectsJson()) {
            return response()->json([
                'session_id'   => $session->session_id,
                'user_message' => $validated['message'],
                'ai_response'  => $aiResponse,
                'context_mode' => $aiResult['context_mode'] ?? $contextMode,
                'executed_mode' => $diagnostics['executed_mode'] ?? null,
                'route'        => $diagnostics['route'] ?? null,
                'context_status' => $diagnostics['status'] ?? null,
                'retrieved_items' => $aiResult['retrieved_items'] ?? null,
                'context_items' => $aiResult['context_items'] ?? $diagnostics['context_items'] ?? null,
                'sources' => $aiResult['full_laws'] ?? [],
                'elapsed_ms' => $elapsedMs,
            ]);
        }

        return redirect()->route('chat.index', ['session' => $session->session_id]);
    }

    private function getHistory(?int $userId)
    {
        if (! $userId) {
            return collect();
        }

        return ChatSession::where('user_id', $userId)
            ->latest('id')
            ->take(50)
            ->get(['id', 'session_id', 'chat_title', 'created_at']);
    }
}
