<?php

namespace Avarewase\SsoClient\Tests\Feature;

use Avarewase\SsoClient\Client\AvarewaseClient;
use Avarewase\SsoClient\Tests\TestCase;

class BaseUrlHttpsEnforcementTest extends TestCase
{
    protected function resolveClient(string $env, string $baseUrl): AvarewaseClient
    {
        $this->app['env'] = $env;
        config(['avarewase-sso.base_url' => $baseUrl]);
        $this->app->forgetInstance(AvarewaseClient::class);

        return $this->app->make(AvarewaseClient::class);
    }

    public function test_cleartext_base_url_is_refused_in_production(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->resolveClient('production', 'http://auth.avarewase.test');
    }

    public function test_a_schemeless_base_url_is_refused_in_production(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->resolveClient('production', 'auth.avarewase.test');
    }

    public function test_https_base_url_is_accepted_in_production(): void
    {
        $this->assertInstanceOf(AvarewaseClient::class, $this->resolveClient('production', 'https://auth.avarewase.test'));
    }

    public function test_cleartext_base_url_is_allowed_locally(): void
    {
        $this->assertInstanceOf(AvarewaseClient::class, $this->resolveClient('local', 'http://auth.avarewase.test'));
    }
}
