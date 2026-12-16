<?php

namespace Avarewase\SsoClient\Providers;

use Avarewase\SsoClient\Client\AvarewaseClient;
use Avarewase\SsoClient\Client\PkceGenerator;
use Avarewase\SsoClient\Console\InstallCommand;
use Avarewase\SsoClient\Contracts\ProvisionsAvarewaseUsers;
use Illuminate\Support\ServiceProvider;

class AvarewaseSsoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../../config/avarewase-sso.php', 'avarewase-sso');

        $this->app->singleton(PkceGenerator::class);

        $this->app->singleton(AvarewaseClient::class, function ($app) {
            $config = $app['config']->get('avarewase-sso');

            // The client secret, authorization codes and tokens all travel to
            // base_url, so refuse cleartext outside local development.
            if (! $app->environment('local', 'testing')
                && strtolower((string) parse_url((string) ($config['base_url'] ?? ''), PHP_URL_SCHEME)) !== 'https') {
                throw new \InvalidArgumentException('AVAREWASE_SSO_BASE_URL must use https outside the local and testing environments.');
            }

            return new AvarewaseClient(
                config: $config,
                pkce: $app->make(PkceGenerator::class),
            );
        });

        $this->app->bind(ProvisionsAvarewaseUsers::class, function ($app) {
            $provisionerClass = $app['config']->get('avarewase-sso.provisioner');

            if ($provisionerClass === \Avarewase\SsoClient\Auth\DefaultAvarewaseUserProvisioner::class) {
                return new $provisionerClass($app['config']->get('avarewase-sso.user_model'));
            }

            return $app->make($provisionerClass);
        });
    }

    public function boot(): void
    {
        $this->app['router']->aliasMiddleware(
            'avarewase.auth',
            \Avarewase\SsoClient\Http\Middleware\AuthenticateWithSso::class,
        );

        if (config('avarewase-sso.routes.enabled')) {
            $this->loadRoutesFrom(__DIR__.'/../../routes/avarewase-sso.php');
        }

        // Independent of routes.enabled above: an app may use its own
        // login/callback controllers (as AR-Eftkad does) while still
        // wanting this package's logout webhook receiver.
        if (config('avarewase-sso.logout_webhook.enabled')) {
            $this->loadRoutesFrom(__DIR__.'/../../routes/avarewase-sso-logout-webhook.php');
        }

        $this->loadViewsFrom(__DIR__.'/../../resources/views', 'avarewase-sso');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../../config/avarewase-sso.php' => config_path('avarewase-sso.php'),
            ], 'avarewase-sso-config');

            $this->publishes([
                __DIR__.'/../../database/migrations/add_avarewase_columns_to_users_table.php.stub'
                    => database_path('migrations/'.date('Y_m_d_His', time()).'_add_avarewase_columns_to_users_table.php'),
                __DIR__.'/../../database/migrations/add_avarewase_date_of_birth_to_users_table.php.stub'
                    => database_path('migrations/'.date('Y_m_d_His', time() + 1).'_add_avarewase_date_of_birth_to_users_table.php'),
                __DIR__.'/../../database/migrations/add_avarewase_membership_code_to_users_table.php.stub'
                    => database_path('migrations/'.date('Y_m_d_His', time() + 2).'_add_avarewase_membership_code_to_users_table.php'),
                __DIR__.'/../../database/migrations/make_email_nullable_on_users_table.php.stub'
                    => database_path('migrations/'.date('Y_m_d_His', time() + 3).'_make_email_nullable_on_users_table.php'),
            ], 'avarewase-sso-migrations');

            $this->publishes([
                __DIR__.'/../../resources/views' => resource_path('views/vendor/avarewase-sso'),
            ], 'avarewase-sso-views');

            $this->publishes([
                __DIR__.'/../../stubs/avarewase-sso.env.example' => base_path('.avarewase-sso.env.example'),
            ], 'avarewase-sso-env');

            $this->commands([InstallCommand::class]);
        }
    }
}
