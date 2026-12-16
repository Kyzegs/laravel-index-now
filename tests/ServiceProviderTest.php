<?php

declare(strict_types=1);

use Illuminate\Foundation\Console\AboutCommand;
use Kyzegs\IndexNow\IndexNow;

it('binds one instance per scope', function () {
    $first = app(IndexNow::class);

    expect(app(IndexNow::class))->toBe($first);

    app()->forgetScopedInstances();

    expect(app(IndexNow::class))->not->toBe($first);
});

it('reports itself in about', function () {
    $this->artisan(AboutCommand::class, ['--only' => 'indexnow'])
        ->expectsOutputToContain('ENABLED')
        ->expectsOutputToContain('api.indexnow.org')
        ->expectsOutputToContain('https://example.com/a1b2c3d4e5f60718.txt')
        ->assertSuccessful();
});

it('lists every host in about', function () {
    config(['index-now.hosts' => ['shop.example.com']]);

    $this->artisan(AboutCommand::class, ['--only' => 'indexnow'])
        ->expectsOutputToContain('example.com, shop.example.com')
        ->assertSuccessful();
});

it('flags an invalid key in about', function () {
    config(['index-now.key' => 'short']);

    $this->artisan(AboutCommand::class, ['--only' => 'indexnow'])
        ->expectsOutputToContain('INVALID')
        ->assertSuccessful();
});

it('reports itself in about without endpoints or host', function () {
    config(['index-now.endpoints' => [], 'app.url' => '', 'index-now.host' => null]);

    $this->artisan(AboutCommand::class, ['--only' => 'indexnow'])
        ->expectsOutputToContain('NONE')
        ->doesntExpectOutputToContain('.txt')
        ->assertSuccessful();
});

it('publishes its config', function () {
    $this->artisan('vendor:publish', ['--tag' => 'index-now-config'])->assertSuccessful();

    expect(config_path('index-now.php'))->toBeFile();

    unlink(config_path('index-now.php'));
});
