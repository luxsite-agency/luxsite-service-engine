<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AdminApi\ContentService;
use App\Entity\ServiceCalcType;
use App\Entity\ServiceCalcTypeCity;
use App\Entity\ServiceItem;
use App\Entity\ServiceItemCity;
use App\Entity\ServiceLead;
use App\Repository\ServiceCityRepository;
use App\ServiceSite\ApexCityPaths;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Mime\Email;

final class ApexCityPathTest extends SeoTestCase
{
    private function enablePath(bool $active = true): void
    {
        $city = $this->city($this->branchCityId);
        $city->setApexPath('filial')->setActive($active)->setIntroTextUk('Власний вступ філії')->setLeadEmails('sales@example.test');
        $this->em()->flush();
        $this->em()->clear();
    }

    public function testRedirectsAndRobots(): void
    {
        $this->enablePath();
        $response = $this->http('GET', 'https://' . $this->branch . '/');
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('https://' . $this->apex . '/filial/', $response->headers->get('Location'));
        $response = $this->http('GET', 'https://' . $this->branch . '/ru/anything/?a=1');
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('https://' . $this->apex . '/filial/ru/anything/?a=1', $response->headers->get('Location'), 'query (UTM) переноситься');
        $response = $this->http('GET', 'https://' . $this->branch . '/robots.txt');
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Allow: /', (string) $response->getContent());
        self::assertStringNotContainsString('Disallow: /', (string) $response->getContent());
    }

    public function testFolderHomeAndSitemap(): void
    {
        $this->enablePath();
        $base = 'https://' . $this->apex;
        $home = $this->http('GET', $base . '/filial/');
        self::assertSame(200, $home->getStatusCode());
        $html = (string) $home->getContent();
        self::assertStringContainsString('Власний вступ філії', $html);
        self::assertStringContainsString('rel="canonical" href="' . $base . '/filial/"', $html);
        self::assertStringContainsString('href="' . $base . '/filial/ru/"', $html);
        self::assertStringContainsString('href="/filial/contacts/"', $html);
        self::assertStringNotContainsString('/filial/build/', $html);
        self::assertStringNotContainsString('content="noindex, follow"', $html);
        $contacts = (string) $this->http('GET', $base . '/filial/contacts/')->getContent();
        self::assertStringContainsString('content="noindex, follow"', $contacts);

        $map = (string) $this->http('GET', $base . '/filial/sitemap.xml')->getContent();
        self::assertStringContainsString($base . '/filial/</loc>', $map);
        self::assertStringNotContainsString('/contacts/', $map);
        $robots = (string) $this->http('GET', $base . '/robots.txt')->getContent();
        self::assertStringContainsString('Sitemap: ' . $base . '/filial/sitemap.xml', $robots);
        $old = $this->http('GET', $base . '/ru/filial/?q=1');
        self::assertSame(301, $old->getStatusCode());
        self::assertSame('/filial/ru/?q=1', $old->headers->get('Location'));
        self::assertSame(404, $this->http('GET', $base . '/filial/admin/')->getStatusCode());

        $this->city($this->branchCityId)->setNoindex(true)->setApexIndexPaths('*');
        $this->em()->flush();
        $closed = $this->http('GET', $base . '/filial/');
        self::assertStringContainsString('content="noindex, nofollow"', (string) $closed->getContent());
        self::assertSame(404, $this->http('GET', $base . '/filial/sitemap.xml')->getStatusCode());
    }

    public function testWithoutPathKeepsHost(): void
    {
        $response = $this->http('GET', 'https://' . $this->branch . '/');
        self::assertNotSame(301, $response->getStatusCode());
    }

    public function testLeadAndMailUsePathCity(): void
    {
        $this->enablePath();
        $path = '/filial/ru/services/item-' . $this->s . '/';
        $location = $this->postLead($path, folder: '/filial', thanks: '/ru/thank-you/');
        $lead = $this->lastLead();
        self::assertSame($this->branchCityId, $lead->getCity()->getId());
        self::assertSame('ru', $lead->getLocale());
        self::assertSame($path, $lead->getPageUrl());
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringContainsString($this->apex, $mail->getSubject());
        self::assertStringContainsString('(Філія)', $mail->getSubject());
        self::assertStringContainsString('https://' . $this->apex . $path, (string) $mail->getTextBody());
        $thanks = (string) $this->http('GET', 'https://' . $this->apex . $location)->getContent();
        self::assertStringContainsString('city: ' . json_encode('Філія'), $thanks);
    }

    public function testThanksDataLayerHasLeadCity(): void
    {
        $this->enablePath();
        $this->postLead('/filial/');
        $thanks = (string) $this->http('GET', 'https://' . $this->apex . '/thank-you/?src=form')->getContent();
        self::assertStringContainsString('city: ' . json_encode('Філія'), $thanks, 'generate_lead з розділу — місто заявки');
        $again = (string) $this->http('GET', 'https://' . $this->apex . '/thank-you/?src=form')->getContent();
        self::assertStringNotContainsString('city: ' . json_encode('Філія'), $again, 'флеш одноразовий');

        $this->postLead('/contacts/');
        $thanks = (string) $this->http('GET', 'https://' . $this->apex . '/thank-you/?src=form')->getContent();
        self::assertStringContainsString('city: ' . json_encode('Головне'), $thanks, 'звичайна сторінка — місто хоста');
    }

    public function testOtherPathUsesApex(): void
    {
        $this->enablePath();
        $this->postLead('/contacts/');
        self::assertSame($this->apexCityId, $this->lastLead()->getCity()->getId());
    }

    public function testInactivePathUsesApex(): void
    {
        $this->enablePath(false);
        self::assertSame(404, $this->http('GET', 'https://' . $this->apex . '/filial/')->getStatusCode());
        $this->postLead('/filial/');
        self::assertSame($this->apexCityId, $this->lastLead()->getCity()->getId());
    }

    public function testLeadWithoutRefererUsesPostedCityPath(): void
    {
        $this->enablePath();
        $this->postLead(null, ['city_path' => '/filial/']);
        self::assertSame($this->branchCityId, $this->lastLead()->getCity()->getId());
        $this->postLead(null, ['city_path' => 'https://evil.example/filial/']);
        self::assertSame($this->apexCityId, $this->lastLead()->getCity()->getId(), 'лише шлях, не адреса');
    }

    public function testSwitcherUsesApexUrl(): void
    {
        $this->enablePath();
        $html = (string) $this->http('GET', 'https://' . $this->apex . '/')->getContent();
        self::assertStringContainsString('https://' . $this->apex . '/filial/', $html);
        self::assertStringNotContainsString('https://' . $this->branch . '/', $html);
    }

    public function testCityForPath(): void
    {
        $this->enablePath();
        $paths = new ApexCityPaths(static::getContainer()->get(ServiceCityRepository::class));
        foreach (['/filial/', '/filial/x/', '/filial/ru/'] as $path) {
            self::assertSame($this->branchCityId, $paths->cityForPath($this->site(), $path)?->getId());
        }
        foreach (['/', '/other/', '/ru/filial/'] as $path) {
            self::assertNull($paths->cityForPath($this->site(), $path));
        }
    }

    public function testFolderServiceH1HasCity(): void
    {
        $this->enablePath();
        $city = $this->city($this->branchCityId);
        $city->setNameLocUk('Філії');
        $this->em()->flush();
        $path = '/services/item-' . $this->s . '/';
        $folder = (string) $this->http('GET', 'https://' . $this->apex . '/filial' . $path)->getContent();
        self::assertSame(1, preg_match('~<h1>([^<]*)</h1>~', $folder, $m));
        self::assertStringEndsWith(' Філії', $m[1], 'у теці H1 з містом');
        $apex = (string) $this->http('GET', 'https://' . $this->apex . $path)->getContent();
        self::assertSame(1, preg_match('~<h1>([^<]*)</h1>~', $apex, $m2));
        self::assertStringNotContainsString('Філії', $m2[1], 'на апексі H1 без міста');

        // заголовок уже з містом апекса: підміна дасть «у Філії», дописувати вдруге не можна
        $this->city($this->apexCityId)->setNameGenUk('Головного')->setNameDatUk('Головному')->setNameLocUk('Головному');
        $city = $this->city($this->branchCityId);
        $city->setNameGenUk('Філії')->setNameDatUk('Філії');
        $this->em()->find(ServiceItem::class, $this->itemId)->setTitleUk('Послуга у Головному');
        $this->em()->flush();
        $folder = (string) $this->http('GET', 'https://' . $this->apex . '/filial' . $path)->getContent();
        self::assertSame(1, preg_match('~<h1>([^<]*)</h1>~', $folder, $m3));
        self::assertSame('Послуга у Філії', $m3[1]);
    }

    public function testFolderReviewsGoogleSignInStartsOnApexAndReturnsToFolder(): void
    {
        $this->enablePath();
        $env = ['GOOGLE_CLIENT_ID' => '123456789012-abcdefgh12345678.apps.googleusercontent.com', 'GOOGLE_CLIENT_SECRET' => 'test-secret'];
        $old = [];
        foreach ($env as $k => $v) {
            $old[$k] = $_ENV[$k] ?? '';
            $_SERVER[$k] = $_ENV[$k] = $v;
            putenv($k . '=' . $v);
        }
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $html = (string) $this->http('GET', 'https://' . $this->apex . '/filial/reviews/')->getContent();
        } finally {
            foreach ($old as $k => $v) {
                $_SERVER[$k] = $_ENV[$k] = $v;
                putenv($k . '=' . $v);
            }
        }
        // старт OAuth — на апексі (redirect URI у Google без теки), повернення — у теку міста
        self::assertStringContainsString('href="https://' . $this->apex . '/connect/google?return=%2Ffilial%2Freviews%2F"', $html);
    }

    public function testCityWordsUseUBeforeLviv(): void
    {
        $this->enablePath();
        $path = '/services/item-' . $this->s . '/';
        $em = $this->em();
        $city = $this->city($this->branchCityId);
        $city->setNameNomUk('Львів')->setNameGenUk('Львова')->setNameDatUk('Львову')->setNameLocUk('Львові');
        $this->city($this->apexCityId)->setNameGenUk('Головного')->setNameDatUk('Головному')->setNameLocUk('Головному');
        $em->persist((new ServiceItemCity())->setItem($em->find(ServiceItem::class, $this->itemId))->setCity($city)->setDescUk('<p>Працюємо в Головному щодня.</p>'));
        $em->flush();
        $em->clear();
        $html = (string) $this->http('GET', 'https://' . $this->apex . '/filial' . $path)->getContent();
        self::assertStringContainsString('Працюємо у Львові щодня.', $html, '«в Києві» → «у Львові», не «в Львові»');
    }

    public function testFolderServiceContentLanguageSwitchAndIndexPaths(): void
    {
        $this->enablePath();
        $path = '/services/item-' . $this->s . '/';
        $other = '/services/hidden-' . $this->s . '/';
        $ruPath = '/ru/services/ru-item-' . $this->s . '/';
        $em = $this->em();
        $city = $this->city($this->branchCityId);
        $city->setApexIndexPaths("/\n" . $path)->setNameGenUk('Філії')->setNameDatUk('Філії')->setNameLocUk('Філії');
        $this->city($this->apexCityId)->setNameGenUk('Головного')->setNameDatUk('Головному')->setNameLocUk('Головному');
        $item = $em->find(ServiceItem::class, $this->itemId);
        $item->setSlugRu('ru-item-' . $this->s)->setDescUk('<p>Опис апекса</p><a href="/services/">Послуги</a>');
        $em->find(ServiceItem::class, $this->hiddenItemId)->removeHiddenCity($city);
        $em->persist((new ServiceItemCity())->setItem($item)->setCity($city)->setDescUk(
            '<p>Опис філії у Головному.</p><a href="/services/x/">Послуга</a>'
            . '<a href="/build/a.css">CSS</a><a href="/media/p.jpg">Фото</a>'
            . '<a href="https://x.y/">Сайт</a><a href="tel:+380000000000">Телефон</a>',
        ));
        $em->flush();
        $em->clear();

        $base = 'https://' . $this->apex;
        $service = $this->http('GET', $base . '/filial' . $path);
        self::assertSame(200, $service->getStatusCode());
        $html = (string) $service->getContent();
        self::assertStringContainsString('Опис філії у Філії.', $html);
        self::assertStringNotContainsString('Опис апекса', $html);
        foreach (['/filial/services/x/', '/build/a.css', '/media/p.jpg', 'https://x.y/', 'tel:+380000000000', $base . '/'] as $link) {
            self::assertStringContainsString('href="' . $link . '"', $html);
        }
        self::assertMatchesRegularExpression('~<a href="' . preg_quote($base . '/filial' . $ruPath, '~') . '"[^>]*>~', $html);
        self::assertStringNotContainsString('content="noindex, follow"', $html);
        $ru = $this->http('GET', $base . '/filial' . $ruPath);
        self::assertSame(200, $ru->getStatusCode());
        self::assertStringNotContainsString('content="noindex, follow"', (string) $ru->getContent());

        $excluded = $this->http('GET', $base . '/filial' . $other);
        self::assertSame(200, $excluded->getStatusCode());
        self::assertStringContainsString('content="noindex, follow"', (string) $excluded->getContent());
        $sitemap = (string) $this->http('GET', $base . '/filial/sitemap.xml')->getContent();
        self::assertStringContainsString($base . '/filial' . $path . '</loc>', $sitemap);
        self::assertStringNotContainsString($other, $sitemap);

        $apex = (string) $this->http('GET', $base . $path)->getContent();
        self::assertStringContainsString('Опис апекса', $apex);
        self::assertStringContainsString('href="/services/"', $apex);
    }

    public function testFolderCalculatorUsesCityPrice(): void
    {
        $this->enablePath();
        $em = $this->em();
        $type = (new ServiceCalcType())->setSite($this->site())->setNameUk('Офіс')->setPricePerSqm('10')->setMinPrice('0')->setActive(true);
        $em->persist($type);
        $em->persist((new ServiceCalcTypeCity())->setType($type)->setCity($this->city($this->branchCityId))->setPricePerSqm('71'));
        $em->flush();
        $typeId = $type->getId();

        $url = 'https://' . $this->apex . '/filial/calculator-cleaning/';
        $page = $this->http('GET', $url);
        self::assertSame(200, $page->getStatusCode());
        $html = (string) $page->getContent();
        self::assertSame(1, preg_match('~<form id="calc-form"[^>]+action="([^"]+)"[^>]*>\s*<input type="hidden" name="_token" value="([^"]+)"~', $html, $matches));
        self::assertSame('/filial/calculator-cleaning/lead', $matches[1]);
        $response = $this->http('POST', $url . 'lead', [
            '_token' => html_entity_decode($matches[2]),
            'type' => $typeId,
            'area' => '20',
            'phone' => '+38067' . random_int(1000000, 9999999),
        ], ['REMOTE_ADDR' => '10.' . random_int(1, 250) . '.1.1']);
        self::assertSame('/filial/thank-you/?src=calc', $response->headers->get('Location'));
        $lead = $this->lastLead();
        self::assertSame($this->branchCityId, $lead->getCity()->getId());
        self::assertStringContainsString('1420', (string) $lead->getMessage());
    }

    public function testAdminAndSeedPersistIndexPaths(): void
    {
        $this->enablePath();
        $this->login($this->adminHost, $this->adminEmail, $this->password);
        $url = 'https://' . $this->adminHost . '/admin/service-city/' . $this->branchCityId . '/edit';
        $page = $this->http('GET', $url);
        self::assertSame(200, $page->getStatusCode());
        $fields = self::formFields((string) $page->getContent(), 'ServiceCity');
        self::assertArrayHasKey('ServiceCity[apexIndexPaths]', $fields);
        $fields['ServiceCity[apexIndexPaths]'] = '*';
        $fields['ServiceCity[site]'] = (string) $this->siteId;
        $response = $this->http('POST', $url, self::nest($fields) + ['ea' => ['editForm' => ['btn' => 'saveAndReturn']]]);
        self::assertTrue($response->isRedirect());
        $this->em()->clear();
        self::assertSame('*', $this->city($this->branchCityId)->getApexIndexPaths());

        $file = tempnam(sys_get_temp_dir(), 'apex-index-');
        self::assertIsString($file);
        file_put_contents($file, <<<YAML
            site: {slug: {$this->slug}, name: 'CI SEO Site', apex: {$this->apex}}
            cities:
              - slug: branch
                host: {$this->branch}
                name_nom_uk: Філія
                apex_path: filial
                apex_index: |-
                  /
                  /contacts/
            YAML);
        $app = new Application(static::$kernel);
        $app->setAutoExit(false);
        try {
            self::assertSame(0, $app->run(new ArrayInput(['command' => 'app:site:seed', 'file' => $file]), $out = new BufferedOutput()), $out->fetch());
        } finally {
            unlink($file);
        }
        $this->em()->clear();
        self::assertSame("/\n/contacts/", $this->city($this->branchCityId)->getApexIndexPaths());

        $data = static::getContainer()->get(ContentService::class)->me(null);
        $site = array_column($data['sites'], null, 'id')[$this->siteId];
        $city = array_column($site['cities'], null, 'id')[$this->branchCityId];
        self::assertSame("/\n/contacts/", $city['apex_index']);
    }

    /** @param array<string, string> $extra */
    private function postLead(?string $path, array $extra = [], string $folder = '', string $thanks = '/thank-you/'): string
    {
        $page = (string) $this->http('GET', 'https://' . $this->apex . ($folder !== '' ? $path : '/contacts/'))->getContent();
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $page, $matches));
        $response = $this->http('POST', 'https://' . $this->apex . $folder . '/lead', [
            '_token' => html_entity_decode($matches[1]),
            'phone' => '+38067' . random_int(1000000, 9999999),
        ] + $extra, ['REMOTE_ADDR' => '10.' . random_int(1, 250) . '.1.1'] + ($path !== null ? ['HTTP_REFERER' => 'https://' . $this->apex . $path] : []));
        $location = (string) $response->headers->get('Location');
        self::assertStringStartsWith($folder . $thanks, $location);

        return $location;
    }

    private function lastLead(): ServiceLead
    {
        $this->em()->clear();
        $lead = $this->em()->getRepository(ServiceLead::class)->findOneBy([], ['id' => 'DESC']);
        self::assertInstanceOf(ServiceLead::class, $lead);
        return $lead;
    }
}
