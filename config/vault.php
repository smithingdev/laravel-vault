<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Vault Address
    |--------------------------------------------------------------------------
    |
    | Base URL of the Vault server, e.g. https://vault.example.com (no /v1).
    |
    */

    'addr' => env('VAULT_ADDR', ''),

    /*
    |--------------------------------------------------------------------------
    | Namespace Mode
    |--------------------------------------------------------------------------
    |
    | How the Vault Enterprise namespace is applied to requests:
    |
    |  - header: the conventional model used by the Vault CLI and official
    |            clients. "namespace" is sent as the X-Vault-Namespace header on
    |            EVERY request, and "mount" (below) is the KV2 mount point baked
    |            into KV URIs as /v1/{mount}/data/{path}.
    |  - path:   legacy model. "kv_namespace" is the full path where the KV2
    |            engine is mounted and is embedded directly in every KV2 URI;
    |            the namespace header is sent on login only.
    |
    */

    'namespace_mode' => env('VAULT_NAMESPACE_MODE', 'header'),

    /*
    |--------------------------------------------------------------------------
    | Namespaces
    |--------------------------------------------------------------------------
    |
    | "namespace" is the Vault Enterprise namespace. In "header" mode it is sent
    | as the X-Vault-Namespace header on every request; in "path" mode it is
    | sent on login only. Leave empty if you do not use Enterprise namespaces.
    |
    | "mount" (header mode) is the KV2 engine mount point, e.g. "secret".
    |
    | "kv_namespace" (path mode only) is the full sub-namespace path where the
    | KV2 engine is mounted and is baked into every KV2 request URI.
    |
    */

    'namespace' => env('VAULT_NAMESPACE', ''),

    'mount' => env('VAULT_KV_MOUNT', 'secret'),

    'kv_namespace' => env('VAULT_KV_NAMESPACE', ''),

    /*
    |--------------------------------------------------------------------------
    | Authentication
    |--------------------------------------------------------------------------
    |
    | "auth_method" is either "approle" or "token".
    |
    |  - approle: logs in with role_id + secret_id and caches the returned
    |             client token. The client re-authenticates once on a 401/403
    |             and retries the failed request.
    |  - token:   uses a pre-issued token directly (dev machines, CI, or a
    |             Vault Agent sidecar). No login is performed and expired
    |             tokens cannot be refreshed automatically.
    |
    */

    'auth_method' => env('VAULT_AUTH_METHOD', 'approle'),

    'role_id' => env('VAULT_ROLE_ID', ''),

    'secret_id' => env('VAULT_SECRET_ID', ''),

    'token' => env('VAULT_TOKEN', ''),

    /*
    |--------------------------------------------------------------------------
    | TLS Verification
    |--------------------------------------------------------------------------
    |
    | Whether to verify the Vault server's TLS certificate. Keep this true in
    | production. Set to false ONLY for local/self-signed setups you trust, or
    | pass a path to a CA bundle to verify against a private CA.
    |
    */

    'verify' => env('VAULT_VERIFY', true),

    /*
    |--------------------------------------------------------------------------
    | Request Timeout (seconds)
    |--------------------------------------------------------------------------
    */

    'timeout' => (int) env('VAULT_TIMEOUT', 10),

    /*
    |--------------------------------------------------------------------------
    | Log Channel
    |--------------------------------------------------------------------------
    |
    | Optional log channel for authentication events. Leave null to disable
    | package logging entirely.
    |
    */

    'log_channel' => env('VAULT_LOG_CHANNEL'),

];
