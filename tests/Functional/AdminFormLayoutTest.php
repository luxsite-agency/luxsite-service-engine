<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceTeamMember;
use App\Entity\ServiceWork;

/** Один вигляд форм адмінки: назви колонок списку, назви блоків без повторів, підказки, однакова вкладка «SEO» в кінці. */
final class AdminFormLayoutTest extends SeoTestCase
{
    public function testListColumnsKeepOwnNames(): void
    {
        $this->login($this->adminHost, $this->adminEmail, $this->password);

        foreach (['service-category' => 'Назва ru', 'service-item' => 'Назва ru', 'service-district' => 'Назва ru', 'service-post' => 'Заголовок ru'] as $crud => $column) {
            $xpath = $this->page($crud);
            $heads = [];
            foreach ($xpath->query('//table//thead//th[@data-column]') ?: [] as $th) {
                $heads[] = trim((string) preg_replace('~\s+~u', ' ', $th->textContent));
            }
            self::assertContains($column, $heads, $crud);
            self::assertSame([], preg_grep('~^(uk|ru)$|^Meta ~u', $heads), $crud . ': колонка взяла чужу назву');
        }
    }

    public function testBlocksAreUniqueHintsKeptAndSeoTabIsLast(): void
    {
        $member = (new ServiceTeamMember())->setCity($this->city($this->apexCityId))->setNameUk('Анна');
        $work = (new ServiceWork())->setTitleUk('Крісло');
        $this->em()->persist($member);
        $this->em()->persist($work);
        $this->em()->flush();
        $pages = [
            'service-team-member/' . $member->getId() . '/edit',
            'service-work/' . $work->getId() . '/edit',
            'service-category/' . $this->categoryId . '/edit',
            'service-item/' . $this->itemId . '/edit',
            'service-district/' . $this->districtId . '/edit',
            'service-post/' . $this->postId . '/edit',
        ];
        $this->login($this->adminHost, $this->adminEmail, $this->password);

        foreach ($pages as $path) {
            $xpath = $this->page($path);
            $panes = [];
            foreach ($xpath->query('//div[contains(concat(" ", @class, " "), " tab-pane ")]') ?: [] as $pane) {
                $titles = [];
                foreach ($xpath->query('.//*[contains(@class, "form-fieldset-title-content")]', $pane) ?: [] as $title) {
                    $titles[] = trim($title->textContent);
                }
                self::assertSame(array_values(array_unique($titles)), $titles, $path . ': блоки з однаковою назвою');
                $panes[] = $titles;
            }
            self::assertSame(['Meta title', 'Meta description'], end($panes), $path . ': вкладка «SEO» остання й однакова');
            $text = (string) $xpath->document->textContent;
            self::assertStringContainsString('До ~60 символів', $text, $path);
            self::assertStringContainsString('~150-160 символів', $text, $path);
            if (str_starts_with($path, 'service-team-member') || str_starts_with($path, 'service-work')) {
                self::assertStringContainsString('Зміна слага ламає', $text, $path);
                self::assertStringContainsString('Те, що бачать у Google', $text, $path);
            }
        }
        $this->em()->clear();
        $this->db()->executeStatement('DELETE FROM service_work WHERE id = ?', [$work->getId()]);
    }

    private function page(string $path): \DOMXPath
    {
        $response = $this->http('GET', 'https://' . $this->adminHost . '/admin/' . $path);
        self::assertSame(200, $response->getStatusCode(), $path);
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $response->getContent());

        return new \DOMXPath($doc);
    }
}
