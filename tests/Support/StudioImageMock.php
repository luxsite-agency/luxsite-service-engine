<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * «Інтернет» приймача статей content-studio (app.studio_http_client у when@test): картинки в тексті статті за ім'ям
 * файлу. Кожен запит лічиться в $calls — тести перевіряють, що повторна публікація не качає файл удруге, а чужі хости
 * й власний хост сайту не чіпаються взагалі.
 */
final class StudioImageMock
{
    /** @var list<string> */
    public static array $calls = [];

    /** @param array<string, mixed> $options */
    public function __invoke(string $method, string $url, array $options = []): MockResponse
    {
        self::$calls[] = $url;
        $file = basename((string) parse_url($url, \PHP_URL_PATH));

        return match (true) {
            // редирект лише з query (Location: ?v=2): шлях і ім'я файлу лишаються, міняється тільки query
            str_starts_with($file, 'qredir') && str_contains($url, '?v=2') => new MockResponse(self::webp(120, 80), ['response_headers' => ['content-type' => 'image/webp']]),
            str_starts_with($file, 'qredir') => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => '?v=2']]),
            // справжній WebP, як віддає панель
            str_starts_with($file, 'a.') || str_starts_with($file, 'w') => new MockResponse(self::webp(120, 80), ['response_headers' => ['content-type' => 'image/webp']]),
            // PNG під іменем .jpg: розширення збереженого файлу — за вмістом, не за адресою
            str_starts_with($file, 'p') => new MockResponse(ImageFetchMock::png(64, 48), ['response_headers' => ['content-type' => 'image/jpeg']]),
            // панель переїхала (301 на інший хост студії) і редирект на внутрішню адресу
            str_starts_with($file, 'moved') => new MockResponse('', ['http_code' => 301, 'response_headers' => ['location' => 'https://lingualcloud.com/a.webp']]),
            str_starts_with($file, 'inner') => new MockResponse('', ['http_code' => 302, 'response_headers' => ['location' => 'http://127.0.0.1/a.webp']]),
            str_starts_with($file, 'html') => new MockResponse('<html>not an image</html>', ['response_headers' => ['content-type' => 'image/jpeg']]),
            // справжній PNG і 16 МБ хвоста потоком без Content-Length: без ліміту 15 МБ це збереглося б як картинка
            str_starts_with($file, 'big') => new MockResponse((static function (): \Generator {
                yield ImageFetchMock::png(64, 48);
                for ($i = 0; $i < 16; ++$i) {
                    yield str_repeat("\0", 1_000_000);
                }
            })(), ['response_headers' => ['content-type' => 'image/png']]),
            // обрізаний PNG: заголовок цілий (getimagesize бачить 64×48), пікселі не декодуються
            str_starts_with($file, 'broken') => new MockResponse(substr(ImageFetchMock::png(64, 48), 0, 40), ['response_headers' => ['content-type' => 'image/png']]),
            default => new MockResponse('nope', ['http_code' => 404]),
        };
    }

    /** @return list<string> */
    public static function callsTo(string $needle): array
    {
        return array_values(array_filter(self::$calls, static fn (string $u): bool => str_contains($u, $needle)));
    }

    public static function webp(int $w, int $h): string
    {
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, (int) imagecolorallocate($im, 40, 160, 90));
        ob_start();
        imagewebp($im);

        return (string) ob_get_clean();
    }
}
