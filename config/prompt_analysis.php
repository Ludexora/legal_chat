<?php

return [
    // Show the Prompt Analysis section (users only ever see their own chats).
    'enabled' => (bool) env('PROMPT_ANALYSIS_ENABLED', true),

    // Optional allow-list of e-mail addresses (comma separated). Empty: every signed-in user
    // may analyse their own chats.
    'allowed_emails' => array_values(array_filter(array_map('trim', explode(',', (string) env('PROMPT_ANALYSIS_USERS', ''))))),

    // Store prompt data received from the RAG service at all.
    'capture_enabled' => (bool) env('PROMPT_LOG_CAPTURE', true),

    // Store full prompt and evidence text. false keeps identifiers, modes, counts and timings only
    // (recommended where the stored legal/user text is not needed).
    'store_full_prompts' => (bool) env('PROMPT_LOG_STORE_FULL', true),

    // Upper bound on llm_prompt_messages + prompt_metadata per chat row (bytes of JSON).
    'max_bytes' => (int) env('PROMPT_LOG_MAX_BYTES', 262144),

    // Days to keep prompt text; older rows are reduced to metadata by `prompts:prune`. null = keep.
    'retention_days' => env('PROMPT_LOG_RETENTION_DAYS') !== null ? (int) env('PROMPT_LOG_RETENTION_DAYS') : null,
];
