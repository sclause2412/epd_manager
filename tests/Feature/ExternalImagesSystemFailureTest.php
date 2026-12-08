<?php

declare(strict_types=1);

namespace App\Services\Images;

use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

// Pest does not set the autoloader path that PHPUnit requires for isolated processes.
if (! defined('PHPUNIT_COMPOSER_INSTALL')) {
    define('PHPUNIT_COMPOSER_INSTALL', dirname(__DIR__, 2).'/vendor/autoload.php');
}

final class ExternalImagesSystemFailureTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    public function failed_dns_resolution_prevents_an_external_image_request(): void
    {
        function dns_get_record(string $host, int $type): false
        {
            return false;
        }

        Http::preventStrayRequests();

        $result = resolve(ExternalImages::class)->get('http://image.example.test/image', 80, 60);

        self::assertNull($result['image']);
        self::assertSame('The image host could not be resolved.', $result['warning']);
        Http::assertNothingSent();
    }

    #[Test]
    #[RunInSeparateProcess]
    public function failed_ip_conversion_prevents_an_external_image_request(): void
    {
        function inet_pton(string $address): false
        {
            return false;
        }

        Http::preventStrayRequests();

        $result = resolve(ExternalImages::class)->get('http://8.8.8.8/image', 80, 60);

        self::assertNull($result['image']);
        self::assertSame('The image URL resolves to a non-public address.', $result['warning']);
        Http::assertNothingSent();
    }
}
