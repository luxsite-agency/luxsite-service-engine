<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Entity\ServicePost;
use App\Entity\ServiceSite;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Обкладинка з cover_url (B-023, 22.12.2026): Wikimedia віддає 403 «Please set a user-agent» на запит без User-Agent,
 * тож обкладинки з Commons лишались порожніми. Приймач має качати картинку з власним User-Agent і зберігати її в image_name.
 */
final class StudioCoverFetchTest extends KernelTestCase
{
    private const TOKEN = 'ci-studio-cover-token';

    private string $host;
    private int $siteId = 0;
    /** @var list<string> заголовки запитів до хоста картинки */
    private array $sent = [];

    protected function setUp(): void
    {
        $_SERVER['STUDIO_API_TOKEN'] = $_ENV['STUDIO_API_TOKEN'] = self::TOKEN;
        putenv('STUDIO_API_TOKEN=' . self::TOKEN);
        self::bootKernel();
        $em = $this->em();
        $slug = 'ci-cover-' . bin2hex(random_bytes(3));
        $this->host = $slug . '.example';
        $site = (new ServiceSite())->setSlug($slug)->setName('CI cover')->setApexDomain($this->host);
        $em->persist($site);
        $em->persist((new ServiceCity())->setSite($site)->setHost($this->host)->setSlug('main')->setIsApex(true)->setNameNomUk('Київ'));
        $em->flush();
        $this->siteId = (int) $site->getId();

        // як Wikimedia: без User-Agent — 403 з текстом, з ним — картинка
        $png = self::png();
        self::getContainer()->set('http_client', new MockHttpClient(function (string $method, string $url, array $options) use ($png): MockResponse {
            $headers = $options['headers'] ?? [];
            $this->sent = array_merge($this->sent, $headers);
            $ua = '';
            foreach ($headers as $h) {
                if (stripos($h, 'user-agent:') === 0) {
                    $ua = trim(substr($h, 11));
                }
            }

            return $ua === ''
                ? new MockResponse('Please set a user-agent and respect our robot policy', ['http_code' => 403])
                : new MockResponse($png, ['http_code' => 200, 'response_headers' => ['content-type' => 'image/png']]);
        }));
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        $site = $em->find(ServiceSite::class, $this->siteId);
        if ($site !== null) {
            foreach ($em->getRepository(ServicePost::class)->findBy(['site' => $site]) as $p) {
                $em->remove($p);
            }
            $em->remove($site);
            $em->flush();
        }
        unset($_SERVER['STUDIO_API_TOKEN'], $_ENV['STUDIO_API_TOKEN']);
        putenv('STUDIO_API_TOKEN');
        parent::tearDown();
    }

    public function testCoverIsFetchedWithUserAgent(): void
    {
        // IP-літерал: тест не ходить у DNS
        $url = 'https://93.184.215.14/commons/Ci_cover.jpg';
        $body = (string) json_encode(['lang' => 'uk', 'group_id' => '00000000-0000-4000-8000-0000000000c1', 'title' => 'Обкладинка',
            'slug' => 'ci-cover', 'body_html' => '<p>Текст.</p>', 'cover_url' => $url, 'cover_alt' => 'Опис']);
        $kernel = static::$kernel ?? self::fail('kernel');
        $request = Request::create('https://' . $this->host . '/api/studio/articles/c1', 'PUT', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN, 'CONTENT_TYPE' => 'application/json'], $body);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        self::assertNotEmpty(preg_grep('~^user-agent:\s*\S~i', $this->sent), 'запит картинки без User-Agent: ' . implode(' | ', $this->sent));
        $this->em()->clear();
        $site = $this->em()->find(ServiceSite::class, $this->siteId);
        $post = $this->em()->getRepository(ServicePost::class)->findOneBy(['site' => $site, 'slugUk' => 'ci-cover']) ?? self::fail('стаття');
        $name = (string) $post->getImageName();
        self::assertStringStartsWith('studio-', $name, 'обкладинку не збережено');
        $file = self::getContainer()->getParameter('kernel.project_dir') . '/public/media/service_post/' . $name;
        self::assertFileExists($file);
        @unlink($file);
    }

    private static function png(): string
    {
        $im = imagecreatetruecolor(120, 80);
        for ($x = 0; $x < 120; ++$x) {
            for ($y = 0; $y < 80; ++$y) {
                imagesetpixel($im, $x, $y, (int) imagecolorallocate($im, ($x * 7) % 256, ($y * 11) % 256, ($x * $y) % 256));
            }
        }
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        return $em;
    }
}
