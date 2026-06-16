<?php

namespace Smithingdev\Vault\Tests;

use Orchestra\Testbench\TestCase as Orchestra;
use Smithingdev\Vault\VaultServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [VaultServiceProvider::class];
    }
}
