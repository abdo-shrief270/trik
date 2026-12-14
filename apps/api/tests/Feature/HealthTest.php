<?php

declare(strict_types=1);

it('answers liveness without touching dependencies', function (): void {
    $this->getJson('/healthz')->assertOk()->assertExactJson(['status' => 'ok']);
});

it('reports not ready when the app connection is not the restricted role', function (): void {
    config(['database.connections.pgsql.role' => 'someone_else']);

    $this->getJson('/readyz')->assertStatus(503)->assertJsonPath('checks.database_role', false);
});

it('reports readiness of database and cache', function (): void {
    $this->getJson('/readyz')
        ->assertOk()
        ->assertJson(['status' => 'ok', 'checks' => ['database' => true, 'database_role' => true, 'cache' => true, 'queue' => true]]);
});

it('checks the queue instance when the queue is on Redis (#361)', function (): void {
    config(['queue.default' => 'redis']);
    $this->getJson('/readyz')->assertOk()->assertJsonPath('checks.queue', true);

    // queues, sessions and locks live there: the app is not ready without it
    config(['database.redis.broken' => [...config('database.redis.default'), 'port' => 1, 'max_retries' => 0], 'queue.connections.redis.connection' => 'broken']);
    $this->getJson('/readyz')->assertStatus(503)->assertJsonPath('checks.queue', false)->assertJsonPath('checks.cache', true);
});
