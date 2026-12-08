<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Entity\ServicePost;
use App\Entity\ServiceSite;
use App\Tests\Support\StudioImageMock;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Приймач content-studio (PUT /api/studio/articles/{id}): картинки в тексті статті з адресою панелі (lingualcloud.com
 * типово; хост панелі сайту — STUDIO_HOSTS) качаються в public/media/service_post сайту, src переписується на свою
 * адресу; не скачалось — картинка зникає разом із <figure> і підписом. Адреса студії, що лишилась у тексті (посилання
 * теж), — 422 без запису. Чужі хости (фотостоки), не задані хости зони агенції й власний хост сайту не чіпаються.
 * Мережа — StudioImageMock.
 */
final class StudioInlineImagesTest extends HttpKernelTestCase
{
    private const TOKEN = 'ci-studio-token-inline';
    /** хост панелі, який сайт задає сам (STUDIO_HOSTS); у рушії типово його нема */
    private const PANEL = 'panel.luxsite.agency';

    private string $slug;
    private string $mediaDir;
    /** @var list<int> */
    private array $siteIds = [];
    /** @var list<string> файли в media/service_post, які прибрати після тесту */
    private array $files = [];

    protected function setUp(): void
    {
        $this->slug = 'ci-sti-' . bin2hex(random_bytes(3));
        $_SERVER['STUDIO_API_TOKEN'] = $_ENV['STUDIO_API_TOKEN'] = self::TOKEN;
        putenv('STUDIO_API_TOKEN=' . self::TOKEN);
        self::studioHosts(self::PANEL);
        self::bootKernel();
        $this->mediaDir = static::getContainer()->getParameter('kernel.project_dir') . '/public/media/service_post';
        StudioImageMock::$calls = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $name) {
            @unlink($this->mediaDir . '/' . $name);
        }
        $this->files = [];
        $em = $this->em();
        $em->clear();
        foreach ($this->siteIds as $id) {
            $site = $em->find(ServiceSite::class, $id);
            if ($site !== null) {
                foreach ($em->getRepository(ServicePost::class)->findBy(['site' => $site]) as $p) {
                    $em->remove($p);
                }
                $em->flush();
                $em->remove($site);
            }
        }
        $em->flush();
        unset($_SERVER['STUDIO_API_TOKEN'], $_ENV['STUDIO_API_TOKEN']);
        putenv('STUDIO_API_TOKEN');
        self::studioHosts(null);
        parent::tearDown();
        $this->siteIds = [];
    }

    public function testAgencyZoneHostWithoutSettingIsNotStudio(): void
    {
        // сайт не задав хост панелі: адреси зони агенції (стенди, сайт агенції) — звичайні зовнішні, не студія
        self::ensureKernelShutdown();
        self::studioHosts(null);
        self::bootKernel();
        $host = $this->site($this->slug . '.example');
        $img = '<figure><img src="https://' . self::PANEL . '/uploads/inline/' . $this->slug . '/a.webp" alt="x"><figcaption>Підпис</figcaption></figure>';

        $r = $this->put($host, 'ext-9', $this->payload('<p>Текст.</p>' . $img, 'Стаття', ['meta_desc' => 'Приклад на https://demo.luxsite.agency/blog/']));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), 'не 422: ' . $r->getContent());

        $post = $this->post($host);
        self::assertStringContainsString($img, (string) $post->getDescUk(), 'картинка не чіпається');
        self::assertSame('Приклад на https://demo.luxsite.agency/blog/', $post->getMetaDescUk());
        self::assertSame([], StudioImageMock::$calls, 'за нею не ходили');
    }

    public function testStudioFigureImageIsDownloadedAndSrcRewritten(): void
    {
        $host = $this->site($this->slug . '.example');
        $url = 'https://lingualcloud.com/uploads/inline/' . $this->slug . '/a.webp';
        $body = '<p>Вступ.</p><figure class="article-image"><img src="' . $url . '" alt="Котел" width="1200" height="800" loading="lazy">'
            . '<figcaption style="font-size:.85em">Котел у підвалі. Фото: Автор, Unsplash</figcaption></figure><p>Далі текст.</p>';

        $r = $this->put($host, 'ext-1', $this->payload($body));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());

        $desc = (string) $this->post($host)->getDescUk();
        self::assertStringNotContainsString('lingualcloud.com', $desc);
        $name = 'studio-' . substr(sha1($url), 0, 16) . '.webp';
        $this->mark($name);
        self::assertStringContainsString('<img src="/media/service_post/' . $name . '"', $desc, 'src — на медіа сайту, розширення за вмістом');
        self::assertFileExists($this->mediaDir . '/' . $name);
        self::assertSame(IMAGETYPE_WEBP, getimagesize($this->mediaDir . '/' . $name)[2] ?? null, 'на диску — та сама картинка');
        self::assertStringContainsString('<figcaption style="font-size:.85em">Котел у підвалі. Фото: Автор, Unsplash</figcaption>', $desc, 'підпис на місці');
        self::assertStringContainsString('alt="Котел"', $desc, 'решта атрибутів на місці');
        self::assertStringContainsString('<p>Далі текст.</p>', $desc);
        self::assertCount(1, StudioImageMock::callsTo($url));
    }

    public function testConfiguredPanelHostImageAndSrcsetVariantsAreDownloaded(): void
    {
        // хост панелі заданий сайтом (STUDIO_HOSTS у setUp) — студія, як і lingualcloud.com
        $host = $this->site($this->slug . '.example');
        $a = 'https://' . self::PANEL . '/uploads/inline/' . $this->slug . '/w1.webp';
        $b = 'https://' . self::PANEL . '/uploads/inline/' . $this->slug . '/p2.jpg';
        $body = '<p>Текст.</p><figure><img src="' . $a . '" srcset="' . $a . ' 1x, ' . $b . ' 2x" alt="x"><figcaption>Підпис</figcaption></figure>';

        $r = $this->put($host, 'ext-2', $this->payload($body));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());

        $desc = (string) $this->post($host)->getDescUk();
        self::assertStringNotContainsString('luxsite.agency', $desc);
        $na = 'studio-' . substr(sha1($a), 0, 16) . '.webp';
        $nb = 'studio-' . substr(sha1($b), 0, 16) . '.png';
        $this->mark($na, $nb);
        self::assertStringContainsString('src="/media/service_post/' . $na . '"', $desc);
        self::assertStringContainsString('srcset="/media/service_post/' . $na . ' 1x, /media/service_post/' . $nb . ' 2x"', $desc, 'кожен варіант srcset — свій файл');
        self::assertFileExists($this->mediaDir . '/' . $na);
        self::assertFileExists($this->mediaDir . '/' . $nb);
        self::assertSame(IMAGETYPE_PNG, getimagesize($this->mediaDir . '/' . $nb)[2] ?? null, 'PNG під адресою .jpg збережено як .png');
        self::assertCount(1, StudioImageMock::callsTo($a), 'та сама адреса в src і srcset качається один раз');
    }

    public function testFailedDownloadRemovesFigureWithCaption(): void
    {
        $host = $this->site($this->slug . '.example');
        $missing = 'https://lingualcloud.com/uploads/inline/' . $this->slug . '/missing.webp';
        $notImage = 'https://www.lingualcloud.com/uploads/inline/' . $this->slug . '/html.jpg';
        $body = '<p>Перший абзац.</p>' . "\n"
            . '<figure class="article-image"><img src="' . $missing . '" alt="a"><figcaption>Підпис, що має зникнути</figcaption></figure>' . "\n"
            . '<h2>Розділ</h2>' . "\n"
            . '<p><img src="' . $notImage . '" alt="b"></p>' . "\n"
            . '<p>Останній абзац з <img src="' . $notImage . '" alt="c"> картинкою в рядку.</p>';

        $r = $this->put($host, 'ext-3', $this->payload($body));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), 'нескачана картинка — не помилка публікації: ' . $r->getContent());

        $desc = (string) $this->post($host)->getDescUk();
        self::assertStringNotContainsString('lingualcloud.com', $desc);
        self::assertStringNotContainsString('<figure', $desc, '<figure> прибрано цілком');
        self::assertStringNotContainsString('Підпис, що має зникнути', $desc, 'разом із підписом');
        self::assertStringNotContainsString('<img', $desc);
        self::assertStringNotContainsString('<p></p>', $desc, 'абзац, де була лише картинка, не лишився порожнім');
        self::assertStringContainsString('<p>Перший абзац.</p>', $desc);
        self::assertStringContainsString('<h2>Розділ</h2>', $desc);
        self::assertStringContainsString('<p>Останній абзац з  картинкою в рядку.</p>', $desc, 'абзац з текстом лишився');
        self::assertCount(1, StudioImageMock::callsTo($missing));
        self::assertSame([], glob($this->mediaDir . '/studio-' . substr(sha1($missing), 0, 16) . '.*'), 'нічого не збережено');
        self::assertSame([], glob($this->mediaDir . '/studio-' . substr(sha1($notImage), 0, 16) . '.*'), 'HTML замість картинки не збережено');
    }

    public function testRedirectIsFollowedOnlyToStudioHost(): void
    {
        $host = $this->site($this->slug . '.example');
        $moved = 'https://' . self::PANEL . '/uploads/inline/' . $this->slug . '/moved.webp';
        $inner = 'https://lingualcloud.com/uploads/inline/' . $this->slug . '/inner.webp';
        $name = 'studio-' . substr(sha1($moved), 0, 16) . '.webp';
        $this->mark($name);
        $body = '<p>Текст.</p><figure><img src="' . $moved . '" alt="x"></figure><figure><img src="' . $inner . '" alt="y"><figcaption>Зникне</figcaption></figure>';

        $r = $this->put($host, 'ext-10', $this->payload($body));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());

        self::assertSame('<p>Текст.</p><figure><img src="/media/service_post/' . $name . '" alt="x"></figure>', $this->post($host)->getDescUk());
        self::assertFileExists($this->mediaDir . '/' . $name);
        self::assertSame([$moved, 'https://lingualcloud.com/a.webp', $inner], StudioImageMock::$calls, 'на 127.0.0.1 запиту не було');
        self::assertSame([], glob($this->mediaDir . '/studio-' . substr(sha1($inner), 0, 16) . '.*'));
    }

    public function testRepublishDoesNotDownloadAgain(): void
    {
        $host = $this->site($this->slug . '.example');
        $url = 'https://lingualcloud.com/uploads/inline/' . $this->slug . '/a.webp';
        $body = '<p>Текст.</p><figure><img src="' . $url . '" alt="x"><figcaption>Підпис</figcaption></figure>';
        $name = 'studio-' . substr(sha1($url), 0, 16) . '.webp';
        $this->mark($name);

        self::assertSame(Response::HTTP_CREATED, $this->put($host, 'ext-4', $this->payload($body))->getStatusCode());
        $mtime = filemtime($this->mediaDir . '/' . $name);
        $r = $this->put($host, 'ext-4', $this->payload($body, 'Оновлений заголовок'));
        self::assertSame(Response::HTTP_OK, $r->getStatusCode(), (string) $r->getContent());

        self::assertCount(1, StudioImageMock::callsTo($url), 'за картинкою вдруге не ходили');
        self::assertSame($mtime, filemtime($this->mediaDir . '/' . $name), 'файл не перезаписано');
        $post = $this->post($host);
        self::assertSame('Оновлений заголовок', $post->getTitleUk());
        self::assertStringContainsString('src="/media/service_post/' . $name . '"', (string) $post->getDescUk());
    }

    public function testStudioLinkInTextIs422AndPostUnchanged(): void
    {
        $host = $this->site($this->slug . '.example');
        self::assertSame(Response::HTTP_CREATED, $this->put($host, 'ext-5', $this->payload('<p>Початковий текст.</p>', 'Початковий заголовок'))->getStatusCode());

        $r = $this->put($host, 'ext-5', $this->payload('<p>Див. <a href="https://lingualcloud.com/admin/articles/77">чернетку</a>.</p>', 'Новий заголовок'));
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $r->getStatusCode(), (string) $r->getContent());
        $fields = json_decode((string) $r->getContent(), true)['fields'] ?? [];
        self::assertArrayHasKey('body_html', $fields, 'відповідь називає поле з адресою студії');
        self::assertStringContainsString('lingualcloud.com', (string) $fields['body_html']);

        $post = $this->post($host);
        self::assertSame('Початковий заголовок', $post->getTitleUk(), 'пост не змінився');
        self::assertSame('<p>Початковий текст.</p>', $post->getDescUk());

        // інші поля теж стережені (тут — хост панелі, заданий STUDIO_HOSTS); нова стаття з адресою студії не створюється
        $r = $this->put($host, 'ext-6', $this->payload('<p>Чистий текст.</p>', 'Інша', ['meta_desc' => 'Деталі на https://' . self::PANEL . '/a/1', 'slug' => 'other-' . $this->slug]));
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $r->getStatusCode(), (string) $r->getContent());
        self::assertArrayHasKey('meta_desc', json_decode((string) $r->getContent(), true)['fields'] ?? []);
        self::assertCount(1, $this->em()->getRepository(ServicePost::class)->findBy(['site' => $this->siteIds[0]]), 'другий пост не створено');
    }

    public function testForeignHostImageIsNotTouched(): void
    {
        $host = $this->site($this->slug . '.example');
        $img = '<figure><img src="https://images.unsplash.com/photo-1?w=1200&amp;q=80" alt="x"><figcaption>Фото: Unsplash</figcaption></figure>';

        self::assertSame(Response::HTTP_CREATED, $this->put($host, 'ext-7', $this->payload('<p>Текст.</p>' . $img))->getStatusCode());

        self::assertStringContainsString($img, (string) $this->post($host)->getDescUk(), 'чужа картинка як була');
        self::assertSame([], StudioImageMock::$calls, 'за нею не ходили');
    }

    public function testStandOnLuxsiteAgencyKeepsOwnHostImage(): void
    {
        $host = $this->site($this->slug . '.luxsite.agency');
        $img = '<figure><img src="https://' . $host . '/media/service_post/own.jpg" alt="x"><figcaption>Своє фото</figcaption></figure>';

        $r = $this->put($host, 'ext-8', $this->payload('<p>Текст про <a href="https://' . $host . '/blog/">блог</a>.</p>' . $img));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());

        self::assertStringContainsString($img, (string) $this->post($host)->getDescUk(), 'картинка з власного хоста стенда не чіпається');
        self::assertSame([], StudioImageMock::$calls);
    }

    /*
     * Обкладинка (cover_url) — той самий захищений шлях, що й картинки в тексті: https, порт 443, хост студії на кожному
     * хопі, без приватних адрес, до 15 МБ. Ім'я файлу як і раніше — studio-<sha1 адреси>.jpg, тож обкладинки, вже
     * збережені на сайтах, повторна публікація не перекачує. Не скачалось — стаття однаково приймається, без обкладинки.
     */

    public function testStudioCoverIsDownloadedOnceUnderLegacyName(): void
    {
        $host = $this->site($this->slug . '.example');
        $cover = 'https://lingualcloud.com/uploads/covers/' . $this->slug . '/a.webp';
        $name = 'studio-' . substr(sha1($cover), 0, 16) . '.jpg';
        $this->mark($name);

        $r = $this->put($host, 'ext-c1', $this->payload('<p>Текст.</p>', 'Стаття', ['cover_url' => $cover]));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());
        self::assertSame($name, $this->post($host)->getImageName(), 'обкладинка під старим іменем');
        self::assertFileExists($this->mediaDir . '/' . $name);
        self::assertSame(IMAGETYPE_WEBP, getimagesize($this->mediaDir . '/' . $name)[2] ?? null, 'на диску — та сама картинка');

        $r = $this->put($host, 'ext-c1', $this->payload('<p>Текст оновлено.</p>', 'Стаття', ['cover_url' => $cover]));
        self::assertSame(Response::HTTP_OK, $r->getStatusCode(), (string) $r->getContent());
        self::assertSame($name, $this->post($host)->getImageName());
        self::assertCount(1, StudioImageMock::callsTo($cover), 'повторна публікація не качає вдруге');
    }

    public function testStudioCoverRedirectWithinStudioIsFollowed(): void
    {
        $host = $this->site($this->slug . '.example');
        $cover = 'https://' . self::PANEL . '/uploads/covers/' . $this->slug . '/moved.webp';
        $name = 'studio-' . substr(sha1($cover), 0, 16) . '.jpg';
        $this->mark($name);

        $r = $this->put($host, 'ext-c2', $this->payload('<p>Текст.</p>', 'Стаття', ['cover_url' => $cover]));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());
        self::assertSame($name, $this->post($host)->getImageName(), 'панель переїхала на інший хост студії — обкладинка є');
        self::assertCount(1, StudioImageMock::callsTo('https://lingualcloud.com/a.webp'));
    }

    public function testStudioCoverQueryOnlyRedirectKeepsPath(): void
    {
        // RFC 3986: «?v=2» відносно /covers/x/qredir.webp — той самий шлях з новим query, не каталог /covers/x/?v=2
        $host = $this->site($this->slug . '.example');
        $cover = 'https://lingualcloud.com/uploads/covers/' . $this->slug . '/qredir.webp';
        $name = 'studio-' . substr(sha1($cover), 0, 16) . '.jpg';
        $this->mark($name);

        $r = $this->put($host, 'ext-c9', $this->payload('<p>Текст.</p>', 'Стаття', ['cover_url' => $cover]));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());
        self::assertSame($name, $this->post($host)->getImageName());
        self::assertCount(1, StudioImageMock::callsTo($cover . '?v=2'), 'другий хоп — той самий файл з ?v=2');
    }

    public function testCoverFromForeignHostIsNotRequested(): void
    {
        $host = $this->site($this->slug . '.example');
        $cover = 'https://images.example.org/photos/' . $this->slug . '/a.webp';

        $r = $this->put($host, 'ext-c3', $this->payload('<p>Текст.</p>', 'Стаття', ['cover_url' => $cover]));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), 'стаття приймається: ' . $r->getContent());
        self::assertNull($this->post($host)->getImageName(), 'без обкладинки');
        self::assertSame([], StudioImageMock::$calls, 'за чужою адресою не ходили');
        self::assertFileDoesNotExist($this->mediaDir . '/studio-' . substr(sha1($cover), 0, 16) . '.jpg');
    }

    public function testCoverRedirectToInternalAddressIsRefused(): void
    {
        $host = $this->site($this->slug . '.example');
        $cover = 'https://lingualcloud.com/uploads/covers/' . $this->slug . '/inner.webp';

        $r = $this->put($host, 'ext-c4', $this->payload('<p>Текст.</p>', 'Стаття', ['cover_url' => $cover]));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());
        self::assertNull($this->post($host)->getImageName());
        self::assertCount(1, StudioImageMock::callsTo($cover));
        self::assertSame([], StudioImageMock::callsTo('127.0.0.1'), 'внутрішня адреса запиту не отримала');
        self::assertFileDoesNotExist($this->mediaDir . '/studio-' . substr(sha1($cover), 0, 16) . '.jpg');
    }

    public function testCoverOnStudioHostResolvingToPrivateAddressIsRefused(): void
    {
        // *.lingualcloud.com — студія, але DNS віддає 10.0.0.5 (HostResolverStub): запит не йде
        $host = $this->site($this->slug . '.example');
        $cover = 'https://private.lingualcloud.com/uploads/covers/' . $this->slug . '/a.webp';

        $r = $this->put($host, 'ext-c5', $this->payload('<p>Текст.</p>', 'Стаття', ['cover_url' => $cover]));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());
        self::assertNull($this->post($host)->getImageName());
        self::assertSame([], StudioImageMock::$calls);
    }

    public function testCoverOverSizeLimitIsNotSaved(): void
    {
        $this->assertCoverNotSaved('big.jpg', 'ext-c6');
    }

    public function testCoverThatIsNotImageIsNotSaved(): void
    {
        $this->assertCoverNotSaved('html.jpg', 'ext-c7');
    }

    public function testCoverThatDoesNotDecodeIsNotSaved(): void
    {
        // старий шлях відкидав такі файли через imagecreatefromstring — новий теж не має міняти добру обкладинку на биту
        $this->assertCoverNotSaved('broken.png', 'ext-c8');
    }

    private function assertCoverNotSaved(string $file, string $externalId): void
    {
        $host = $this->site($this->slug . '.example');
        $cover = 'https://lingualcloud.com/uploads/covers/' . $this->slug . '/' . $file;
        $this->mark('studio-' . substr(sha1($cover), 0, 16) . '.jpg');

        $r = $this->put($host, $externalId, $this->payload('<p>Текст.</p>', 'Стаття', ['cover_url' => $cover]));
        self::assertSame(Response::HTTP_CREATED, $r->getStatusCode(), (string) $r->getContent());
        self::assertNull($this->post($host)->getImageName());
        self::assertCount(1, StudioImageMock::callsTo($cover), 'запит один, на хост студії');
        self::assertFileDoesNotExist($this->mediaDir . '/studio-' . substr(sha1($cover), 0, 16) . '.jpg');
    }

    private function site(string $apex): string
    {
        $em = $this->em();
        $site = (new ServiceSite())->setSlug($this->slug)->setName('CI Studio Images')->setApexDomain($apex);
        $em->persist($site);
        $em->persist((new ServiceCity())->setSite($site)->setHost($apex)->setSlug('main')->setIsApex(true)->setNameNomUk('Головне'));
        $em->flush();
        $this->siteIds[] = (int) $site->getId();

        return $apex;
    }

    private function post(string $host): ServicePost
    {
        $em = $this->em();
        $em->clear();
        $site = $em->find(ServiceSite::class, $this->siteIds[0]);
        $post = $em->getRepository(ServicePost::class)->findOneBy(['site' => $site, 'studioGroupId' => $this->groupId()]);
        self::assertNotNull($post, 'пост статті на ' . $host);

        return $post;
    }

    private function groupId(): string
    {
        $h = substr(sha1($this->slug), 0, 32);

        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function payload(string $body, string $title = 'Стаття', array $extra = []): array
    {
        $group = isset($extra['slug']) ? substr($this->groupId(), 0, 35) . 'f' : $this->groupId();

        return $extra + ['lang' => 'uk', 'group_id' => $group, 'title' => $title, 'slug' => 'post-' . $this->slug, 'body_html' => $body];
    }

    /** @param array<string, mixed> $payload */
    private function put(string $host, string $externalId, array $payload): Response
    {
        $kernel = static::$kernel ?? throw new \LogicException('bootKernel() спершу');
        $request = Request::create('https://' . $host . '/api/studio/articles/' . $externalId, 'PUT', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . self::TOKEN,
            'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode($payload));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    /** STUDIO_HOSTS — хости панелі, які сайт задає сам (null — не задано) */
    private static function studioHosts(?string $hosts): void
    {
        if ($hosts === null) {
            unset($_SERVER['STUDIO_HOSTS'], $_ENV['STUDIO_HOSTS']);
            putenv('STUDIO_HOSTS');

            return;
        }
        $_SERVER['STUDIO_HOSTS'] = $_ENV['STUDIO_HOSTS'] = $hosts;
        putenv('STUDIO_HOSTS=' . $hosts);
    }

    /** Файли, які прибрати в tearDown */
    private function mark(string ...$names): void
    {
        array_push($this->files, ...$names);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
