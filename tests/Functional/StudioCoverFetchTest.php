<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AdminApi\AdminApiTokens;
use App\AdminApi\ApiScope;
use App\Entity\ServiceCity;
use App\Entity\ServicePost;
use App\Entity\ServiceSite;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Обкладинка з cover_url (22.12.2026): Wikimedia віддає 403 «Please set a user-agent» на запит без User-Agent, тож усі
 * обкладинки stoptb лишились порожніми. Приймач має качати картинку з власним User-Agent і зберігати її в image_name.
 */
final class StudioCoverFetchTest extends HttpKernelTestCase
{
    private const SLUG = 'ci-studiocover';

    private string $admin;
    private string $email;
    private int $siteId = 0;
    /** @var array<string, string> */
    private array $auth = [];
    /** @var list<string> заголовки запитів до хоста картинки */
    private array $sent = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->admin = (string) ($_SERVER['ADMIN_HOST'] ?? getenv('ADMIN_HOST') ?: 'admin.ci.local');
        $em = $this->em();
        $em->getConnection()->executeStatement('DELETE FROM service_site WHERE slug = ?', [self::SLUG]);
        $suffix = bin2hex(random_bytes(3));
        $host = self::SLUG . '-' . $suffix . '.example';
        $site = (new ServiceSite())->setSlug(self::SLUG)->setName('CI cover')->setApexDomain($host)->setMode(ServiceSite::MODE_CONTENT);
        $em->persist($site);
        $em->persist((new ServiceCity())->setSite($site)->setHost($host)->setSlug('main')->setIsApex(true)->setNameNomUk('Київ'));
        $this->email = 'ci-studiocover-' . $suffix . '@example.com';
        $user = (new User())->setEmail($this->email)->setRoles(['ROLE_MODERATOR'])->setPassword('x')->setSites([self::SLUG]);
        $em->persist($user);
        $em->flush();
        $this->siteId = (int) $site->getId();

        /** @var AdminApiTokens $tokens */
        $tokens = self::getContainer()->get(AdminApiTokens::class);
        $issued = $tokens->issue($user, 'студія', [ApiScope::StudioWrite], 7, $user, [self::SLUG]);
        $this->auth = ['HTTP_AUTHORIZATION' => 'Bearer ' . $issued->plain, 'CONTENT_TYPE' => 'application/json'];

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
        $conn = $this->em()->getConnection();
        $conn->executeStatement('DELETE t FROM admin_api_token t JOIN `user` u ON u.id = t.user_id WHERE u.email = ?', [$this->email]);
        $conn->executeStatement('DELETE FROM `user` WHERE email = ?', [$this->email]);
        $conn->executeStatement('DELETE FROM service_site WHERE id = ?', [$this->siteId]);
        parent::tearDown();
    }

    public function testCoverIsFetchedWithUserAgent(): void
    {
        // IP-літерал: NoPrivateNetworkHttpClient не ходить у DNS (тест працює й офлайн)
        $url = 'https://93.184.215.14/commons/Ci_cover.jpg';
        $body = (string) json_encode(['lang' => 'uk', 'group_id' => '00000000-0000-4000-8000-0000000000c1', 'title' => 'Обкладинка',
            'slug' => 'ci-cover', 'body_html' => '<p>Текст.</p>', 'cover_url' => $url, 'cover_alt' => 'Опис']);
        $kernel = static::$kernel ?? self::fail('kernel');
        $request = \Symfony\Component\HttpFoundation\Request::create('https://' . $this->admin . '/api/studio/' . self::SLUG . '/articles/c1', 'PUT', [], [], [], $this->auth, $body);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getContent());

        self::assertNotEmpty(preg_grep('~^user-agent:\s*\S~i', $this->sent), 'запит картинки без User-Agent: ' . implode(' | ', $this->sent));
        $this->em()->clear();
        $post = $this->em()->getRepository(ServicePost::class)->findOneBy(['site' => $this->siteId, 'slugUk' => 'ci-cover']) ?? self::fail('стаття');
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
