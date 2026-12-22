<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\AdminApi\ImageFetcher;
use App\Tests\Support\HostResolverStub;
use App\Tests\Support\ImageFetchMock;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Wikimedia (upload.wikimedia.org) з 12.2026 віддає 403 «Please set a user-agent» на запит без User-Agent, тож фото
 * за URL з Commons не завантажувались (B-023). ImageFetcher має слати свій User-Agent на кожен запит, і після редиректу теж.
 */
final class ImageFetcherUserAgentTest extends TestCase
{
    /** @var list<string> User-Agent кожного запиту ('' — не передано) */
    private array $agents = [];

    public function testSendsUserAgentAndDownloads(): void
    {
        $path = $this->fetcher()->fetch('https://upload.wikimedia.example/commons/pic.png', 5_000_000);
        try {
            self::assertNotFalse(@getimagesize($path), 'завантажено не картинку');
            self::assertCount(1, $this->agents);
            self::assertMatchesRegularExpression('~^LuxSite\S*/\d~', $this->agents[0]);
        } finally {
            @unlink($path);
        }
    }

    public function testUserAgentOnEveryRedirectHop(): void
    {
        $path = $this->fetcher()->fetch('https://upload.wikimedia.example/commons/redir', 5_000_000);
        @unlink($path);
        self::assertCount(2, $this->agents);
        self::assertNotContains('', $this->agents, 'запит після редиректу без User-Agent');
    }

    private function fetcher(): ImageFetcher
    {
        $mock = new ImageFetchMock();
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($mock): MockResponse {
            $ua = '';
            foreach ($options['headers'] ?? [] as $h) {
                if (stripos($h, 'user-agent:') === 0) {
                    $ua = trim(substr($h, 11));
                }
            }
            $this->agents[] = $ua;

            // як Wikimedia: без User-Agent — 403 з текстом політики
            return $ua === ''
                ? new MockResponse('Please set a user-agent and respect our robot policy', ['http_code' => 403])
                : $mock($method, $url, $options);
        });

        return new ImageFetcher($http, new HostResolverStub());
    }
}
