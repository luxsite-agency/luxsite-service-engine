<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCategory;
use App\Entity\ServiceCity;
use App\Entity\ServiceItem;
use App\Entity\ServiceSite;
use App\Entity\User;

/**
 * Модератор у адмінці бачить лише свої сайти (User.sites; 07.12.2026): «Мережа» відкрита, чужі сайти, міста й вміст
 * не видно ні в списках, ні за прямим посиланням, ні у випадних списках; створення й видалення сайтів і міст, домени,
 * хости, noindex — лише адміну. Порожнє поле «Сайти» — усі сайти, як раніше; адміна межа не стосується.
 */
final class ModeratorSiteAccessTest extends SeoTestCase
{
    private int $otherSiteId;
    private int $otherCityId;
    private int $otherItemId;
    private string $otherApex;

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        $this->otherApex = 'other-' . $this->apex;
        $other = (new ServiceSite())->setSlug('ci-other-' . $this->s)->setName('CI Other ' . $this->s)->setApexDomain($this->otherApex);
        $em->persist($other);
        $city = (new ServiceCity())->setSite($other)->setHost($this->otherApex)->setSlug('main')->setIsApex(true)->setNameNomUk('Чуже місто');
        $em->persist($city);
        $category = (new ServiceCategory())->setSite($other)->setSlugUk('other-cat-' . $this->s)->setTitleUk('Чужа категорія')->setActive(true);
        $em->persist($category);
        $item = (new ServiceItem())->setSite($other)->setCategory($category)->setSlugUk('other-item-' . $this->s)->setTitleUk('Чужа послуга ' . $this->s)->setActive(true);
        $em->persist($item);
        $em->flush();
        $this->otherSiteId = (int) $other->getId();
        $this->otherCityId = (int) $city->getId();
        $this->otherItemId = (int) $item->getId();
        $em->clear();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        if ($em->getFilters()->isEnabled('site_scope')) {
            $em->getFilters()->disable('site_scope');
        }
        $other = $em->find(ServiceSite::class, $this->otherSiteId);
        if ($other !== null) {
            $em->remove($other);
            $em->flush();
        }
        parent::tearDown();
    }

    public function testModeratorSeesOnlyOwnSites(): void
    {
        $public = fn (): string => $this->http('GET', 'https://' . $this->otherApex . '/sitemap.xml')->getContent() . $this->http('GET', 'https://' . $this->apex . '/sitemap.xml')->getContent();
        $before = $public();
        $this->moderatorSites([$this->slug]);
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $admin = 'https://' . $this->adminHost;

        $dash = (string) $this->http('GET', $admin . '/admin')->getContent();
        self::assertStringContainsString('Сайти-бренди', $dash, 'Мережа в меню модератора');
        self::assertStringContainsString('Міста сервісів', $dash);
        self::assertStringNotContainsString('Користувачі', $dash, 'користувачі — лише адміну');
        self::assertSame(1, preg_match('/<ul data-my-sites>(.*?)<\/ul>/s', $dash, $m), 'список «Ваші сайти»');
        self::assertStringContainsString('CI SEO Site', $m[1]);
        self::assertStringNotContainsString('CI Other', $m[1]);

        $sites = (string) $this->http('GET', $admin . '/admin/service-site')->getContent();
        self::assertStringContainsString($this->apex, $sites);
        self::assertStringNotContainsString($this->otherApex, $sites, 'чужий сайт не в списку');
        $cities = (string) $this->http('GET', $admin . '/admin/service-city')->getContent();
        self::assertStringContainsString('Філія', $cities);
        self::assertStringNotContainsString('Чуже місто', $cities);
        $items = (string) $this->http('GET', $admin . '/admin/service-item')->getContent();
        self::assertStringContainsString('item-' . $this->s, $items);
        self::assertStringNotContainsString('Чужа послуга', $items, 'вміст чужого сайту не в списку');

        foreach (["/admin/service-site/{$this->otherSiteId}/edit", "/admin/service-city/{$this->otherCityId}/edit", "/admin/service-item/{$this->otherItemId}/edit"] as $path) {
            self::assertSame(404, $this->http('GET', $admin . $path)->getStatusCode(), 'чужий запис за посиланням: ' . $path);
        }
        foreach (['/admin/service-site/new', '/admin/service-city/new', '/admin/user', '/admin/site-setting'] as $path) {
            self::assertSame(403, $this->http('GET', $admin . $path)->getStatusCode(), 'лише адміну: ' . $path);
        }

        $form = (string) $this->http('GET', $admin . '/admin/service-redirect/new')->getContent();
        self::assertSame(1, preg_match('/<select[^>]*name="ServiceRedirect\[site\]"[^>]*>(.*?)<\/select>/s', $form, $m));
        self::assertStringContainsString('value="' . $this->siteId . '"', $m[1]);
        self::assertStringNotContainsString('value="' . $this->otherSiteId . '"', $m[1], 'чужий сайт не в списку вибору');

        // «Наші роботи»: без міста робота видна на всіх сайтах — модератору місто обов'язкове
        $work = (string) $this->http('GET', $admin . '/admin/service-work/new')->getContent();
        $fields = array_replace(self::formFields($work, 'ServiceWork'), ['ServiceWork[titleUk]' => 'Робота без міста ' . $this->s]);
        $r = $this->http('POST', $admin . '/admin/service-work/new', self::nest($fields) + ['ea' => ['newForm' => ['btn' => 'saveAndReturn']]]);
        self::assertSame(422, $r->getStatusCode(), 'робота без міста не зберігається');
        self::assertStringContainsString('Оберіть місто.', (string) $r->getContent());
        // кількість сайтів для підписів — без межі: меню як у мережі, не «Сайт»
        self::assertSame(0, preg_match('/>\s*Сайт\s*</u', $dash), 'меню: «Сайти-бренди», не «Сайт»');

        // картка свого сайту: назву можна, домен і slug — лише для читання (підмінене значення відкидається)
        $url = $admin . "/admin/service-site/{$this->siteId}/edit";
        $page = (string) $this->http('GET', $url)->getContent();
        self::assertSame(1, preg_match('/<input[^>]*name="ServiceSite\[apexDomain\]"[^>]*>/', $page, $m));
        self::assertStringContainsString('disabled', $m[0], 'домен — лише читання');
        self::assertStringNotContainsString('action-delete', $page, 'без видалення');
        $fields = array_replace(self::formFields($page, 'ServiceSite'), ['ServiceSite[name]' => 'Нова назва', 'ServiceSite[apexDomain]' => 'evil.example', 'ServiceSite[slug]' => 'evil']);
        $r = $this->http('POST', $url, self::nest($fields) + ['ea' => ['newForm' => ['btn' => 'saveAndReturn']]]);
        self::assertTrue($r->isRedirect(), 'збережено: ' . $r->getStatusCode());
        $row = $this->db()->fetchAssociative('SELECT name, apex_domain, slug FROM service_site WHERE id = ?', [$this->siteId]);
        self::assertSame(['name' => 'Нова назва', 'apex_domain' => $this->apex, 'slug' => $this->slug], $row);

        // публічні сторінки після запиту модератора тим самим ядром межею не обмежуються
        self::assertStringContainsString($this->otherApex, $before, 'фікстура: карта чужого сайту');
        self::assertSame($before, $public(), 'публічні сторінки поза межею');
    }

    public function testEmptySitesAndAdminSeeEverything(): void
    {
        $admin = 'https://' . $this->adminHost;
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        self::assertStringContainsString($this->otherApex, (string) $this->http('GET', $admin . '/admin/service-site')->getContent(), 'поле порожнє — усі сайти');

        $this->http('GET', $admin . '/logout');
        $this->moderatorSites([$this->slug]);
        $this->setUserSites($this->adminEmail, [$this->slug]);
        $this->login($this->adminHost, $this->adminEmail, $this->password);
        self::assertStringContainsString($this->otherApex, (string) $this->http('GET', $admin . '/admin/service-site')->getContent(), 'адміна межа не стосується');
        self::assertSame(200, $this->http('GET', $admin . "/admin/service-item/{$this->otherItemId}/edit")->getStatusCode());
        self::assertSame(200, $this->http('GET', $admin . '/admin/service-site/new')->getStatusCode());
    }

    /** @param list<string> $slugs */
    private function moderatorSites(array $slugs): void
    {
        $this->setUserSites($this->moderatorEmail, $slugs);
    }

    /** @param list<string> $slugs */
    private function setUserSites(string $email, array $slugs): void
    {
        $em = $this->em();
        $user = $em->getRepository(User::class)->findOneBy(['email' => $email]) ?? throw new \LogicException($email);
        $user->setSites($slugs);
        $em->flush();
        $em->clear();
    }
}
