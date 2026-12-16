<?php

namespace Avarewase\SsoClient\Tests\Feature;

use Avarewase\SsoClient\Tests\TestCase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

class AuthenticateWithSsoTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('avarewase-sso.user_model', \Avarewase\SsoClient\Tests\Fixtures\GuardedTestUser::class);
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('avarewase_sub')->nullable()->unique();
            $table->string('avarewase_avatar')->nullable();
            $table->string('avarewase_membership_code')->nullable();
            $table->date('date_of_birth')->nullable();
            $table->timestamp('email_verified_at')->nullable();
        });

        Cache::flush();

        Route::middleware('avarewase.auth')->get('/_protected', fn () => response()->json(['ok' => true]));
    }

    protected function fakeUserInfo(array $extra = []): void
    {
        Http::fake([
            'auth.avarewase.test/api/userinfo' => Http::response(array_merge([
                'sub' => 'sub-1',
                'name' => 'Jane',
                'email' => 'jane@example.com',
                'email_verified' => true,
            ], $extra)),
        ]);
    }

    protected function callProtected(string $token = 'tok')
    {
        return $this->getJson('/_protected', ['Authorization' => 'Bearer '.$token]);
    }

    public function test_it_rejects_a_missing_bearer_token(): void
    {
        $this->getJson('/_protected')->assertUnauthorized();
    }

    public function test_it_accepts_a_token_whose_aud_is_this_client(): void
    {
        $this->fakeUserInfo(['aud' => 'test-client-id']);

        $this->callProtected()->assertOk();
        $this->assertDatabaseHas('users', ['avarewase_sub' => 'sub-1']);
    }

    public function test_it_accepts_this_client_among_a_list_of_audiences(): void
    {
        $this->fakeUserInfo(['aud' => ['other', 'test-client-id']]);

        $this->callProtected()->assertOk();
    }

    public function test_it_accepts_the_client_id_claim_as_audience(): void
    {
        $this->fakeUserInfo(['client_id' => 'test-client-id']);

        $this->callProtected()->assertOk();
    }

    public function test_it_rejects_a_token_issued_to_another_client(): void
    {
        $this->fakeUserInfo(['aud' => 'some-other-client']);

        $this->callProtected()->assertUnauthorized();
        $this->assertDatabaseMissing('users', ['avarewase_sub' => 'sub-1']);
    }

    public function test_a_mismatching_audience_is_rejected_even_when_audience_is_optional(): void
    {
        config(['avarewase-sso.require_audience' => false]);
        $this->fakeUserInfo(['aud' => 'some-other-client']);

        $this->callProtected()->assertUnauthorized();
    }

    public function test_it_rejects_a_missing_audience_claim_by_default(): void
    {
        $this->fakeUserInfo();

        $this->callProtected()->assertUnauthorized();
    }

    public function test_it_tolerates_a_missing_audience_claim_when_not_required(): void
    {
        config(['avarewase-sso.require_audience' => false]);
        $this->fakeUserInfo();

        $this->callProtected()->assertOk();
    }

    public function test_it_rejects_when_the_sso_rejects_the_token(): void
    {
        Http::fake(['auth.avarewase.test/api/userinfo' => Http::response(['message' => 'Unauthenticated.'], 401)]);

        $this->callProtected()->assertUnauthorized();
    }
}
