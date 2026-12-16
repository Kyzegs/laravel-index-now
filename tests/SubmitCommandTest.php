<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Kyzegs\IndexNow\Jobs\SubmitUrls;

function sitemap(string $root, array $locs): string
{
    $entries = implode('', array_map(fn(string $loc): string => $root === 'urlset' ? "<url><loc>{$loc}</loc></url>" : "<sitemap><loc>{$loc}</loc></sitemap>", $locs));

    return "<?xml version=\"1.0\" encoding=\"UTF-8\"?><{$root} xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">{$entries}</{$root}>";
}

it('queues the urls given as arguments', function () {
    Queue::fake();

    $this->artisan('index-now:submit', ['urls' => ['https://example.com/a', '/b']])
        ->expectsOutputToContain('Queued 2 URL(s) in 1 job(s).')
        ->assertSuccessful();

    Queue::assertPushed(SubmitUrls::class, fn(SubmitUrls $job): bool => $job->urls === ['https://example.com/a', 'https://example.com/b']);
});

it('queues one job per batch', function () {
    config(['index-now.batch_size' => 2]);
    Queue::fake();

    $this->artisan('index-now:submit', ['urls' => ['/a', '/b', '/c']])->assertSuccessful();

    Queue::assertPushed(SubmitUrls::class, 2);
});

it('resolves paths against index-now.host without app.url', function () {
    config(['app.url' => '', 'index-now.host' => 'example.com']);
    Queue::fake();

    $this->artisan('index-now:submit', ['urls' => ['/a']])->assertSuccessful();

    Queue::assertPushed(SubmitUrls::class, fn(SubmitUrls $job): bool => $job->urls === ['https://example.com/a']);
});

it('counts only the urls of queued batches', function () {
    config(['index-now.batch_size' => 1]);
    Queue::fake();

    $this->artisan('index-now:submit', ['urls' => ['/a', 'https://other.com/b']])
        ->expectsOutputToContain('Queued 1 URL(s) in 1 job(s).')
        ->assertSuccessful();
});

it('sends right away with --sync', function () {
    Http::fake();

    $this->artisan('index-now:submit', ['urls' => ['/a'], '--sync' => true])
        ->expectsOutputToContain('Submitted 1 URL(s) in 1 request(s).')
        ->assertSuccessful();

    Http::assertSentCount(1);
});

it('reports a refused submission', function () {
    Http::fake(['*' => Http::response('', 403)]);

    $this->artisan('index-now:submit', ['urls' => ['/a'], '--sync' => true])
        ->expectsOutputToContain('403')
        ->assertFailed();
});

it('reads urls from a file', function () {
    $path = sys_get_temp_dir() . '/index-now-urls.txt';
    File::put($path, "https://example.com/a\n\n# comment\n/b\r\n");
    Queue::fake();

    $this->artisan('index-now:submit', ['--file' => $path])->assertSuccessful();

    Queue::assertPushed(SubmitUrls::class, fn(SubmitUrls $job): bool => $job->urls === ['https://example.com/a', 'https://example.com/b']);

    File::delete($path);
});

it('fails on a missing file', function () {
    $this->artisan('index-now:submit', ['--file' => '/nope/urls.txt'])
        ->expectsOutputToContain('does not exist')
        ->assertFailed();
});

it('reads sitemaps, following indexes and gzip, each once', function () {
    Http::fake([
        'example.com/sitemap.xml' => Http::response(sitemap('sitemapindex', ['https://example.com/pages.xml', 'https://example.com/posts.xml.gz', 'https://example.com/sitemap.xml'])),
        'example.com/pages.xml' => Http::response(sitemap('urlset', ['https://example.com/', 'https://example.com/about'])),
        'example.com/posts.xml.gz' => Http::response(gzencode(sitemap('urlset', ['https://example.com/post', 'https://example.com/about']))),
    ]);
    Queue::fake();

    $this->artisan('index-now:submit', ['--sitemap' => ['https://example.com/sitemap.xml']])->assertSuccessful();

    Queue::assertPushed(SubmitUrls::class, fn(SubmitUrls $job): bool => $job->urls === ['https://example.com/', 'https://example.com/about', 'https://example.com/post']);
    Http::assertSentCount(3);
});

it('rejects something that is not a sitemap', function () {
    Http::fake(['*' => Http::response('<html></html>')]);

    $this->artisan('index-now:submit', ['--sitemap' => ['https://example.com/sitemap.xml']])
        ->expectsOutputToContain('is not a sitemap')
        ->assertFailed();
});

it('reports a gzipped sitemap that cannot be inflated', function () {
    Http::fake(['*' => Http::response("\x1f\x8b" . 'not gzip at all')]);

    $this->artisan('index-now:submit', ['--sitemap' => ['https://example.com/sitemap.xml.gz']])
        ->expectsOutputToContain('[https://example.com/sitemap.xml.gz] could not be inflated')
        ->assertFailed();
});

it('refuses a gzipped sitemap over the uncompressed size limit', function () {
    $raw = str_repeat(' ', 52_428_800 + 1);
    $gzipped = (string) gzencode($raw);
    unset($raw);
    Http::fake(['*' => Http::response($gzipped)]);

    $this->artisan('index-now:submit', ['--sitemap' => ['https://example.com/sitemap.xml.gz']])
        ->expectsOutputToContain('[https://example.com/sitemap.xml.gz] could not be inflated')
        ->assertFailed();
});

it('reports a sitemap that cannot be read', function () {
    Http::fake(['*' => Http::response('', 404)]);

    $this->artisan('index-now:submit', ['--sitemap' => ['https://example.com/sitemap.xml']])
        ->expectsOutputToContain('Sitemap [https://example.com/sitemap.xml] could not be read: HTTP 404.')
        ->assertFailed();
});

it('reports a sitemap that cannot be reached', function () {
    Http::fake(fn() => throw new ConnectionException('Connection refused'));

    $this->artisan('index-now:submit', ['--sitemap' => ['https://example.com/sitemap.xml']])
        ->expectsOutputToContain('Sitemap [https://example.com/sitemap.xml] could not be reached')
        ->assertFailed();
});

it('lists the urls on a dry run', function () {
    Queue::fake();
    Http::fake();

    $this->artisan('index-now:submit', ['urls' => ['/a', '/b'], '--dry-run' => true])
        ->expectsOutput('https://example.com/a')
        ->expectsOutput('https://example.com/b')
        ->expectsOutputToContain('2 URL(s) would be submitted.')
        ->assertSuccessful();

    Queue::assertNothingPushed();
    Http::assertNothingSent();
});

it('fails on invalid urls', function () {
    $this->artisan('index-now:submit', ['urls' => ['not a url']])
        ->expectsOutputToContain('not an absolute http(s) URL')
        ->assertFailed();
});

it('fails with nothing to submit', function () {
    $this->artisan('index-now:submit')
        ->expectsOutputToContain('No URLs to submit')
        ->assertFailed();
});

it('warns when nothing will be sent', function () {
    config(['index-now.enabled' => false]);
    Queue::fake();

    $this->artisan('index-now:submit', ['urls' => ['/a']])
        ->expectsOutputToContain('disabled or has no key')
        ->expectsOutputToContain('Queued 0 URL(s) in 0 job(s).')
        ->assertSuccessful();
});

it('reads a local sitemap file, gzipped too', function () {
    $dir = sys_get_temp_dir() . '/index-now-sitemaps';
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/sitemap.xml", sitemap('sitemapindex', ["{$dir}/pages.xml.gz", 'https://example.com/posts.xml']));
    File::put("{$dir}/pages.xml.gz", (string) gzencode(sitemap('urlset', ['https://example.com/a'])));
    Http::fake(['example.com/posts.xml' => Http::response(sitemap('urlset', ['https://example.com/b']))]);
    Queue::fake();

    $this->artisan('index-now:submit', ['--sitemap' => ["{$dir}/sitemap.xml"]])->assertSuccessful();

    Queue::assertPushed(SubmitUrls::class, fn(SubmitUrls $job): bool => $job->urls === ['https://example.com/a', 'https://example.com/b']);
    Http::assertSentCount(1);

    File::deleteDirectory($dir);
});

it('reads a sitemap path relative to the working directory', function () {
    $dir = sys_get_temp_dir() . '/index-now-relative';
    File::ensureDirectoryExists("{$dir}/public");
    File::put("{$dir}/public/sitemap.xml", sitemap('urlset', ['https://example.com/a']));
    $cwd = (string) getcwd();
    chdir($dir);
    Queue::fake();

    try {
        $this->artisan('index-now:submit', ['--sitemap' => ['public/sitemap.xml']])->assertSuccessful();
    } finally {
        chdir($cwd);
        File::deleteDirectory($dir);
    }

    Queue::assertPushed(SubmitUrls::class, fn(SubmitUrls $job): bool => $job->urls === ['https://example.com/a']);
});

it('fails on a missing sitemap file', function () {
    $this->artisan('index-now:submit', ['--sitemap' => ['public/nope.xml']])
        ->expectsOutputToContain('Sitemap file [public/nope.xml] does not exist.')
        ->assertFailed();
});

function datedSitemap(array $lastmods): string
{
    $entries = '';

    foreach ($lastmods as $loc => $lastmod) {
        $entries .= "<url><loc>{$loc}</loc>" . ($lastmod !== null ? "<lastmod>{$lastmod}</lastmod>" : '') . '</url>';
    }

    return "<?xml version=\"1.0\" encoding=\"UTF-8\"?><urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">{$entries}</urlset>";
}

it('keeps only sitemap urls modified since --since', function () {
    Http::fake([
        'example.com/sitemap.xml' => Http::response(sitemap('sitemapindex', ['https://example.com/pages.xml'])),
        'example.com/pages.xml' => Http::response(datedSitemap([
            'https://example.com/utc' => '2026-12-15T10:00:00Z',
            'https://example.com/offset' => '2026-12-15T10:00:00+01:00',
            'https://example.com/day' => '2026-12-16',
            'https://example.com/old-day' => '2026-12-14',
            'https://example.com/undated' => null,
            'https://example.com/garbage' => 'whenever',
        ])),
    ]);
    Queue::fake();

    $this->artisan('index-now:submit', ['urls' => ['/argument'], '--sitemap' => ['https://example.com/sitemap.xml'], '--since' => '2026-12-15 09:30:00'])->assertSuccessful();

    Queue::assertPushed(SubmitUrls::class, fn(SubmitUrls $job): bool => $job->urls === ['https://example.com/argument', 'https://example.com/utc', 'https://example.com/day']);
});

it('accepts a relative --since', function () {
    $this->travelTo('2026-12-16 12:00:00');
    Http::fake(['*' => Http::response(datedSitemap([
        'https://example.com/new' => '2026-12-16T01:00:00+00:00',
        'https://example.com/old' => '2026-12-15T11:00:00+00:00',
    ]))]);
    Queue::fake();

    $this->artisan('index-now:submit', ['--sitemap' => ['https://example.com/sitemap.xml'], '--since' => '24 hours ago'])->assertSuccessful();

    Queue::assertPushed(SubmitUrls::class, fn(SubmitUrls $job): bool => $job->urls === ['https://example.com/new']);
});

it('needs --sitemap for --since', function () {
    $this->artisan('index-now:submit', ['urls' => ['/a'], '--since' => 'yesterday'])
        ->expectsOutputToContain('--since needs --sitemap.')
        ->assertFailed();
});

it('fails on an unparseable --since', function () {
    Http::fake();

    $this->artisan('index-now:submit', ['--sitemap' => ['https://example.com/sitemap.xml'], '--since' => 'not a date'])
        ->expectsOutputToContain('--since [not a date] is not a date or time.')
        ->assertFailed();

    Http::assertNothingSent();
});

it('does not read local files listed by a remote sitemap index', function () {
    $path = sys_get_temp_dir() . '/index-now-secret.xml';
    File::put($path, sitemap('urlset', ['https://example.com/secret']));
    Http::fake(['*' => Http::response(sitemap('sitemapindex', [$path]))]);
    Queue::fake();

    $this->artisan('index-now:submit', ['--sitemap' => ['https://example.com/sitemap.xml']])
        ->expectsOutputToContain("Sitemap index [https://example.com/sitemap.xml] lists [{$path}], which is not an http(s) URL.")
        ->assertFailed();

    Queue::assertNothingPushed();
    File::delete($path);
});
