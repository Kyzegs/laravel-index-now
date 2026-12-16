<?php

declare(strict_types=1);

namespace Kyzegs\IndexNow;

use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Foundation\Console\AboutCommand;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Kyzegs\IndexNow\Commands\GenerateKeyCommand;
use Kyzegs\IndexNow\Commands\PublishKeyCommand;
use Kyzegs\IndexNow\Commands\SubmitCommand;
use Kyzegs\IndexNow\Commands\VerifyCommand;
use Kyzegs\IndexNow\Exceptions\InvalidConfiguration;
use Kyzegs\IndexNow\Http\KeyController;
use Kyzegs\IndexNow\Support\Settings;
use Kyzegs\IndexNow\Support\UrlList;

class IndexNowServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/index-now.php', 'index-now');

        $this->app->scoped(IndexNow::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__ . '/../config/index-now.php' => config_path('index-now.php')], 'index-now-config');

            $this->commands([GenerateKeyCommand::class, PublishKeyCommand::class, SubmitCommand::class, VerifyCommand::class]);

            // Reads raw settings so a half-configured app can still run `about`.
            AboutCommand::add('IndexNow', function (): array {
                $settings = $this->app->make(Settings::class);
                $key = $settings->key();
                $endpoints = $settings->strings('index-now.endpoints');

                try {
                    $hosts = $settings->hosts();
                    $keyFile = $settings->keyLocation($hosts[0], UrlList::scheme($settings->root()) ?: 'https');
                } catch (InvalidConfiguration) {
                    $hosts = [];
                    $keyFile = null;
                }

                return [
                    'Enabled' => $settings->enabled() ? '<fg=green;options=bold>ENABLED</>' : 'OFF',
                    'Key' => match (true) {
                        $key === null => '<fg=yellow;options=bold>NOT SET</>',
                        !Settings::isValidKey($key) => '<fg=yellow;options=bold>INVALID</>',
                        default => 'set',
                    },
                    'Key file' => $keyFile ?? '-',
                    'Hosts' => $hosts !== [] ? implode(', ', $hosts) : '<fg=yellow;options=bold>NONE</>',
                    'Endpoints' => $endpoints !== [] ? implode(', ', $endpoints) : '<fg=yellow;options=bold>NONE</>',
                ];
            });
        }

        $this->registerKeyRoute();
    }

    protected function registerKeyRoute(): void
    {
        $settings = $this->app->make(Settings::class);

        if (!$settings->bool('index-now.key_route', true)) {
            return;
        }

        if ($this->app instanceof CachesRoutes && $this->app->routesAreCached()) {
            return;
        }

        $key = $settings->key();

        if ($key === null || !Settings::isValidKey($key)) {
            return;
        }

        $this->app->make(Router::class)->get((string) $settings->keyFilePath($key), KeyController::class)->name('index-now.key');
    }
}
