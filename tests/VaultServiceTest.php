<?php

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Smithingdev\Vault\Exceptions\VaultException;
use Smithingdev\Vault\VaultService;

function vaultConfig(array $overrides = []): array
{
    return array_merge([
        'addr' => 'https://vault.test',
        'namespace_mode' => 'header',
        'namespace' => 'acme/dev',
        'mount' => 'secret',
        'auth_method' => 'approle',
        'role_id' => 'rid',
        'secret_id' => 'sid',
        'verify' => false,
        'timeout' => 5,
        'log_channel' => null,
    ], $overrides);
}

function pathConfig(array $overrides = []): array
{
    return vaultConfig(array_merge([
        'namespace_mode' => 'path',
        'kv_namespace' => 'acme/dev/kv-secrets',
    ], $overrides));
}

const KV = 'https://vault.test/v1/secret';

const PATH_KV = 'https://vault.test/v1/acme/dev/kv-secrets';

const LOGIN = 'https://vault.test/v1/auth/approle/login';

function loginOk(string $token = 'tok-1'): array
{
    return ['auth' => ['client_token' => $token]];
}

it('logs in via approle and sends the namespace header', function () {
    Http::fake([LOGIN => Http::response(loginOk())]);

    $token = (new VaultService(vaultConfig()))->authenticate();

    expect($token)->toBe('tok-1');

    Http::assertSent(fn (Request $r) => $r->url() === LOGIN
        && $r->hasHeader('X-Vault-Namespace', 'acme/dev')
        && $r['role_id'] === 'rid');
});

it('uses a pre-issued token without logging in', function () {
    Http::fake([KV.'/data/foo' => Http::response(['data' => ['data' => ['a' => 1]]])]);

    $vault = new VaultService(vaultConfig([
        'auth_method' => 'token',
        'token' => 'static-token',
    ]));

    expect($vault->read('foo'))->toBe(['a' => 1]);

    Http::assertNotSent(fn (Request $r) => $r->url() === LOGIN);
    Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer static-token'));
});

it('throws when token auth has no token', function () {
    $vault = new VaultService(vaultConfig(['auth_method' => 'token', 'token' => '']));

    expect(fn () => $vault->authenticate())->toThrow(VaultException::class);
});

it('throws on an invalid namespace_mode', function () {
    expect(fn () => new VaultService(vaultConfig(['namespace_mode' => 'bogus'])))
        ->toThrow(VaultException::class, "Invalid vault.namespace_mode 'bogus'.");
});

it('reads a secret and unwraps data.data', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/data/myapp/database' => Http::response(['data' => ['data' => ['username' => 'app']]]),
    ]);

    $value = (new VaultService(vaultConfig()))->read('myapp/database');

    expect($value)->toBe(['username' => 'app']);
});

it('reads via the mount path and sends X-Vault-Namespace on KV requests (header mode)', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/data/foo' => Http::response(['data' => ['data' => []]]),
    ]);

    (new VaultService(vaultConfig()))->read('foo');

    Http::assertSent(fn (Request $r) => $r->url() === KV.'/data/foo'
        && $r->hasHeader('X-Vault-Namespace', 'acme/dev'));
});

it('returns null when reading a missing secret', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/data/missing' => Http::response(status: 404),
    ]);

    expect((new VaultService(vaultConfig()))->read('missing'))->toBeNull();
});

it('passes a version when reading', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/data/foo*' => Http::response(['data' => ['data' => []]]),
    ]);

    (new VaultService(vaultConfig()))->read('foo', version: 3);

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'version=3'));
});

it('writes a secret wrapped in a data envelope', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/data/foo' => Http::response(status: 200),
    ]);

    (new VaultService(vaultConfig()))->write('foo', ['k' => 'v']);

    Http::assertSent(fn (Request $r) => $r->url() === KV.'/data/foo'
        && $r->method() === 'POST'
        && $r['data'] === ['k' => 'v']);
});

it('lists keys via the metadata endpoint', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/metadata/myapp' => Http::response(['data' => ['keys' => ['a', 'b']]]),
    ]);

    $keys = (new VaultService(vaultConfig()))->list('myapp');

    expect($keys)->toBe(['a', 'b']);
    Http::assertSent(fn (Request $r) => $r->method() === 'LIST');
});

it('returns an empty array when listing a missing path', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/metadata/nope' => Http::response(status: 404),
    ]);

    expect((new VaultService(vaultConfig()))->list('nope'))->toBe([]);
});

it('soft-deletes the latest version via the data endpoint', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/data/foo' => Http::response(status: 204),
    ]);

    (new VaultService(vaultConfig()))->delete('foo');

    Http::assertSent(fn (Request $r) => $r->url() === KV.'/data/foo' && $r->method() === 'DELETE');
});

it('destroys all versions via the metadata endpoint', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/metadata/foo' => Http::response(status: 204),
    ]);

    (new VaultService(vaultConfig()))->destroy('foo');

    Http::assertSent(fn (Request $r) => $r->url() === KV.'/metadata/foo' && $r->method() === 'DELETE');
});

it('does not throw when deleting a missing path', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/data/gone' => Http::response(status: 404),
    ]);

    (new VaultService(vaultConfig()))->delete('gone');
})->throwsNoExceptions();

it('re-authenticates once and retries on a 403', function () {
    Http::fake([
        LOGIN => Http::sequence()
            ->push(loginOk('expired'))
            ->push(loginOk('fresh')),
        KV.'/data/foo' => Http::sequence()
            ->push(['errors' => ['permission denied']], 403)
            ->push(['data' => ['data' => ['ok' => true]]], 200),
    ]);

    $value = (new VaultService(vaultConfig()))->read('foo');

    expect($value)->toBe(['ok' => true]);
    Http::assertSentCount(4); // login, read(403), login, read(200)
});

it('throws a VaultException on a non-404 failure without leaking the body', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/data/foo' => Http::response(['errors' => ['super-secret-detail']], 500),
    ]);

    expect(fn () => (new VaultService(vaultConfig()))->read('foo'))
        ->toThrow(VaultException::class, 'Vault read \'foo\' failed (HTTP 500).');

    try {
        (new VaultService(vaultConfig()))->read('foo');
    } catch (VaultException $e) {
        expect($e->getMessage())->not->toContain('super-secret-detail');
    }
});

it('wraps a transport-level connection error in a VaultException', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/data/foo' => fn () => throw new ConnectionException('cURL error 28: timeout'),
    ]);

    expect(fn () => (new VaultService(vaultConfig()))->read('foo'))
        ->toThrow(VaultException::class, 'Vault request failed: cURL error 28: timeout');
});

it('clones onto a sibling namespace (header mode)', function () {
    $vault = (new VaultService(vaultConfig()))->withNamespace('acme/prod');

    expect($vault->namespace())->toBe('acme/prod');

    Http::fake([
        LOGIN => Http::response(loginOk()),
        KV.'/data/foo' => Http::response(['data' => ['data' => []]]),
    ]);

    $vault->read('foo');

    Http::assertSent(fn (Request $r) => $r->url() === KV.'/data/foo'
        && $r->hasHeader('X-Vault-Namespace', 'acme/prod'));
});

it('embeds the full namespace path and omits X-Vault-Namespace on KV (path mode)', function () {
    Http::fake([
        LOGIN => Http::response(loginOk()),
        PATH_KV.'/data/foo' => Http::response(['data' => ['data' => ['ok' => true]]]),
    ]);

    (new VaultService(pathConfig()))->read('foo');

    // Login still carries the namespace header; KV requests do not.
    Http::assertSent(fn (Request $r) => $r->url() === LOGIN
        && $r->hasHeader('X-Vault-Namespace', 'acme/dev'));
    Http::assertSent(fn (Request $r) => $r->url() === PATH_KV.'/data/foo'
        && ! $r->hasHeader('X-Vault-Namespace'));
});

it('clones onto a sibling kv namespace (path mode)', function () {
    $vault = (new VaultService(pathConfig()))->withKvNamespace('acme/prod/kv-secrets');

    expect($vault->kvNamespace())->toBe('acme/prod/kv-secrets');

    Http::fake([
        LOGIN => Http::response(loginOk()),
        'https://vault.test/v1/acme/prod/kv-secrets/data/foo' => Http::response(['data' => ['data' => []]]),
    ]);

    $vault->read('foo');

    Http::assertSent(fn (Request $r) => str_contains($r->url(), '/acme/prod/kv-secrets/data/foo'));
});
