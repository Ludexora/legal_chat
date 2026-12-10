<?php

use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Http;

test('chat forwards explicit and default modes and reloads the saved evidence', function () {
    config(['services.ai_backend.url' => 'http://rag', 'services.ai_backend.token' => 'fixture-token']);
    $user = User::factory()->create();
    $this->actingAs($user);
    $this->withoutMiddleware(ThrottleRequests::class);
    Http::fake(['http://rag/*' => function (Request $request) {
        return Http::response([
            'answer' => 'See [S1].',
            'context_mode' => $request['context_mode'],
            'full_laws' => [['source_id' => 'S1', 'text' => 'Fixture evidence']],
            'diagnostics' => ['status' => 'complete'],
        ]);
    }]);

    foreach ([null, '', ' light ', 'invalid', true] as $invalid) {
        $this->postJson(route('chat.store'), ['message' => 'Question', 'context_mode' => $invalid])
            ->assertUnprocessable();
    }
    $session = $this->postJson(route('chat.store'), ['message' => 'Question', 'context_mode' => 'light'])
        ->assertOk()->assertJsonPath('context_mode', 'light')->json('session_id');
    $this->postJson(route('chat.store'), ['message' => 'Question', 'session_id' => $session])
        ->assertOk()->assertJsonPath('context_mode', 'advanced');
    Http::assertSentCount(2);

    foreach (['light', 'advanced'] as $mode) {
        $this->withHeaders(['X-User-Id' => (string) $user->id])->withToken('fixture-token')
            ->postJson("/api/chat/sessions/{$session}/chats", [
                'user_message' => 'Question', 'ai_response' => 'See [S1].',
                'context_mode' => $mode, 'context_status' => 'complete',
                'context_details' => ['sources' => [['source_id' => 'S1', 'text' => "Evidence for {$mode}"]]],
            ])->assertCreated();
    }
    $this->get(route('chat.index', ['session' => $session]))
        ->assertOk()->assertSee('Evidence for light')->assertSee('Evidence for advanced');
    $this->assertDatabaseCount('chats', 2);
});

test('execution metadata reaches the browser and survives reload', function () {
    config(['services.ai_backend.url' => 'http://rag', 'services.ai_backend.token' => 'fixture-token']);
    $user = User::factory()->create();
    $this->actingAs($user);
    $this->withoutMiddleware(ThrottleRequests::class);
    Http::fake(['http://rag/*' => Http::response([
        'answer' => 'See [S1].', 'context_mode' => 'advanced', 'context_items' => 1,
        'full_laws' => [['source_id' => 'S1', 'text' => 'Indexed chunk']],
        'diagnostics' => ['status' => 'fallback', 'executed_mode' => 'advanced_fallback', 'route' => 'standard'],
    ])]);

    $session = $this->postJson(route('chat.store'), ['message' => 'Question', 'context_mode' => 'advanced'])
        ->assertOk()
        ->assertJsonPath('context_mode', 'advanced')
        ->assertJsonPath('executed_mode', 'advanced_fallback')
        ->assertJsonPath('context_status', 'fallback')
        ->assertJsonPath('context_items', 1)
        ->json('session_id');

    $this->withHeaders(['X-User-Id' => (string) $user->id])->withToken('fixture-token')
        ->postJson("/api/chat/sessions/{$session}/chats", [
            'user_message' => 'Question', 'ai_response' => 'See [S1].',
            'context_mode' => 'advanced', 'context_status' => 'fallback',
            'context_details' => ['sources' => [], 'diagnostics' => [
                'executed_mode' => 'advanced_fallback', 'context_items' => 1, 'total_ms' => 1234.5,
            ]],
        ])->assertCreated();
    $this->get(route('chat.index', ['session' => $session]))->assertOk()
        ->assertSee('advanced_fallback')->assertSee('1234.5')
        ->assertSee('Expansion failed: used retrieved chunks');
});

test('backend failures return 503 and are never shown as answers', function () {
    config(['services.ai_backend.url' => 'http://rag', 'services.ai_backend.token' => 'fixture-token']);
    $user = User::factory()->create();
    $this->actingAs($user);
    $this->withoutMiddleware(ThrottleRequests::class);

    foreach ([
        Http::response(['detail' => 'Traceback: secret internal error'], 503),
        Http::response('not json', 200),
        fn () => throw new \Illuminate\Http\Client\ConnectionException('connection refused to 10.0.0.5'),
    ] as $reply) {
        Http::fake(['http://rag/*' => $reply]);
        $response = $this->postJson(route('chat.store'), ['message' => 'Question', 'context_mode' => 'light'])
            ->assertStatus(503)
            ->assertJsonPath('executed_mode', 'error')
            ->assertJsonPath('message', \App\Services\BackendApiClient::UNAVAILABLE_MESSAGE)
            ->assertJsonMissingPath('ai_response');
        expect($response->getContent())->not->toContain('secret')->not->toContain('10.0.0.5');
        Http::swap(new \Illuminate\Http\Client\Factory);
    }
    $this->assertDatabaseCount('chats', 0);

    $this->post(route('chat.store'), ['message' => 'Question'])
        ->assertRedirect()->assertSessionHasErrors('message');
});
