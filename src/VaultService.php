<?php

namespace Smithingdev\Vault;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Smithingdev\Vault\Exceptions\VaultException;

class VaultService
{
    private ?string $token = null;

    private string $addr;

    private string $authNamespace;

    private string $kvNamespace;

    private string $mount;

    private string $namespaceMode;

    private string $authMethod;

    /**
     * @param  array{
     *     addr?: string,
     *     namespace_mode?: string,
     *     namespace?: string,
     *     mount?: string,
     *     kv_namespace?: string,
     *     auth_method?: string,
     *     role_id?: string,
     *     secret_id?: string,
     *     token?: string,
     *     verify?: bool|string,
     *     timeout?: int,
     *     log_channel?: string|null
     * }  $config
     */
    public function __construct(private array $config)
    {
        $this->addr = rtrim($config['addr'] ?? '', '/');
        $this->namespaceMode = $config['namespace_mode'] ?? 'header';
        $this->authNamespace = trim($config['namespace'] ?? '', '/');
        $this->mount = trim($config['mount'] ?? 'secret', '/');
        $this->kvNamespace = trim($config['kv_namespace'] ?? '', '/');
        $this->authMethod = $config['auth_method'] ?? 'approle';

        if (! in_array($this->namespaceMode, ['header', 'path'], true)) {
            throw new VaultException("Invalid vault.namespace_mode '{$this->namespaceMode}'. Use 'header' or 'path'.");
        }

        if ($this->authMethod === 'token') {
            $this->token = ($config['token'] ?? '') ?: null;
        }
    }

    /**
     * The Enterprise namespace this instance is bound to (header mode). Useful
     * for deriving a sibling namespace (e.g. swapping "prod" for "test").
     */
    public function namespace(): string
    {
        return $this->authNamespace;
    }

    /**
     * Return a clone bound to a different Enterprise namespace (header mode),
     * sharing the same auth configuration and already-acquired token. Lets you
     * read from one namespace and write to another with a single login.
     */
    public function withNamespace(string $namespace): self
    {
        $clone = clone $this;
        $clone->authNamespace = trim($namespace, '/');

        return $clone;
    }

    /**
     * The KV namespace path this instance is bound to (path mode). Useful for
     * deriving a sibling namespace (e.g. swapping "prod" for "test").
     */
    public function kvNamespace(): string
    {
        return $this->kvNamespace;
    }

    /**
     * Return a clone bound to a different KV namespace path (path mode), sharing
     * the same auth configuration and already-acquired token. Lets you read from
     * one namespace and write to another with a single login.
     */
    public function withKvNamespace(string $namespace): self
    {
        $clone = clone $this;
        $clone->kvNamespace = trim($namespace, '/');

        return $clone;
    }

    /**
     * Read a KV2 secret. Returns null if the path does not exist (404) or if a
     * 200 response carries no `data.data` payload.
     *
     * @return array<string, mixed>|null
     */
    public function read(string $path, ?int $version = null): ?array
    {
        $response = $this->request(
            fn (PendingRequest $client) => $client->get(
                $this->kv2Url('data', $path),
                $version !== null ? ['version' => $version] : [],
            ),
        );

        if ($response->status() === 404) {
            return null;
        }

        $this->throwIfFailed($response, "read '{$path}'");

        return $response->json('data.data');
    }

    /**
     * Write (create or overwrite) a KV2 secret.
     *
     * @param  array<string, mixed>  $data
     */
    public function write(string $path, array $data): void
    {
        $response = $this->request(
            fn (PendingRequest $client) => $client->post(
                $this->kv2Url('data', $path),
                ['data' => $data],
            ),
        );

        $this->throwIfFailed($response, "write '{$path}'");
    }

    /**
     * List the keys directly under a KV2 path.
     *
     * @return array<int, string>
     */
    public function list(string $path): array
    {
        $response = $this->request(
            fn (PendingRequest $client) => $client->send('LIST', $this->kv2Url('metadata', $path)),
        );

        if ($response->status() === 404) {
            return [];
        }

        $this->throwIfFailed($response, "list '{$path}'");

        return $response->json('data.keys', []);
    }

    /**
     * Soft-delete the latest version of a secret. The data is recoverable via
     * Vault's undelete endpoint until it is destroyed. A missing path is a
     * no-op.
     */
    public function delete(string $path): void
    {
        $response = $this->request(
            fn (PendingRequest $client) => $client->delete($this->kv2Url('data', $path)),
        );

        if ($response->status() === 404) {
            return;
        }

        $this->throwIfFailed($response, "delete '{$path}'");
    }

    /**
     * Permanently destroy a secret and all of its versions and metadata. This
     * cannot be undone. A missing path is a no-op.
     */
    public function destroy(string $path): void
    {
        $response = $this->request(
            fn (PendingRequest $client) => $client->delete($this->kv2Url('metadata', $path)),
        );

        if ($response->status() === 404) {
            return;
        }

        $this->throwIfFailed($response, "destroy '{$path}'");
    }

    /**
     * Authenticate against Vault and cache the client token.
     *
     * For the "token" auth method this just returns the configured token. For
     * "approle" it performs an AppRole login.
     */
    public function authenticate(): string
    {
        if ($this->authMethod === 'token') {
            if (! $this->token) {
                throw new VaultException('Vault token auth selected but no VAULT_TOKEN configured.');
            }

            return $this->token;
        }

        return $this->approleLogin();
    }

    private function approleLogin(): string
    {
        $this->ensureConfigured();

        $roleId = $this->config['role_id'] ?? '';
        $secretId = $this->config['secret_id'] ?? '';

        if (! $roleId || ! $secretId) {
            throw new VaultException('Vault AppRole credentials not configured (role_id, secret_id).');
        }

        $request = $this->applyNamespaceHeader($this->baseRequest());

        try {
            $response = $request->post("{$this->addr}/v1/auth/approle/login", [
                'role_id' => $roleId,
                'secret_id' => $secretId,
            ]);
        } catch (ConnectionException $e) {
            throw new VaultException("Vault AppRole authentication failed: {$e->getMessage()}", previous: $e);
        }

        if ($response->failed()) {
            $this->log("Vault AppRole authentication failed: {$response->body()}", 'error');

            throw new VaultException("Vault AppRole authentication failed (HTTP {$response->status()}).");
        }

        $this->token = $response->json('auth.client_token');

        if (! $this->token) {
            throw new VaultException('Vault AppRole authentication returned no token.');
        }

        $this->log('Vault authentication successful');

        return $this->token;
    }

    /**
     * Run a request, transparently authenticating first and re-authenticating
     * once on a 401/403 (AppRole only) before retrying.
     *
     * @param  Closure(PendingRequest): Response  $callback
     */
    private function request(Closure $callback): Response
    {
        $response = $this->send($callback);

        if (in_array($response->status(), [401, 403], true) && $this->authMethod === 'approle') {
            $this->token = null;
            $response = $this->send($callback);
        }

        return $response;
    }

    /**
     * Execute a request callback, translating transport-level failures into a
     * VaultException so callers only ever have to catch one exception type.
     *
     * @param  Closure(PendingRequest): Response  $callback
     */
    private function send(Closure $callback): Response
    {
        try {
            return $callback($this->client());
        } catch (ConnectionException $e) {
            throw new VaultException("Vault request failed: {$e->getMessage()}", previous: $e);
        }
    }

    private function client(): PendingRequest
    {
        if (! $this->token) {
            $this->authenticate();
        }

        $request = $this->baseRequest()
            ->withToken($this->token)
            ->acceptJson();

        if ($this->namespaceMode === 'header') {
            $request = $this->applyNamespaceHeader($request);
        }

        return $request;
    }

    private function baseRequest(): PendingRequest
    {
        $verify = $this->config['verify'] ?? true;

        return Http::withOptions([
            'verify' => $verify,
        ])->timeout($this->config['timeout'] ?? 10);
    }

    /**
     * Attach the X-Vault-Namespace header when an Enterprise namespace is set.
     */
    private function applyNamespaceHeader(PendingRequest $request): PendingRequest
    {
        if ($this->authNamespace === '') {
            return $request;
        }

        return $request->withHeaders(['X-Vault-Namespace' => $this->authNamespace]);
    }

    private function ensureConfigured(): void
    {
        if (empty($this->addr)) {
            throw new VaultException('Vault is required. Set the vault.addr config (VAULT_ADDR).');
        }
    }

    private function throwIfFailed(Response $response, string $action): void
    {
        if ($response->failed()) {
            $this->log("Vault {$action} failed: {$response->body()}", 'error');

            throw new VaultException("Vault {$action} failed (HTTP {$response->status()}).");
        }
    }

    private function log(string $message, string $level = 'info'): void
    {
        $channel = $this->config['log_channel'] ?? null;

        if ($channel === null) {
            return;
        }

        Log::channel($channel)->{$level}($message);
    }

    /**
     * Build a KV2 URL: /v1/{prefix}/{type}/{path}, where the prefix is the KV2
     * mount in header mode and the full KV namespace path in path mode.
     *
     * The caller-supplied path is URL-encoded segment by segment so stray
     * characters (spaces, "?", "#", "..") can't malform or traverse the request.
     */
    private function kv2Url(string $type, string $path): string
    {
        $prefix = $this->namespaceMode === 'path' ? $this->kvNamespace : $this->mount;
        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $path)));

        return "{$this->addr}/v1/{$prefix}/{$type}/{$encodedPath}";
    }
}
