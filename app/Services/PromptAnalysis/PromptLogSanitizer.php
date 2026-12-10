<?php

namespace App\Services\PromptAnalysis;

use Throwable;

/**
 * Applies the chat side storage policy to prompt data received from the RAG service:
 * enable/disable, metadata-only mode, secret redaction and a size cap. It never throws, so
 * an unusable capture can never stop the chat answer itself from being saved.
 */
class PromptLogSanitizer
{
    private const TEXT_KEYS = ['text', 'content', 'system', 'question', 'history', 'block', 'user_message', 'ai_response', 'summary'];

    private const PATTERNS = [
        '/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i',
        '/\bgsk_[A-Za-z0-9]{10,}/',
        '/\bAIza[0-9A-Za-z_-]{20,}/',
        '/\bsk-[A-Za-z0-9_-]{16,}/',
        '/\bbase64:[A-Za-z0-9+\/=]{32,}/',
    ];

    /** @return array{0: ?array, 1: ?array} [llm_prompt_messages, prompt_metadata] */
    public function sanitize(mixed $messages, mixed $metadata): array
    {
        try {
            return $this->apply($messages, $metadata);
        } catch (Throwable $error) {
            return [null, ['version' => 1, 'capture' => 'failed', 'stage' => 'chat_storage', 'error_type' => class_basename($error)]];
        }
    }

    private function apply(mixed $messages, mixed $metadata): array
    {
        if ($messages === null && $metadata === null) {
            return [null, null];
        }
        if (! config('prompt_analysis.capture_enabled')) {
            return [null, ['version' => 1, 'capture' => 'disabled']];
        }
        if (! is_array($metadata) || ($messages !== null && ! is_array($messages))) {
            return [null, ['version' => 1, 'capture' => 'rejected_invalid']];
        }

        $count = 0;
        $messages = $messages === null ? null : $this->redact($messages, $count);
        $metadata = $this->redact($metadata, $count);
        if ($count > 0) {
            $metadata['redactions'] = ($metadata['redactions'] ?? 0) + $count;
            if ($messages !== null) {
                $metadata['capture'] = 'redacted';
            }
        }

        if (! config('prompt_analysis.store_full_prompts')) {
            return [null, ['capture' => 'metadata_only'] + $this->stripText($metadata)];
        }

        $bytes = strlen((string) json_encode($messages)) + strlen((string) json_encode($metadata));
        if ($bytes > (int) config('prompt_analysis.max_bytes')) {
            return [null, array_merge($this->stripText($metadata), ['capture' => 'omitted_size_limit', 'original_bytes' => $bytes])];
        }

        return [$messages, $metadata];
    }

    private function redact(array $value, int &$count): array
    {
        $secrets = array_filter([
            config('services.ai_backend.token'),
            config('app.key'),
            config('database.connections.'.config('database.default').'.password'),
            config('mail.mailers.smtp.password'),
        ], fn ($secret) => is_string($secret) && strlen($secret) >= 8);

        array_walk_recursive($value, function (&$item) use ($secrets, &$count) {
            if (! is_string($item)) {
                return;
            }
            foreach ($secrets as $secret) {
                $hits = substr_count($item, $secret);
                if ($hits) {
                    $count += $hits;
                    $item = str_replace($secret, '[REDACTED]', $item);
                }
            }
            foreach (self::PATTERNS as $pattern) {
                $item = preg_replace($pattern, '[REDACTED]', $item, -1, $hits);
                $count += $hits;
            }
        });

        return $value;
    }

    /** Keep identifiers, modes, numbers; drop prompt, question and evidence text. */
    public function stripText(array $value): array
    {
        foreach ($value as $key => $item) {
            if (in_array($key, self::TEXT_KEYS, true) && (is_string($item) || (is_array($item) && array_is_list($item) && $key === 'history'))) {
                $value[$key] = null;
            } elseif (is_array($item)) {
                $value[$key] = $this->stripText($item);
            }
        }

        return $value;
    }
}
