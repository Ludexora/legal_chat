<?php

use App\Models\Chat;
use App\Models\ChatSession;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.ai_backend.url' => 'http://rag', 'services.ai_backend.token' => 'fixture-service-token']);
    $this->withoutMiddleware(ThrottleRequests::class);
});

function promptSession(User $user, string $id = 'sess'): ChatSession
{
    return ChatSession::create(['session_id' => $user->id.'_'.$id, 'user_id' => $user->id, 'chat_title' => 'T']);
}

/** Capture as produced by legal_rag/prompt_capture.py (fixture). */
function capture(string $mode, array $evidence, array $extra = []): array
{
    $blocks = collect($evidence)->map(fn ($e) => ['source_id' => $e['source_id'], 'block' => "[{$e['source_id']}] kind={$e['evidence_kind']}\n{$e['text']}"]);
    $user = "[Conversation History — context only, NOT legal evidence.]\nUser: Earlier\nAssistant: Earlier answer\n\n"
        ."[Relevant Legal Context]\n".$blocks->pluck('block')->implode("\n\n---\n\n")."\n\n[Question]\nAre perishables refundable?";

    return [
        'llm_prompt_messages' => ['version' => 1, 'answer' => [
            'provider' => 'groq', 'model' => 'fixture-model', 'temperature' => 0.2, 'max_tokens' => 1024,
            'provider_format' => 'openai_chat_messages',
            'messages' => [['role' => 'system', 'content' => 'SYSTEM PROMPT'], ['role' => 'user', 'content' => $user]],
        ], 'auxiliary' => []],
        'prompt_metadata' => array_replace_recursive([
            'version' => 1, 'capture' => 'full', 'requested_mode' => $mode, 'executed_mode' => $mode, 'route' => 'standard',
            'status' => 'complete', 'provider' => 'groq', 'model' => 'fixture-model',
            'sections' => [
                'system' => 'SYSTEM PROMPT',
                'history' => ["User: Earlier\nAssistant: Earlier answer"],
                'evidence' => $evidence,
                'evidence_blocks' => $blocks->all(),
                'question' => "[Question]\nAre perishables refundable?",
            ],
            'retrieved_chunks' => [['node_id' => 10, 'text' => 'Indexed s13(1): refund in 14 days.', 'rerank_score' => 0.99]],
            'history_snapshot' => ['use_history' => true, 'summary' => null, 'source' => 'live',
                'recent_chats' => [['user_message' => 'Earlier', 'ai_response' => 'Earlier answer']]],
            'omitted_sources' => [], 'issues' => [], 'citations' => ['S1'],
            'estimates' => ['legal_context_tokens' => 40, 'prompt_tokens' => 300],
            'provider_usage' => ['answer_input_tokens' => 310, 'answer_output_tokens' => 20],
            'timing_ms' => ['retrieval_ms' => 12.5, 'expansion_ms' => 0, 'generation_ms' => 800, 'total_ms' => 820],
        ], $extra),
    ];
}

function lightCapture(): array
{
    return capture('light', [['source_id' => 'S1', 'evidence_kind' => 'chunk', 'node_id' => 10, 'text' => 'Indexed s13(1): refund in 14 days.']]);
}

function advancedCapture(): array
{
    return capture('advanced', [
        ['source_id' => 'S1', 'evidence_kind' => 'provision', 'node_id' => 10, 'status' => 'active', 'text' => 'Current s13(1): refund in 14 days.'],
        ['source_id' => 'S2', 'evidence_kind' => 'subsection', 'node_id' => 12, 'related_to' => '10', 'text' => 's13(3): perishables are excluded.'],
    ], ['omitted_sources' => [['node_id' => '99', 'reason' => 'prompt_budget']]]);
}

function storeViaService(User $user, ChatSession $session, array $capture, string $mode = 'light', string $answer = 'Answer [S1].')
{
    return test()->withHeaders(['X-User-Id' => (string) $user->id])->withToken('fixture-service-token')
        ->postJson("/api/chat/sessions/{$session->session_id}/chats", [
            'user_message' => 'Are perishables refundable?', 'ai_response' => $answer,
            'context_mode' => $mode, 'context_status' => 'complete',
            'context_details' => ['sources' => [], 'diagnostics' => ['executed_mode' => $mode]],
        ] + $capture);
}

test('service API stores the captured prompt and redacts credentials', function () {
    $user = User::factory()->create();
    $session = promptSession($user);
    $capture = lightCapture();
    $capture['llm_prompt_messages']['answer']['messages'][1]['content'] .= ' leaked fixture-service-token and Bearer abcdefghijklmnop';

    storeViaService($user, $session, $capture)->assertCreated();

    $chat = Chat::sole();
    expect($chat->llm_prompt_messages['answer']['messages'][0])->toBe(['role' => 'system', 'content' => 'SYSTEM PROMPT'])
        ->and($chat->prompt_metadata['sections']['history'])->toBe(["User: Earlier\nAssistant: Earlier answer"])
        ->and($chat->prompt_metadata['capture'])->toBe('redacted');
    $raw = DB::table('chats')->value('llm_prompt_messages').DB::table('chats')->value('prompt_metadata');
    expect($raw)->not->toContain('fixture-service-token')->not->toContain('abcdefghijklmnop')
        ->not->toContain((string) config('app.key'));
});

test('oversized, invalid or disabled prompt logs never block the chat answer', function () {
    $user = User::factory()->create();
    $session = promptSession($user);

    config(['prompt_analysis.max_bytes' => 300]);
    storeViaService($user, $session, lightCapture())->assertCreated();
    config(['prompt_analysis.max_bytes' => 262144]);
    storeViaService($user, $session, ['llm_prompt_messages' => 'not-an-object', 'prompt_metadata' => 5])->assertCreated();
    config(['prompt_analysis.store_full_prompts' => false]);
    storeViaService($user, $session, lightCapture())->assertCreated();
    config(['prompt_analysis.capture_enabled' => false]);
    storeViaService($user, $session, lightCapture())->assertCreated();

    $chats = Chat::orderBy('id')->get();
    expect($chats)->toHaveCount(4)
        ->and($chats->pluck('llm_prompt_messages')->filter())->toBeEmpty()
        ->and($chats->pluck('prompt_metadata.capture')->all())->toBe(['omitted_size_limit', 'rejected_invalid', 'metadata_only', 'disabled'])
        ->and($chats[0]->prompt_metadata['sections']['evidence'][0]['node_id'])->toBe(10)
        ->and($chats[0]->prompt_metadata['sections']['evidence'][0]['text'])->toBeNull()
        ->and($chats[2]->prompt_metadata['sections']['system'])->toBeNull()
        ->and($chats->pluck('ai_response')->unique()->all())->toBe(['Answer [S1].']);
});

test('analysis pages show stored sections and handle old answers', function () {
    $user = User::factory()->create();
    $session = promptSession($user);
    storeViaService($user, $session, advancedCapture(), 'advanced');
    $old = Chat::create(['chat_session_id' => $session->session_id, 'user_message' => 'Old question', 'ai_response' => 'Old answer']);
    $captured = Chat::whereNotNull('llm_prompt_messages')->sole();

    $this->actingAs($user)->get(route('prompt-analysis.index'))->assertOk()
        ->assertSee('Old question')->assertSee('Are perishables refundable?')->assertSee('not captured');
    $this->get(route('prompt-analysis.index', ['mode' => 'advanced']))->assertOk()->assertDontSee('Old question');
    $this->get(route('prompt-analysis.show', $captured->id))->assertOk()
        ->assertSee('SYSTEM PROMPT')->assertSee('Conversation history')->assertSee('s13(3): perishables are excluded.')
        ->assertSee('subsection')->assertSee('cited in answer')->assertSee('Indexed s13(1): refund in 14 days.')
        ->assertSee('Omitted (prompt_budget): node 99')->assertSee('310')->assertSee('fixture-model')
        ->assertSee('Exact messages sent to the provider');
    $this->get(route('prompt-analysis.show', $old->id))->assertOk()
        ->assertSee('Not captured (answer saved before prompt logging)')->assertSee('Old answer');
});

test('prompt text is escaped, never rendered as HTML', function () {
    $user = User::factory()->create();
    $session = promptSession($user);
    $capture = lightCapture();
    $capture['prompt_metadata']['sections']['evidence'][0]['text'] = '<script>alert("x")</script>';
    storeViaService($user, $session, $capture, 'light', '<img src=x onerror=alert(1)>');

    $this->actingAs($user)->get(route('prompt-analysis.show', Chat::sole()->id))->assertOk()
        ->assertDontSee('<script>alert("x")</script>', false)->assertSee('&lt;script&gt;', false)
        ->assertDontSee('<img src=x onerror=alert(1)>', false);
});

test('users cannot reach another user\'s prompts and the section can be restricted', function () {
    [$owner, $other] = User::factory()->count(2)->create();
    $session = promptSession($owner);
    storeViaService($owner, $session, lightCapture());
    $chat = Chat::sole();

    $this->get(route('prompt-analysis.show', $chat->id))->assertRedirect(route('login'));
    $this->actingAs($other);
    $this->get(route('prompt-analysis.index'))->assertOk()->assertDontSee('Are perishables refundable?');
    $this->get(route('prompt-analysis.show', $chat->id))->assertNotFound();
    $this->get(route('prompt-analysis.compare', ['ids' => [$chat->id, $chat->id + 1]]))->assertNotFound();
    $this->post(route('prompt-analysis.run', $chat->id))->assertNotFound();
    Http::assertNothingSent();

    config(['prompt_analysis.allowed_emails' => ['someone-else@example.test']]);
    $this->actingAs($owner)->get(route('prompt-analysis.show', $chat->id))->assertForbidden();
    $this->get(route('chat.index'))->assertOk()->assertDontSee('Prompt Analysis');
    config(['prompt_analysis.allowed_emails' => [strtoupper($owner->email)]]);
    $this->get(route('prompt-analysis.show', $chat->id))->assertOk();
    config(['prompt_analysis.enabled' => false]);
    $this->get(route('prompt-analysis.index'))->assertForbidden();
});

test('side-by-side comparison separates common, changed and Advanced-only evidence', function () {
    $user = User::factory()->create();
    $session = promptSession($user);
    storeViaService($user, $session, advancedCapture(), 'advanced', 'Excluded [S2].');
    storeViaService($user, $session, lightCapture(), 'light', 'Refund in 14 days [S1].');
    [$advanced, $light] = Chat::orderBy('id')->get()->all();

    $response = $this->actingAs($user)->get(route('prompt-analysis.compare', ['ids' => [$advanced->id, $light->id]]))->assertOk();
    $response->assertSeeInOrder(["Light #{$light->id}", "Advanced #{$advanced->id}"])
        ->assertSee('Same source, different text')->assertSee("Only in Advanced #{$advanced->id}")
        ->assertSee('s13(3): perishables are excluded.')->assertSee('Omitted (prompt_budget): 99')
        ->assertSee('Same question, history, model and retrieval results were recorded')
        ->assertSee('Excluded [S2].')->assertSee('Refund in 14 days [S1].');

    $this->get(route('prompt-analysis.compare', ['ids' => [$advanced->id]]))->assertSessionHasErrors('ids');
});

test('compare with other mode uses the captured snapshot and stays out of the conversation', function () {
    $user = User::factory()->create();
    $session = promptSession($user);
    storeViaService($user, $session, lightCapture(), 'light', 'Original light answer [S1].');
    $original = Chat::sole();
    $comparisonCapture = advancedCapture();
    Http::fake(['http://rag/*' => Http::response([
        'answer' => 'Advanced comparison answer [S2].', 'context_mode' => 'advanced', 'full_laws' => [],
        'diagnostics' => ['status' => 'complete', 'executed_mode' => 'advanced'],
        'comparison_record' => ['context_mode' => 'advanced', 'context_status' => 'complete',
            'context_details' => ['sources' => [], 'diagnostics' => ['executed_mode' => 'advanced']]] + $comparisonCapture,
    ])]);

    $response = $this->actingAs($user)->post(route('prompt-analysis.run', $original->id));

    Http::assertSent(fn (Request $request) => $request['context_mode'] === 'advanced'
        && $request['question'] === 'Are perishables refundable?'
        && $request['comparison']['history'] === ['use_history' => true,
            'recent_chats' => [['user_message' => 'Earlier', 'ai_response' => 'Earlier answer']], 'summary' => null]);
    $comparison = Chat::withComparisons()->whereNotNull('comparison_of_chat_id')->sole();
    $response->assertRedirect(route('prompt-analysis.compare', ['ids' => [$original->id, $comparison->id]]));
    expect($comparison->context_mode)->toBe('advanced')
        ->and($comparison->comparison_group)->not->toBeNull()
        ->and($original->fresh()->comparison_group)->toBe($comparison->comparison_group)
        ->and($original->fresh()->ai_response)->toBe('Original light answer [S1].')
        ->and($comparison->prompt_metadata['comparison'])->toBe(['of_chat_id' => $original->id, 'history_source' => 'captured_snapshot']);

    // Hidden from the conversation, its history sent to the model, and its counts.
    $service = $this->withHeaders(['X-User-Id' => (string) $user->id])->withToken('fixture-service-token');
    $service->getJson("/api/chat/sessions/{$session->session_id}/chats")->assertJsonCount(1, 'chats')
        ->assertDontSee('Advanced comparison answer');
    $service->getJson("/api/chat/sessions/{$session->session_id}/count")->assertJsonPath('count', 1);
    $this->get(route('chat.index', ['session' => $session->session_id]))->assertDontSee('Advanced comparison answer');
    $this->get(route('prompt-analysis.show', $original->id))->assertSee("compare with #{$comparison->id}");

    // A comparison run cannot itself be re-compared, and backend failures store nothing.
    $this->post(route('prompt-analysis.run', $comparison->id))->assertStatus(422);
    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake(['http://rag/*' => Http::response(['detail' => 'internal'], 503)]);
    $this->post(route('prompt-analysis.run', $original->id))->assertSessionHasErrors('comparison');
    expect(Chat::withComparisons()->count())->toBe(2);
});

test('older answers are compared with a reconstructed history that is labelled', function () {
    $user = User::factory()->create();
    $session = promptSession($user);
    Chat::create(['chat_session_id' => $session->session_id, 'user_message' => 'First', 'ai_response' => 'First answer', 'context_mode' => 'light']);
    $original = Chat::create(['chat_session_id' => $session->session_id, 'user_message' => 'Second', 'ai_response' => 'Old', 'context_mode' => 'advanced']);
    Http::fake(['http://rag/*' => Http::response(['answer' => 'Light run', 'comparison_record' => ['context_mode' => 'light', 'llm_prompt_messages' => null, 'prompt_metadata' => ['capture' => 'no_llm_call']]])]);

    $this->actingAs($user)->post(route('prompt-analysis.run', $original->id))->assertRedirect();

    Http::assertSent(fn (Request $request) => $request['context_mode'] === 'light'
        && $request['comparison']['history']['use_history'] === null
        && $request['comparison']['history']['recent_chats'] === [['user_message' => 'First', 'ai_response' => 'First answer']]);
    $comparison = Chat::withComparisons()->whereNotNull('comparison_of_chat_id')->sole();
    expect($comparison->prompt_metadata['comparison']['history_source'])->toBe('reconstructed');
    $this->get(route('prompt-analysis.compare', ['ids' => [$original->id, $comparison->id]]))->assertOk()
        ->assertSee('At least one answer has no stored prompt');
});

test('retention pruning removes prompt text but keeps answers and metadata', function () {
    $user = User::factory()->create();
    $session = promptSession($user);
    storeViaService($user, $session, lightCapture());
    Chat::query()->update(['created_at' => now()->subDays(40)]);
    storeViaService($user, $session, lightCapture());

    $this->artisan('prompts:prune', ['--days' => 30])->expectsOutputToContain('1 chat(s)')->assertSuccessful();

    [$old, $new] = Chat::orderBy('id')->get()->all();
    expect($old->llm_prompt_messages)->toBeNull()
        ->and($old->prompt_metadata['capture'])->toBe('pruned')
        ->and($old->prompt_metadata['sections']['evidence'][0]['node_id'])->toBe(10)
        ->and($old->prompt_metadata['sections']['evidence'][0]['text'])->toBeNull()
        ->and($old->ai_response)->toBe('Answer [S1].')
        ->and($new->llm_prompt_messages)->not->toBeNull();
});

test('prompt columns are nullable additions that keep pre-existing rows valid', function () {
    expect(\Illuminate\Support\Facades\Schema::hasColumns('chats', [
        'llm_prompt_messages', 'prompt_metadata', 'comparison_group', 'comparison_of_chat_id',
        'context_mode', 'context_status', 'context_details',
    ]))->toBeTrue();
    $user = User::factory()->create();
    $session = promptSession($user);
    DB::table('chats')->insert(['chat_session_id' => $session->session_id, 'user_message' => 'Legacy', 'ai_response' => 'Legacy answer',
        'created_at' => now(), 'updated_at' => now()]);
    expect(Chat::sole()->llm_prompt_messages)->toBeNull();
    $this->actingAs($user)->get(route('chat.index', ['session' => $session->session_id]))->assertOk()->assertSee('Legacy answer');
});
