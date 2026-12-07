<?php

test('chat service API rejects unauthenticated requests', function () {
    config(['services.ai_backend.token' => 'expected-token']);
    $this->getJson('/api/chat/history/1')->assertUnauthorized();
});

test('chat service API requires authenticated user context', function () {
    config(['services.ai_backend.token' => 'expected-token']);
    $this->withToken('expected-token')->getJson('/api/chat/history/1')->assertForbidden();
});
