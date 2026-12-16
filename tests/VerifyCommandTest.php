<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Kyzegs\IndexNow\Tests\TestCase;

it('passes when the key file is served', function () {
    Http::fake(['example.com/' . TestCase::KEY . '.txt' => Http::response(TestCase::KEY . "\n")]);

    // URL and status share one line, which expectsOutputToContain() can only match once before Laravel 13.
    expect(Artisan::call('index-now:verify'))->toBe(0)
        ->and(Artisan::output())->toMatch('~https://example\.com/' . TestCase::KEY . '\.txt\W.*OK~');
});

it('uses the scheme of app.url', function () {
    config(['app.url' => 'http://example.com']);
    Http::fake(['*' => Http::response(TestCase::KEY)]);

    $this->artisan('index-now:verify')->assertSuccessful();

    Http::assertSent(fn($request): bool => $request->url() === 'http://example.com/' . TestCase::KEY . '.txt');
});

it('reports a missing key file', function () {
    Http::fake(['*' => Http::response('', 404)]);

    $this->artisan('index-now:verify')
        ->expectsOutputToContain('HTTP 404')
        ->assertFailed();
});

it('reports a key file with the wrong content', function () {
    Http::fake(['*' => Http::response('<html>welcome</html>')]);

    $this->artisan('index-now:verify')
        ->expectsOutputToContain('CONTENT DOES NOT MATCH THE KEY')
        ->assertFailed();
});

it('reports an unreachable host', function () {
    Http::fake(fn() => throw new ConnectionException('Connection refused'));

    $this->artisan('index-now:verify')
        ->expectsOutputToContain('UNREACHABLE')
        ->assertFailed();
});

it('checks every host', function () {
    config(['index-now.hosts' => ['shop.example.com']]);
    Http::fake([
        'https://example.com/*' => Http::response(TestCase::KEY),
        'shop.example.com/*' => Http::response('', 404),
    ]);

    expect(Artisan::call('index-now:verify'))->toBe(1)
        ->and(Artisan::output())
        ->toMatch('~https://example\.com/' . TestCase::KEY . '\.txt\W.*OK~')
        ->toMatch('~https://shop\.example\.com/' . TestCase::KEY . '\.txt\W.*HTTP 404~');

    Http::assertSentCount(2);
});

it('fails without a key', function () {
    config(['index-now.key' => null]);
    Http::fake();

    $this->artisan('index-now:verify')
        ->expectsOutputToContain('INDEXNOW_KEY is not set')
        ->assertFailed();

    Http::assertNothingSent();
});

it('fails on an invalid key', function () {
    config(['index-now.key' => 'short']);

    $this->artisan('index-now:verify')
        ->expectsOutputToContain('8 to 128 characters')
        ->assertFailed();
});

it('fails without a host', function () {
    config(['app.url' => '', 'index-now.host' => null]);

    $this->artisan('index-now:verify')
        ->expectsOutputToContain('IndexNow has no host')
        ->assertFailed();
});
