<?php

namespace Smithingdev\Vault\Facades;

use Illuminate\Support\Facades\Facade;
use Smithingdev\Vault\VaultService;

/**
 * @method static string namespace()
 * @method static VaultService withNamespace(string $namespace)
 * @method static string kvNamespace()
 * @method static VaultService withKvNamespace(string $namespace)
 * @method static array<string, mixed>|null read(string $path, ?int $version = null)
 * @method static void write(string $path, array<string, mixed> $data)
 * @method static array<int, string> list(string $path)
 * @method static void delete(string $path)
 * @method static void destroy(string $path)
 * @method static string authenticate()
 *
 * @see VaultService
 */
class Vault extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return VaultService::class;
    }
}
