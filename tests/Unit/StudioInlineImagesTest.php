<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\AdminApi\ImageFetcher;
use App\ServiceSite\Studio\StudioInlineImages;
use App\Tests\Support\HostResolverStub;
use App\Tests\Support\ImageFetchMock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/**
 * StudioInlineImages без БД: куди йде запит по картинку (редиректи, приватні адреси, порт), скільки читається й що
 * лишається в розмітці. Редирект на внутрішню адресу і тіло без Content-Length — справжній HttpClient проти локального
 * `php -S`; решта — MockHttpClient. DNS: private.* → 10.0.0.5, будь-що інше → публічна TEST-NET-3.
 */
final class StudioInlineImagesTest extends TestCase
{
    private string $dir;
    /** @var list<string> */
    private array $calls = [];
    /** @var list<resource> */
    private array $procs = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/studio-img-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach ($this->procs as $p) {
            proc_terminate($p);
            proc_close($p);
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($this->dir);
    }

    public function testRedirectToLoopbackNeverReachesInternalService(): void
    {
        $png = $this->dir . '/x.png';
        file_put_contents($png, ImageFetchMock::png(8, 8));
        $log = $this->dir . '/internal.log';
        $inner = $this->serve('<?php file_put_contents(' . var_export($log, true) . ', $_SERVER["REQUEST_URI"]); header("Content-Type: image/png"); readfile(' . var_export($png, true) . ');');
        $outer = $this->serve('<?php header("Location: ' . $inner . '/internal-secret.png", true, 302);');

        $out = $this->service($this->viaLocal($outer))->localize('<p>t</p><img src="https://lingualcloud.com/r.png">', []);

        self::assertFileDoesNotExist($log, 'внутрішній сервіс отримав запит');
        self::assertSame('<p>t</p>', $out);
        self::assertSame([], $this->saved());
    }

    #[DataProvider('forbiddenRedirects')]
    public function testForbiddenRedirectTargetIsNotRequested(string $location): void
    {
        $out = $this->service($this->redirecting($location))->localize('<p>t</p><img src="https://lingualcloud.com/start.png">', []);

        self::assertSame(['https://lingualcloud.com/start.png'], $this->calls);
        self::assertSame('<p>t</p>', $out);
        self::assertSame([], $this->saved());
    }

    public static function forbiddenRedirects(): iterable
    {
        yield 'loopback' => ['https://127.0.0.1/a.png'];
        yield 'loopback v6' => ['https://[::1]/a.png'];
        yield 'metadata' => ['http://169.254.169.254/a.png'];
        yield 'чужий хост' => ['https://cdn.example/a.png'];
        yield 'чужий хост без схеми' => ['//cdn.example/a.png'];
        yield 'студія по http' => ['http://lingualcloud.com/a.png'];
        yield 'студія, інший порт' => ['https://lingualcloud.com:8443/a.png'];
        yield 'піддомен студії з приватною адресою' => ['https://private.lingualcloud.com/a.png'];
    }

    public function testRedirectBetweenStudioHostsIsFollowed(): void
    {
        // панель переїхала: старий хост (STUDIO_HOSTS) віддає 301 на новий
        $old = 'https://panel.example/a.png';
        $out = $this->service($this->redirecting('https://lingualcloud.com/a.png'), 'panel.example')->localize('<img src="' . $old . '">', []);

        self::assertSame([$old, 'https://lingualcloud.com/a.png'], $this->calls);
        $name = 'studio-' . substr(sha1($old), 0, 16) . '.png';
        self::assertSame('<img src="/media/service_post/' . $name . '">', $out);
        self::assertSame([$name], $this->saved());
        self::assertSame(0o044, fileperms($this->dir . '/public/media/service_post/' . $name) & 0o044, 'файл читає вебсервер');
    }

    public function testStudioHostResolvingToPrivateAddressIsNotRequested(): void
    {
        $out = $this->service()->localize('<p>t</p><img src="https://private.lingualcloud.com/a.png">', []);

        self::assertSame([], $this->calls);
        self::assertSame('<p>t</p>', $out);
        self::assertSame([], $this->saved());
    }

    public function testBodyWithoutContentLengthIsCutAtLimit(): void
    {
        $sent = $this->dir . '/sent';
        // перші байти — справжній PNG: відмова саме через розмір
        $png = $this->dir . '/x.png';
        file_put_contents($png, ImageFetchMock::png(8, 8));
        $base = $this->serve('<?php while (ob_get_level()) ob_end_clean(); readfile(' . var_export($png, true) . '); $b = str_repeat("x", 1000000);'
            . ' for ($i = 1; $i <= 60; $i++) { echo $b; flush(); file_put_contents(' . var_export($sent, true) . ', (string) $i); }');

        $out = $this->service($this->viaLocal($base))->localize('<p>t</p><img src="https://lingualcloud.com/big.png">', []);

        usleep(300_000);
        self::assertLessThan(30, (int) file_get_contents($sent), 'МБ віддано при ліміті 15');
        self::assertSame('<p>t</p>', $out);
        self::assertSame([], $this->saved());
    }

    public function testOddPortIsNotRequested(): void
    {
        $s = $this->service();
        self::assertSame('', $s->localize('<img src="https://lingualcloud.com:22/a.png">', []));
        self::assertSame([], $this->calls);
        self::assertStringContainsString('/media/service_post/studio-', $s->localize('<img src="https://lingualcloud.com:443/a.png">', []));
    }

    /** Записи хоста, які браузер зводить до справжнього: картинка — свій файл, посилання — 422. */
    #[DataProvider('hostForms')]
    public function testEncodedStudioHostIsRecognised(string $host): void
    {
        $s = $this->service();
        $out = $s->localize('<img src="https://' . $host . '/a.png">', []);

        self::assertSame(['https://lingualcloud.com/a.png'], $this->calls);
        self::assertStringStartsWith('<img src="/media/service_post/studio-', $out);
        self::assertNotNull($s->studioUrlIn('<a href="https://' . $host . '/admin">x</a>', []));
    }

    public static function hostForms(): iterable
    {
        yield 'відсотковий запис' => ['lingualcloud%2Ecom'];
        yield 'повноширинна літера' => ["\u{FF4C}ingualcloud.com"];
        yield 'ідеографічна крапка' => ["lingualcloud\u{3002}com"];
        yield 'сутність' => ['lingualcloud&#46;com'];
        yield 'регістр і крапка в кінці' => ['LingualCloud.COM.'];
    }

    public function testForeignSrcsetCandidateKeepsCommaAndQuery(): void
    {
        $cdn = 'https://cdn.example/w_100,h_50/a.png?x=1&amp;y=2';
        $out = $this->service()->localize('<img src="/x.png" srcset="' . $cdn . ' 1x, https://lingualcloud.com/b.png 2x">', []);

        self::assertStringContainsString('srcset="' . $cdn . ' 1x, /media/service_post/studio-', $out);
        self::assertStringEndsWith('.png 2x">', $out);
    }

    public function testStudioSrcsetUrlWithCommaIsRequestedWhole(): void
    {
        $this->service()->localize('<img src="/x.png" srcset="https://lingualcloud.com/w_1,h_2/b.png 1x,https://lingualcloud.com/c.png 2x, https://lingualcloud.com/d.png">', []);

        self::assertSame(['https://lingualcloud.com/w_1,h_2/b.png', 'https://lingualcloud.com/c.png', 'https://lingualcloud.com/d.png'], $this->calls);
    }

    public function testFailedSourceDropsOutAndImgStays(): void
    {
        $s = $this->service();
        $out = $s->localize('<figure><picture><source srcset="https://lingualcloud.com/missing.webp"><img src="https://lingualcloud.com/ok.png" alt="a"></picture><figcaption>c</figcaption></figure>', []);
        self::assertMatchesRegularExpression('~^<figure><picture><img src="/media/service_post/studio-[0-9a-f]{16}\.png" alt="a"></picture><figcaption>c</figcaption></figure>$~', $out);

        // навпаки: без <img> блок не показується — зникає цілком
        self::assertSame('', $s->localize('<picture><source srcset="https://lingualcloud.com/ok.png"><img src="https://lingualcloud.com/missing.png"></picture>', []));
    }

    public function testGreaterThanSignInAltDoesNotHideSrc(): void
    {
        $out = $this->service()->localize('<img alt="a > b" src="https://lingualcloud.com/ok.png"><p>"x" > y</p>', []);

        self::assertMatchesRegularExpression('~^<img alt="a > b" src="/media/service_post/studio-[0-9a-f]{16}\.png"><p>"x" > y</p>$~', $out);
    }

    public function testUnbalancedQuoteInTagStillFindsSrc(): void
    {
        $out = $this->service()->localize('<img alt=it\'s src="https://lingualcloud.com/ok.png"><p>it\'s</p>', []);

        self::assertMatchesRegularExpression('~^<img alt=it\'s src="/media/service_post/studio-[0-9a-f]{16}\.png"><p>it\'s</p>$~', $out);
    }

    private function service(?HttpClientInterface $http = null, string $siteHosts = ''): StudioInlineImages
    {
        $http ??= new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->calls[] = $url;

            return str_contains($url, 'missing') ? new MockResponse('', ['http_code' => 404]) : new MockResponse(ImageFetchMock::png(8, 8));
        });

        return new StudioInlineImages(new ImageFetcher($http, new HostResolverStub()), $this->dir, ['lingualcloud.com', '*.lingualcloud.com'], $siteHosts);
    }

    /** Перший запит — 302 на $location, далі — картинка */
    private function redirecting(string $location): MockHttpClient
    {
        return new MockHttpClient(function (string $method, string $url) use ($location): MockResponse {
            $this->calls[] = $url;

            return \count($this->calls) === 1
                ? new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => $location]])
                : new MockResponse(ImageFetchMock::png(8, 8));
        });
    }

    /** @return list<string> */
    private function saved(): array
    {
        $dir = $this->dir . '/public/media/service_post';

        return is_dir($dir) ? array_values(array_diff(scandir($dir) ?: [], ['.', '..'])) : [];
    }

    private function serve(string $php): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $addr = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $file = $this->dir . '/router-' . \count($this->procs) . '.php';
        file_put_contents($file, $php);
        $proc = proc_open([\PHP_BINARY, '-d', 'output_buffering=0', '-S', $addr, $file], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($proc);
        $this->procs[] = $proc;
        for ($i = 0; $i < 100; ++$i) {
            if ($c = @stream_socket_client('tcp://' . $addr, $errno, $error, 1)) {
                fclose($c);

                return 'http://' . $addr;
            }
            usleep(50_000);
        }
        self::fail('локальний сервер не піднявся: ' . $addr);
    }

    /** Справжній HttpClient; лише https://lingualcloud.com веде на локальний сервер */
    private function viaLocal(string $base): HttpClientInterface
    {
        return new class($base, HttpClient::create()) implements HttpClientInterface {
            public function __construct(private readonly string $base, private readonly HttpClientInterface $client)
            {
            }

            public function request(string $method, string $url, array $options = []): ResponseInterface
            {
                return $this->client->request($method, str_replace('https://lingualcloud.com', $this->base, $url), $options);
            }

            public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
            {
                return $this->client->stream($responses, $timeout);
            }

            public function withOptions(array $options): static
            {
                return $this;
            }
        };
    }
}
