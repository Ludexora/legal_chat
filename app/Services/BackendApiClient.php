<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class BackendApiClient
{
    public function sendChatMessage(string $message, ?int $userId, string $sessionId, string $contextMode = 'advanced'): string
    {
        $data = $this->sendChatRequest($message, $userId, $sessionId, $contextMode);

        return (string) ($data['answer'] ?? $data['response'] ?? 'No response payload returned.');
    }

    public const UNAVAILABLE_MESSAGE = 'The AI service is temporarily unavailable. Please try again.';

    /**
     * Ask the RAG service. On failure the result carries an `error` key (and a user-safe
     * `answer`) so callers can return a real error status instead of a normal-looking answer.
     */
    public function sendChatRequest(string $message, ?int $userId, string $sessionId, string $contextMode = 'advanced', array $extra = []): array
    {
        $endpoint = config('services.ai_backend.url');

        if (! $endpoint) {
            return ['error' => 'not_configured', 'answer' => 'AI backend is not configured yet.'];
        }

        $token = config('services.ai_backend.token');

        $request = Http::connectTimeout(5)->timeout(90)->acceptJson();

        if ($token) {
            $request = $request->withToken($token);
        }

        if ($userId) {
            $request = $request->withHeaders(['X-User-Id' => (string) $userId]);
        }

        try {
            $response = $request->post(
                rtrim($endpoint, '/').'/sessions/'.rawurlencode($sessionId).'/ask',
                ['question' => $message, 'context_mode' => $contextMode] + $extra
            );
        } catch (ConnectionException) {
            return ['error' => 'unreachable', 'answer' => self::UNAVAILABLE_MESSAGE];
        }

        if ($response->failed()) {
            return ['error' => 'upstream_'.$response->status(), 'answer' => self::UNAVAILABLE_MESSAGE];
        }

        $data = $response->json();

        return is_array($data) && isset($data['answer'])
            ? $data
            : ['error' => 'invalid_payload', 'answer' => self::UNAVAILABLE_MESSAGE];
    }
}
