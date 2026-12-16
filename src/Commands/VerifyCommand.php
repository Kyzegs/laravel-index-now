<?php

declare(strict_types=1);

namespace Kyzegs\IndexNow\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Kyzegs\IndexNow\Exceptions\InvalidConfiguration;
use Kyzegs\IndexNow\Support\Sender;
use Kyzegs\IndexNow\Support\Settings;
use Kyzegs\IndexNow\Support\UrlList;

/**
 * Fetches the key file from every host the way the engines do, so a key file
 * that is not served shows up here instead of as a 403 from the engines.
 */
class VerifyCommand extends Command
{
    protected $signature = 'index-now:verify';

    protected $description = 'Check that every host serves the IndexNow key file';

    public function handle(Settings $settings, Sender $sender): int
    {
        $key = $settings->key();

        if ($key === null) {
            $this->components->error('INDEXNOW_KEY is not set.');

            return self::FAILURE;
        }

        if (!Settings::isValidKey($key)) {
            $this->components->error(InvalidConfiguration::invalidKey()->getMessage());

            return self::FAILURE;
        }

        try {
            $hosts = $settings->hosts();
            $scheme = UrlList::scheme($settings->root()) ?: 'https';
        } catch (InvalidConfiguration $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $passed = true;

        foreach ($hosts as $host) {
            $url = (string) $settings->keyLocation($host, $scheme);
            $problem = $this->check($sender, $url, $key);
            $passed = $passed && $problem === null;

            $this->components->twoColumnDetail($url, $problem === null ? '<fg=green;options=bold>OK</>' : "<fg=red;options=bold>{$problem}</>");
        }

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    protected function check(Sender $sender, string $url, string $key): ?string
    {
        try {
            $response = $sender->client()->get($url);
        } catch (ConnectionException) {
            return 'UNREACHABLE';
        }

        return match (true) {
            !$response->successful() => "HTTP {$response->status()}",
            trim($response->body()) !== $key => 'CONTENT DOES NOT MATCH THE KEY',
            default => null,
        };
    }
}
