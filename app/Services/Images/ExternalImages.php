<?php

declare(strict_types=1);

namespace App\Services\Images;

use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;

final class ExternalImages
{
    public function __construct(private readonly ContentImages $images) {}

    /** @return array{image: ?string, warning: ?string} */
    public function get(string $url, int $width, int $height): array
    {
        $key = 'external-image:'.hash('sha256', $url.':'.$width.':'.$height);
        $cached = Cache::get($key);
        $cachedImage = $this->cachedImage($key, $cached);
        if (is_string($cachedImage) && is_array($cached) && is_int($cached['checked_at'] ?? null) && $cached['checked_at'] > time() - 3600) {
            return ['image' => $cachedImage, 'warning' => null];
        }

        try {
            $response = $this->fetch($url, is_array($cached) ? $cached : [], $cachedImage !== null);
            if ($response['not_modified']) {
                throw_unless(is_string($cachedImage) && is_array($cached), RuntimeException::class, 'The external image cache is incomplete.');
                $cached['checked_at'] = time();
                throw_unless(Cache::forever($key, $cached), RuntimeException::class, 'The external image could not be cached.');

                return ['image' => $cachedImage, 'warning' => null];
            }
            $png = $this->images->normalize($response['body'], $width, $height);
            $encoded = base64_encode($png);
            $version = hash('sha256', $png);
            $chunks = str_split($encoded, 1_000_000);
            foreach ($chunks as $index => $chunk) {
                throw_unless(Cache::forever("$key:$version:$index", $chunk), RuntimeException::class, 'The external image could not be cached.');
            }
            throw_unless(Cache::forever($key, [
                'version' => $version,
                'parts' => count($chunks),
                'checked_at' => time(),
                'url_hash' => $response['url_hash'],
                'etag' => $response['etag'],
                'last_modified' => $response['last_modified'],
            ]), RuntimeException::class, 'The external image could not be cached.');
            if (is_array($cached) && is_string($cached['version'] ?? null) && $cached['version'] !== $version && is_int($cached['parts'] ?? null)) {
                for ($index = 0; $index < $cached['parts']; $index++) {
                    Cache::forget("$key:{$cached['version']}:$index");
                }
            }

            return ['image' => $png, 'warning' => null];
        } catch (RuntimeException|HttpClientException $exception) {
            $message = $exception instanceof HttpClientException ? 'The external image could not be fetched.' : $exception->getMessage();
            Log::warning('External image could not be refreshed.', ['reason' => $message]);

            return [
                'image' => $cachedImage,
                'warning' => $message,
            ];
        }
    }

    private function cachedImage(string $key, mixed $cached): ?string
    {
        if (! is_array($cached) || ! is_string($cached['version'] ?? null) || ! is_int($cached['parts'] ?? null) || $cached['parts'] < 1 || $cached['parts'] > 256) {
            return null;
        }
        $encoded = '';
        for ($index = 0; $index < $cached['parts']; $index++) {
            $chunk = Cache::get("$key:{$cached['version']}:$index");
            if (! is_string($chunk)) {
                Log::warning('The cached external image is incomplete.');

                return null;
            }
            $encoded .= $chunk;
        }
        $decoded = base64_decode($encoded, true);
        if ($decoded === false || ! hash_equals($cached['version'], hash('sha256', $decoded))) {
            Log::warning('The cached external image is invalid.');

            return null;
        }

        return $decoded;
    }

    /**
     * @param  array<mixed>  $cached
     * @return array{body: string, not_modified: bool, url_hash: string, etag: string, last_modified: string}
     */
    private function fetch(string $url, array $cached, bool $canRevalidate): array
    {
        throw_unless(extension_loaded('curl'), RuntimeException::class, 'External images require the PHP cURL extension.');
        for ($redirects = 0; $redirects <= 5; $redirects++) {
            $parts = parse_url($url);
            throw_unless(is_array($parts) && isset($parts['scheme'], $parts['host']) && in_array(strtolower($parts['scheme']), ['http', 'https'], true) && ! isset($parts['user']) && ! isset($parts['pass']), RuntimeException::class, 'The image URL must be a public HTTP or HTTPS URL.');
            $host = trim($parts['host'], '[]');
            $port = $parts['port'] ?? (strtolower($parts['scheme']) === 'https' ? 443 : 80);
            throw_unless(filter_var($host, FILTER_VALIDATE_IP) || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME), RuntimeException::class, 'The image URL host is invalid.');
            throw_if($port < 1, RuntimeException::class, 'The image URL port is invalid.');
            $addresses = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : $this->addresses($host);
            throw_if($addresses === [], RuntimeException::class, 'The image host could not be resolved.');
            foreach ($addresses as $address) {
                throw_unless($this->isPublicAddress($address), RuntimeException::class, 'The image URL resolves to a non-public address.');
            }
            $resolveAddress = str_contains($addresses[0], ':') ? '['.$addresses[0].']' : $addresses[0];
            $maxBytes = config()->integer('images.max_bytes');
            $headers = [];
            if ($canRevalidate && ($cached['url_hash'] ?? null) === hash('sha256', $url)) {
                if (is_string($cached['etag'] ?? null) && $cached['etag'] !== '') {
                    $headers['If-None-Match'] = $cached['etag'];
                }
                if (is_string($cached['last_modified'] ?? null) && $cached['last_modified'] !== '') {
                    $headers['If-Modified-Since'] = $cached['last_modified'];
                }
            }
            $response = Http::setHandler(new CurlHandler)->connectTimeout(3)->timeout(10)->withHeaders($headers)->withOptions([
                'allow_redirects' => false,
                'proxy' => '',
                'curl' => [CURLOPT_RESOLVE => ["$host:$port:$resolveAddress"]],
                'progress' => static function (float $total, float $downloaded) use ($maxBytes): void {
                    throw_if($downloaded > $maxBytes || $total > $maxBytes, RuntimeException::class, 'The image exceeds the maximum size.');
                },
            ])->get($url);
            if ($response->status() === 304 && $headers !== []) {
                return ['body' => '', 'not_modified' => true, 'url_hash' => hash('sha256', $url), 'etag' => '', 'last_modified' => ''];
            }
            if ($response->status() >= 300 && $response->status() < 400) {
                $location = $response->header('Location');
                throw_unless($location !== '', RuntimeException::class, 'The image redirect is invalid.');
                try {
                    $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));
                } catch (InvalidArgumentException $exception) {
                    throw new RuntimeException('The image redirect is invalid.', previous: $exception);
                }

                continue;
            }
            throw_unless($response->successful(), RuntimeException::class, 'The image server returned an error.');
            $bytes = $response->body();
            throw_if(strlen($bytes) > $maxBytes, RuntimeException::class, 'The image exceeds the maximum size.');

            return [
                'body' => $bytes,
                'not_modified' => false,
                'url_hash' => hash('sha256', $url),
                'etag' => $this->validatorHeader($response->header('ETag')),
                'last_modified' => $this->validatorHeader($response->header('Last-Modified')),
            ];
        }

        throw new RuntimeException('The image URL has too many redirects.');
    }

    private function validatorHeader(string $value): string
    {
        return strlen($value) <= 1024 && ! str_contains($value, "\r") && ! str_contains($value, "\n") ? $value : '';
    }

    /** @return list<string> */
    private function addresses(string $host): array
    {
        $records = dns_get_record($host, DNS_A | DNS_AAAA);
        if (! is_array($records)) {
            return [];
        }
        $addresses = [];
        foreach ($records as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    private function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        $packed = inet_pton($address);
        if (! is_string($packed)) {
            return false;
        }
        if (strlen($packed) === 16) {
            return (ord($packed[0]) & 0xE0) === 0x20
                && substr($packed, 0, 2) !== "\x20\x02"
                && substr($packed, 0, 4) !== "\x20\x01\x00\x00";
        }

        $first = ord($packed[0]);
        $second = ord($packed[1]);
        $third = ord($packed[2]);

        return $first !== 0
            && $first < 224
            && ! ($first === 100 && $second >= 64 && $second <= 127)
            && ! ($first === 192 && $second === 0 && $third === 0)
            && ! ($first === 192 && $second === 88 && $third === 99)
            && ! ($first === 198 && ($second === 18 || $second === 19));
    }
}
