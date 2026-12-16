<?php

namespace Avarewase\SsoClient\Tests\Feature;

use Avarewase\SsoClient\Auth\DefaultAvarewaseUserProvisioner;
use Avarewase\SsoClient\DataObjects\AvarewaseUserInfo;
use Avarewase\SsoClient\Exceptions\AvarewaseSsoException;
use Avarewase\SsoClient\Tests\Fixtures\GuardedTestUser;
use Avarewase\SsoClient\Tests\TestCase;
use Illuminate\Support\Facades\Schema;

class DefaultAvarewaseUserProvisionerTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.default', 'testing');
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
    }

    protected function userInfo(string $sub = 'sub-123', string $email = 'jane@example.com', ?string $dateOfBirth = '1990-05-20', ?string $membershipCode = 'MEM-0042', bool $emailVerified = true): AvarewaseUserInfo
    {
        return new AvarewaseUserInfo(
            sub: $sub,
            name: 'Jane Doe',
            email: $email,
            emailVerified: $emailVerified,
            picture: 'https://auth.avarewase.test/avatar.jpg',
            dateOfBirth: $dateOfBirth,
            membershipCode: $membershipCode,
        );
    }

    public function test_it_saves_avarewase_sub_on_a_newly_created_user_even_when_the_model_guards_it(): void
    {
        $provisioner = new DefaultAvarewaseUserProvisioner(GuardedTestUser::class);

        $user = $provisioner->resolve($this->userInfo());

        $this->assertSame('sub-123', $user->avarewase_sub);
        $this->assertDatabaseHas('users', ['email' => 'jane@example.com', 'avarewase_sub' => 'sub-123']);
    }

    public function test_it_saves_date_of_birth_when_present_and_leaves_it_alone_when_absent(): void
    {
        $provisioner = new DefaultAvarewaseUserProvisioner(GuardedTestUser::class);

        $user = $provisioner->resolve($this->userInfo(dateOfBirth: '1990-05-20'));
        $this->assertSame('1990-05-20', $user->date_of_birth->toDateString());

        $provisioner->resolve($this->userInfo(dateOfBirth: null));
        $this->assertSame('1990-05-20', $user->fresh()->date_of_birth->toDateString());
    }

    public function test_it_saves_membership_code_when_present_and_leaves_it_alone_when_absent(): void
    {
        $provisioner = new DefaultAvarewaseUserProvisioner(GuardedTestUser::class);

        $user = $provisioner->resolve($this->userInfo(membershipCode: 'MEM-0042'));
        $this->assertSame('MEM-0042', $user->avarewase_membership_code);

        $provisioner->resolve($this->userInfo(membershipCode: null));
        $this->assertSame('MEM-0042', $user->fresh()->avarewase_membership_code);
    }

    public function test_repeat_login_finds_the_same_user_by_sub_instead_of_creating_a_duplicate(): void
    {
        $provisioner = new DefaultAvarewaseUserProvisioner(GuardedTestUser::class);

        $first = $provisioner->resolve($this->userInfo());
        $second = $provisioner->resolve($this->userInfo());

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, GuardedTestUser::query()->count());
    }

    public function test_it_links_an_existing_unbound_user_by_verified_email(): void
    {
        $existing = GuardedTestUser::query()->forceCreate(['name' => 'Jane', 'email' => 'jane@example.com']);

        $user = (new DefaultAvarewaseUserProvisioner(GuardedTestUser::class))->resolve($this->userInfo());

        $this->assertSame($existing->id, $user->id);
        $this->assertSame('sub-123', $user->fresh()->avarewase_sub);
    }

    public function test_it_does_not_link_by_email_when_the_sso_has_not_verified_it(): void
    {
        $existing = GuardedTestUser::query()->forceCreate(['name' => 'Admin', 'email' => 'jane@example.com']);

        $user = (new DefaultAvarewaseUserProvisioner(GuardedTestUser::class))
            ->resolve($this->userInfo(emailVerified: false));

        $this->assertNotSame($existing->id, $user->id);
        $this->assertNull($existing->fresh()->avarewase_sub);
    }

    public function test_it_refuses_to_relink_an_email_match_already_bound_to_another_sub(): void
    {
        GuardedTestUser::query()->forceCreate(['email' => 'jane@example.com', 'avarewase_sub' => 'other-sub']);

        try {
            (new DefaultAvarewaseUserProvisioner(GuardedTestUser::class))->resolve($this->userInfo(sub: 'attacker-sub'));
            $this->fail('Expected AvarewaseSsoException');
        } catch (AvarewaseSsoException) {
            $this->assertDatabaseHas('users', ['email' => 'jane@example.com', 'avarewase_sub' => 'other-sub']);
        }
    }

    /**
     * @dataProvider unsafePictureUrls
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafePictureUrls')]
    public function test_it_refuses_to_fetch_unsafe_picture_urls(string $url): void
    {
        $this->assertFalse($this->probe()->check($url));
    }

    public static function unsafePictureUrls(): array
    {
        return [
            'plain http' => ['http://8.8.8.8/a.jpg'],
            'file scheme' => ['file:///etc/passwd'],
            'cloud metadata' => ['https://169.254.169.254/latest/meta-data/'],
            'loopback' => ['https://127.0.0.1/a.jpg'],
            'localhost name' => ['https://localhost/a.jpg'],
            'private 10/8' => ['https://10.0.0.5/a.jpg'],
            'private 192.168' => ['https://192.168.1.1/a.jpg'],
            'ipv6 loopback' => ['https://[::1]/a.jpg'],
            'ipv4-mapped loopback' => ['https://[::ffff:127.0.0.1]/a.jpg'],
            'ipv6 unique local' => ['https://[fd00::1]/a.jpg'],
            'userinfo trick' => ['https://user:pw@8.8.8.8/a.jpg'],
            'no host' => ['https:///a.jpg'],
            'unresolvable host' => ['https://does-not-exist.invalid/a.jpg'],
        ];
    }

    public function test_it_allows_https_urls_on_public_addresses(): void
    {
        $this->assertTrue($this->probe()->check('https://8.8.8.8/a.jpg'));
        $this->assertTrue($this->probe()->check('https://[2001:4860:4860::8888]/a.jpg'));
    }

    protected function probe(): object
    {
        return new class(GuardedTestUser::class) extends DefaultAvarewaseUserProvisioner
        {
            public function check(string $url): bool
            {
                return $this->isSafePictureUrl($url);
            }
        };
    }

    public function test_it_keeps_the_current_email_when_the_sso_email_belongs_to_another_local_user(): void
    {
        GuardedTestUser::query()->forceCreate(['name' => 'Other', 'email' => 'taken@example.com']);
        $mine = GuardedTestUser::query()->forceCreate(['name' => 'Jane', 'email' => 'old@example.com', 'avarewase_sub' => 'sub-123']);

        $user = (new DefaultAvarewaseUserProvisioner(GuardedTestUser::class))
            ->resolve($this->userInfo(email: 'taken@example.com'));

        $this->assertSame($mine->id, $user->id);
        $this->assertSame('old@example.com', $user->fresh()->email);
        $this->assertSame(2, GuardedTestUser::query()->count());
    }

    public function test_it_still_updates_the_email_when_it_is_free(): void
    {
        $mine = GuardedTestUser::query()->forceCreate(['name' => 'Jane', 'email' => 'old@example.com', 'avarewase_sub' => 'sub-123']);

        (new DefaultAvarewaseUserProvisioner(GuardedTestUser::class))->resolve($this->userInfo(email: 'new@example.com'));

        $this->assertSame('new@example.com', $mine->fresh()->email);
    }
}
