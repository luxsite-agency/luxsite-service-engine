<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServicePage;
use App\Tests\Support\BlocksAdminKernel;

/** Адмінка: поле blocks у формі сторінки (вибір глобального блока зі списку, show_if, збереження). */
final class AdminBlocksFormTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return BlocksAdminKernel::class;
    }

    public function testEditFormOffersSharedBlocksAndSavesChoice(): void
    {
        $em = $this->em();
        $row = static fn (string $name, string $title): array => ['type' => ['data' => 'certs'], 'name' => ['data' => $name], 'fields' => ['data' => ['title' => ['uk' => $title]]]];
        $shared = (new ServicePage())->setSite($this->site())->setSlugUk('shared-blocks')->setTitleUk('Спільні блоки')
            ->setExtra(['layout' => ['data' => [$row('Сертифікати 1', 'Перші'), $row('Сертифікати 2', 'Другі')]]]);
        $page = (new ServicePage())->setSite($this->site())->setSlugUk('blk-' . $this->s)->setTitleUk('Сторінка')
            ->setExtra(['tagline' => ['uk' => 'Старий слоган'], 'layout' => ['data' => [['shared' => ['data' => 'Сертифікати 1']]]]]);
        $em->persist($shared);
        $em->persist($page);
        $em->flush();
        $pageId = (int) $page->getId();
        $em->clear();

        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $url = 'https://' . $this->adminHost . '/admin/service-page/' . $pageId . '/edit';
        $response = $this->http('GET', $url);
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getContent();

        self::assertMatchesRegularExpression('/<select[^>]*name="ServicePage\[extra\]\[layout\]\[data\]\[0\]\[shared\]\[data\]"/', $html, 'глобальний блок — випадаючий список');
        self::assertStringContainsString('Сертифікати 2', $html, 'у списку є друга назва зі службової сторінки');
        self::assertStringContainsString('data-show-if', $html, 'show_if/вибір типу віддаються атрибутами');
        self::assertStringContainsString('f_certs', $html, 'підполя типу блока в формі');
        self::assertStringContainsString('name="ServicePage[extraPlain][tagline][uk]"', $html, 'звичайні поля — на вкладці «Додаткові поля»');
        self::assertStringNotContainsString('ServicePage[extra][tagline][uk]', $html, 'у блоків нема чужих полів');
        self::assertStringContainsString('admin-blocks.js', $html, 'скрипт підключено');
        self::assertStringContainsString('__blk', $html, 'прототип нового блока для кнопки «Додати»');

        $fields = array_filter(self::formFields($html, 'ServicePage'), static fn (string $n): bool => !str_ends_with($n, '[file]'), \ARRAY_FILTER_USE_KEY);
        $fields['ServicePage[site]'] = (string) $this->siteId;
        $fields['ServicePage[extra][layout][data][0][shared][data]'] = 'Сертифікати 2';
        $fields['ServicePage[extraPlain][tagline][uk]'] = 'Новий слоган';
        $saved = $this->http('POST', $url, self::nest($fields) + ['ea' => ['editForm' => ['btn' => 'saveAndReturn']]]);
        self::assertTrue($saved->isRedirect(), 'збережено: ' . $saved->getStatusCode());

        $extra = json_decode((string) $this->db()->fetchOne('SELECT extra FROM service_page WHERE id = ?', [$pageId]), true);
        self::assertSame('Сертифікати 2', $extra['layout']['data'][0]['shared']['data'], 'вибір збережено');
        self::assertSame('Новий слоган', $extra['tagline']['uk'], 'звичайне поле збережено разом із блоками');
        self::assertArrayNotHasKey('fields', $extra['layout']['data'][0], 'зайвих полів типу не лишилось');
    }

    public function testHtmlFieldsGetVisualEditorAndKeepMultilineValue(): void
    {
        $html = "<h2>A</h2>\n<p class=\"x\">B</p>\n";
        $page = (new ServicePage())->setSite($this->site())->setSlugUk('html-' . $this->s)->setTitleUk('Сторінка')
            ->setExtra(['body' => ['uk' => $html], 'layout' => ['data' => [['type' => ['data' => 'certs'], 'fields' => ['data' => ['intro' => ['uk' => $html]]]]]]]);
        $this->em()->persist($page);
        $this->em()->flush();
        $pageId = (int) $page->getId();
        $this->em()->clear();

        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $url = 'https://' . $this->adminHost . '/admin/service-page/' . $pageId . '/edit';
        $form = (string) $this->http('GET', $url)->getContent();
        $body = 'ServicePage[extraPlain][body][uk]';
        $intro = 'ServicePage[extra][layout][data][0][f_certs][data][intro][uk]';
        foreach ([$body, $intro] as $name) {
            self::assertMatchesRegularExpression('~<textarea(?=[^>]*name="' . preg_quote($name, '~') . '")[^>]*data-html-editor="~', $form, $name);
        }
        self::assertDoesNotMatchRegularExpression('~<textarea(?=[^>]*name="ServicePage\[extraPlain\]\[plain\])[^>]*data-html-editor~', $form, 'textarea без редактора');
        self::assertMatchesRegularExpression('~__\]\[f_certs\]\[data\]\[intro\]\[uk\]&quot;(?:(?!&gt;).)*data-html-editor~s', $form, 'прототип нового блока теж з редактором');

        $fields = array_filter(self::formFields($form, 'ServicePage'), static fn (string $n): bool => !str_ends_with($n, '[file]'), \ARRAY_FILTER_USE_KEY);
        $fields['ServicePage[site]'] = (string) $this->siteId;
        $fields['ServicePage[extra][layout][data][0][type][data]'] = 'certs'; // select у harness не читається
        $saved = $this->http('POST', $url, self::nest($fields) + ['ea' => ['editForm' => ['btn' => 'saveAndReturn']]]);
        self::assertTrue($saved->isRedirect(), 'збережено: ' . $saved->getStatusCode());
        $extra = json_decode((string) $this->db()->fetchOne('SELECT extra FROM service_page WHERE id = ?', [$pageId]), true);
        self::assertSame(rtrim($html), $extra['body']['uk'], 'перенос наприкінці додаткові поля обрізають');
        self::assertSame(rtrim($html), $extra['layout']['data'][0]['fields']['data']['intro']['uk'], 'перенос наприкінці додаткові поля обрізають');
    }

    public function testMakeSharedFlagMovesBlockToServicePage(): void
    {
        $em = $this->em();
        $shared = (new ServicePage())->setSite($this->site())->setSlugUk('shared-blocks')->setTitleUk('Спільні блоки')->setExtra(['layout' => ['data' => []]]);
        $page = (new ServicePage())->setSite($this->site())->setSlugUk('own-' . $this->s)->setTitleUk('Сторінка')->setExtra(['layout' => ['data' => [
            ['type' => ['data' => 'certs'], 'name' => ['data' => 'Мої сертифікати'], 'fields' => ['data' => ['title' => ['uk' => 'Власні']]]],
        ]]]);
        $em->persist($shared);
        $em->persist($page);
        $em->flush();
        $pageId = (int) $page->getId();
        $sharedId = (int) $shared->getId();
        $em->clear();

        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $url = 'https://' . $this->adminHost . '/admin/service-page/' . $pageId . '/edit';
        $html = (string) $this->http('GET', $url)->getContent();
        self::assertStringContainsString('Зробити глобальним', $html);
        self::assertStringContainsString('Зробити власну копію', $html);

        $fields = array_filter(self::formFields($html, 'ServicePage'), static fn (string $n): bool => !str_ends_with($n, '[file]'), \ARRAY_FILTER_USE_KEY);
        $fields['ServicePage[site]'] = (string) $this->siteId;
        $fields['ServicePage[extra][layout][data][0][type][data]'] = 'certs'; // select у harness не читається
        $fields['ServicePage[extra][layout][data][0][make_shared][data]'] = '1';
        $saved = $this->http('POST', $url, self::nest($fields) + ['ea' => ['editForm' => ['btn' => 'saveAndReturn']]]);
        self::assertTrue($saved->isRedirect(), 'збережено: ' . $saved->getStatusCode());

        $own = json_decode((string) $this->db()->fetchOne('SELECT extra FROM service_page WHERE id = ?', [$pageId]), true);
        self::assertSame(['shared' => ['data' => 'Мої сертифікати']], $own['layout']['data'][0], 'у сторінці лишилось лише посилання');
        $global = json_decode((string) $this->db()->fetchOne('SELECT extra FROM service_page WHERE id = ?', [$sharedId]), true);
        self::assertSame('Мої сертифікати', $global['layout']['data'][0]['name']['data']);
        self::assertSame('Власні', $global['layout']['data'][0]['fields']['data']['title']['uk'], 'дані перейшли на службову сторінку');

        $again = (string) $this->http('GET', $url)->getContent();
        self::assertStringContainsString('Мої сертифікати (використано: 1)', $again, 'у списку видно кількість використань');
    }
}
