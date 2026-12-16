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
use Kyzegs\IndexNow\Http\KeyController;
use Kyzegs\IndexNow\Support\Settings;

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

            $this->commands([GenerateKeyCommand::class, PublishKeyCommand::class, SubmitCommand::class]);

            AboutCommand::add('IndexNow', fn(): array => [
                'Enabled' => $this->app->make(IndexNow::class)->isEnabled() ? '<fg=green;options=bold>ENABLED</>' : 'OFF',
                'Key' => $this->app->make(IndexNow::class)->key() !== null ? 'set' : '<fg=yellow;options=bold>NOT SET</>',
                'Endpoints' => implode(', ', $this->app->make(IndexNow::class)->endpoints()),
            ]);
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
