<?php

namespace Avarewase\SsoClient\Tests\Feature;

use Avarewase\SsoClient\Exceptions\AvarewaseStateMismatchException;
use Avarewase\SsoClient\Tests\TestCase;

class AvarewaseAuthCallbackStateTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
    }

    public function test_an_array_state_is_a_clean_state_mismatch(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(AvarewaseStateMismatchException::class);

        $this->withSession(['avarewase_sso.state' => 'expected', 'avarewase_sso.code_verifier' => 'v'])
            ->get('/login/avarewase/callback?code=abc&state[]=expected');
    }

    public function test_a_wrong_state_is_a_state_mismatch(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(AvarewaseStateMismatchException::class);

        $this->withSession(['avarewase_sso.state' => 'expected', 'avarewase_sso.code_verifier' => 'v'])
            ->get('/login/avarewase/callback?code=abc&state=other');
    }

    public function test_a_missing_session_state_is_a_state_mismatch(): void
    {
        $this->withoutExceptionHandling();
        $this->expectException(AvarewaseStateMismatchException::class);

        $this->get('/login/avarewase/callback?code=abc&state=anything');
    }
}
