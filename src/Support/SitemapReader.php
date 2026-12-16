<?php

declare(strict_types=1);

namespace Kyzegs\IndexNow\Support;

use Carbon\Exceptions\InvalidFormatException;
use DateTimeInterface;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use SimpleXMLElement;

/**
 * Reads the <loc> entries of a sitemap (a URL or a local file), following
 * sitemap indexes. Gzipped sitemaps are inflated; each sitemap is fetched
 * once, so a loop ends.
 */
class SitemapReader
{
    // The sitemap protocol's uncompressed size limit; bounds gzip bombs.
    protected const MAX_INFLATED_BYTES = 52_428_800;

    public function __construct(protected Http $http, protected Filesystem $files) {}

    /**
     * With $since, only <url> entries whose <lastmod> is at or after it are
     * kept; sitemap index entries are always followed.
     *
     * @return list<string>
     */
    public function urls(string $sitemap, ?DateTimeInterface $since = null, int $maxDepth = 5): array
    {
        $urls = [];
        $visited = [];
        $this->read($sitemap, $since, $maxDepth, $urls, $visited);

        return array_keys($urls);
    }

    /**
     * @param  array<string, true>  $urls
     * @param  array<string, true>  $visited
     */
    protected function read(string $sitemap, ?DateTimeInterface $since, int $depth, array &$urls, array &$visited): void
    {
        if ($depth < 0 || isset($visited[$sitemap])) {
            return;
        }

        $visited[$sitemap] = true;
        $xml = $this->parse($sitemap, $this->fetch($sitemap));

        if ($xml->getName() === 'sitemapindex') {
            foreach ($xml->children() as $child) {
                $loc = trim((string) $child->loc);

                // A remote index must not make us read local files.
                if (self::isUrl($sitemap) && !self::isUrl($loc)) {
                    throw new InvalidArgumentException("Sitemap index [{$sitemap}] lists [{$loc}], which is not an http(s) URL.");
                }

                $this->read($loc, $since, $depth - 1, $urls, $visited);
            }

            return;
        }

        foreach ($xml->children() as $child) {
            $loc = trim((string) $child->loc);

            if ($loc !== '' && ($since === null || $this->modifiedSince(trim((string) $child->lastmod), $since))) {
                $urls[$loc] = true;
            }
        }
    }

    protected function modifiedSince(string $lastmod, DateTimeInterface $since): bool
    {
        try {
            return $lastmod !== '' && Carbon::parse($lastmod)->greaterThanOrEqualTo($since);
        } catch (InvalidFormatException) {
            return false;
        }
    }

    protected static function isUrl(string $sitemap): bool
    {
        return in_array(UrlList::scheme($sitemap), ['http', 'https'], true);
    }

    protected function fetch(string $sitemap): string
    {
        if (!self::isUrl($sitemap)) {
            return $this->files->exists($sitemap)
                ? $this->files->get($sitemap)
                : throw new InvalidArgumentException("Sitemap file [{$sitemap}] does not exist.");
        }

        try {
            $response = $this->http->get($sitemap);
        } catch (ConnectionException $exception) {
            throw new InvalidArgumentException("Sitemap [{$sitemap}] could not be reached: {$exception->getMessage()}", previous: $exception);
        }

        if ($response->failed()) {
            throw new InvalidArgumentException("Sitemap [{$sitemap}] could not be read: HTTP {$response->status()}.");
        }

        return $response->body();
    }

    protected function parse(string $sitemap, string $body): SimpleXMLElement
    {
        if (str_starts_with($body, "\x1f\x8b")) {
            $inflated = @gzdecode($body, self::MAX_INFLATED_BYTES);

            // gzdecode only enforces its limit per buffer round, so it can overshoot slightly.
            if ($inflated === false || strlen($inflated) > self::MAX_INFLATED_BYTES) {
                throw new InvalidArgumentException("[{$sitemap}] could not be inflated: the gzip data is corrupt or over 50 MB uncompressed.");
            }

            $body = $inflated;
        }

        $previous = libxml_use_internal_errors(true);
        $xml = simplexml_load_string($body, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($xml === false || !in_array($xml->getName(), ['urlset', 'sitemapindex'], true)) {
            throw new InvalidArgumentException("[{$sitemap}] is not a sitemap.");
        }

        return $xml;
    }
}
