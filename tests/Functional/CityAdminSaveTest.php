<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Entity\ServiceSite;
use App\Entity\User;
use App\Tests\Support\EnLocaleKernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Збереження міста в адмінці сайту з англійською (баг 21.12.2026: roofboxborough на 217 — 500 на будь-яке збереження,
 * навіть без змін). Дія: відкрити форму міста й надіслати її як браузер. Результат: редирект, не 500; правка поля
 * записана в БД, FAQ en не загубився.
 */
final class CityAdminSaveTest extends HttpKernelTestCase
{
    private string $slug;
    private string $adminHost;
    private int $siteId;
    private int $cityId;
    private string $email;
    private string $password;

    protected static function getKernelClass(): string
    {
        return EnLocaleKernel::class;
    }

    protected function setUp(): void
    {
        $this->slug = 'ci-cityadm-' . bin2hex(random_bytes(3));
        $apex = $this->slug . '.example';
        $this->adminHost = 'admin.' . $apex;
        $_SERVER['ADMIN_HOST'] = $_ENV['ADMIN_HOST'] = $this->adminHost;
        putenv('ADMIN_HOST=' . $this->adminHost);
        self::bootKernel();

        $em = $this->em();
        $site = (new ServiceSite())->setSlug($this->slug)->setName('CI City Admin')->setApexDomain($apex);
        $em->persist($site);
        $city = (new ServiceCity())->setSite($site)->setHost($apex)->setSlug('main')->setIsApex(true)->setNameNomUk('') // сайт лише англійською: як місто 10 на 217
            ->setNameNomEn('Boxborough')->setIntroTitleEn('Roofing in Boxborough, MA')->setIntroTextEn('<p>Intro.</p>')
            ->setMetaTitleEn('Old title')->setMetaDescEn('Old description')
            ->setFaqEn([['q' => 'How long does a roof last?', 'a' => 'About 25 years.'], ['q' => 'Do you fix leaks?', 'a' => 'Yes.']]);
        $em->persist($city);
        $this->password = bin2hex(random_bytes(8));
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->email = $this->slug . '@example.test';
        $user = (new User())->setEmail($this->email)->setRoles(['ROLE_ADMIN']);
        $user->setPassword($hasher->hashPassword($user, $this->password));
        $em->persist($user);
        $em->flush();
        $this->siteId = (int) $site->getId();
        $this->cityId = (int) $city->getId();
        $em->clear();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        if (null !== $site = $em->find(ServiceSite::class, $this->siteId)) {
            $em->remove($site);
        }
        if (null !== $user = $em->getRepository(User::class)->findOneBy(['email' => $this->email])) {
            $em->remove($user);
        }
        $em->flush();
        parent::tearDown();
    }

    public function testSavingCityWithEnglishTabKeepsDataAndRedirects(): void
    {
        $this->login($this->adminHost, $this->email, $this->password);
        $url = 'https://' . $this->adminHost . '/admin/service-city/' . $this->cityId . '/edit';
        $page = $this->http('GET', $url);
        self::assertSame(200, $page->getStatusCode(), 'форма міста відкривається');
        $html = (string) $page->getContent();
        self::assertStringContainsString('ServiceCity[faqEn]', $html, 'вкладка English з FAQ en є');

        $fields = self::formFields($html, 'ServiceCity') + self::selects($html, 'ServiceCity');
        $fields['ServiceCity[metaTitleEn]'] = 'New title';
        $fields['ea'] = ['newForm' => ['btn' => 'saveAndReturn']];
        $resp = $this->http('POST', $url, self::nest(array_filter($fields, 'is_string')) + ['ea' => $fields['ea']]);

        self::assertNotSame(500, $resp->getStatusCode(), 'збереження міста не падає: ' . substr(strip_tags((string) $resp->getContent()), 0, 400));
        self::assertTrue($resp->isRedirect(), 'після збереження — редирект (форма валідна)');

        $this->em()->clear();
        $city = $this->em()->find(ServiceCity::class, $this->cityId);
        self::assertSame('New title', $city?->getMetaTitleEn(), 'правка записана');
        self::assertCount(2, (array) $city?->getFaqEn(), 'FAQ en не загубився');
    }

    /** Вибрані значення <select> форми (formFields їх не бере). @return array<string, string> */
    private static function selects(string $html, string $formName): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $out = [];
        foreach ((new \DOMXPath($doc))->query('//select[@name]') ?: [] as $sel) {
            \assert($sel instanceof \DOMElement);
            $name = $sel->getAttribute('name');
            if (!str_starts_with($name, $formName . '[')) {
                continue;
            }
            foreach ((new \DOMXPath($doc))->query('.//option[@selected]', $sel) ?: [] as $opt) {
                \assert($opt instanceof \DOMElement);
                $out[$name] = $opt->getAttribute('value');
            }
        }

        return $out;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
