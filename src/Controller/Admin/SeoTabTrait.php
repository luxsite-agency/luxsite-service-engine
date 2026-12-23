<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/** Вкладка «SEO», однакова в усіх формах. Клас-хост має властивість `locales` (app.locales). */
trait SeoTabTrait
{
    /**
     * Мови полів запису: uk і ru є завжди, en/es — за app.locales.
     *
     * @return array<string, string> мова => суфікс властивості
     */
    private function formLangs(): array
    {
        $langs = ['uk' => 'Uk', 'ru' => 'Ru'];
        foreach (['en' => 'En', 'es' => 'Es'] as $lang => $suffix) {
            if (\in_array($lang, $this->locales, true)) {
                $langs[$lang] = $suffix;
            }
        }

        return $langs;
    }

    /**
     * Свій H1 запису: вкладка «Сторінка» (app.entity_pages) або «Основне» після назви.
     *
     * @param array<string, string> $langs
     *
     * @return iterable<\EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface>
     */
    private function h1Fields(array $langs): iterable
    {
        foreach ($langs as $lang => $suffix) {
            yield TextField::new('h1' . $suffix, 'Заголовок H1 ' . $lang)->hideOnIndex()->setRequired(false)
                ->setHelp('uk' === $lang ? 'Порожньо — береться заголовок запису.' : '');
        }
    }

    /**
     * @param string                     $titleNote що береться, коли поле порожнє (своє в кожного типу запису)
     * @param array<string, string>|null $langs     коли запис має не всі мови з formLangs()
     *
     * @return iterable<\EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface>
     */
    private function seoTab(string $titleNote = '', string $descNote = '', string $tabHelp = '', ?array $langs = null): iterable
    {
        $langs ??= $this->formLangs();
        $tab = AdminTabs::seo();
        yield $tabHelp === '' ? $tab : $tab->setHelp($tabHelp);
        foreach ($langs as $lang => $suffix) {
            yield TextField::new('metaTitle' . $suffix, 'Meta title ' . $lang)->hideOnIndex()->setRequired(false)
                ->setHelp('uk' === $lang ? 'До ~60 символів' . $titleNote : '');
        }
        foreach ($langs as $lang => $suffix) {
            yield TextareaField::new('metaDesc' . $suffix, 'Meta description ' . $lang)->hideOnIndex()->setRequired(false)
                ->setNumOfRows(3)->setHelp('uk' === $lang ? '~150-160 символів' . $descNote : '');
        }
    }
}
