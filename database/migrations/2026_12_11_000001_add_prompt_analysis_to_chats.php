<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prompt History & Analysis. Additive and nullable only: existing rows stay valid with
 * NULL prompt data, and no existing column is changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('chats', function (Blueprint $table) {
            // Exact LLM request messages (answer call + auxiliary calls), size-capped by config.
            $table->json('llm_prompt_messages')->nullable();
            // Structured sections, sources, modes, model, token counts, timings, capture status.
            $table->json('prompt_metadata')->nullable();
            // Links answers compared with each other (UUID).
            $table->string('comparison_group', 36)->nullable()->index();
            // Set only on comparison runs: the chat they were generated from. Such rows are
            // hidden from conversation history by the Chat model's global scope.
            $table->foreignId('comparison_of_chat_id')->nullable()->constrained('chats')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('chats', function (Blueprint $table) {
            $table->dropConstrainedForeignId('comparison_of_chat_id');
            $table->dropIndex(['comparison_group']);
            $table->dropColumn(['llm_prompt_messages', 'prompt_metadata', 'comparison_group']);
        });
    }
};
