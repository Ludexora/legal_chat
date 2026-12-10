<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Chat extends Model
{
    protected $fillable = [
        'user_message',
        'ai_response',
        'chat_session_id',
        'is_summarized',
        'context_mode',
        'context_status',
        'context_details',
        'llm_prompt_messages',
        'prompt_metadata',
        'comparison_group',
        'comparison_of_chat_id',
    ];

    protected $casts = [
        'is_summarized' => 'boolean',
        'context_details' => 'array',
        'llm_prompt_messages' => 'array',
        'prompt_metadata' => 'array',
    ];

    /**
     * Comparison runs (Prompt Analysis "compare with other mode") belong to the analysis only:
     * excluding them here keeps them out of the conversation, its history sent to the model,
     * counts and summaries everywhere the model is queried normally.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('conversation', fn (Builder $query) => $query->whereNull('comparison_of_chat_id'));
    }

    public static function withComparisons(): Builder
    {
        return static::withoutGlobalScope('conversation');
    }

    public function comparisonOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'comparison_of_chat_id')->withoutGlobalScope('conversation');
    }

    // chat_session_id is the string session_id from chat_sessions
    public function chatSession(): BelongsTo
    {
        return $this->belongsTo(ChatSession::class, 'chat_session_id', 'session_id');
    }
}
