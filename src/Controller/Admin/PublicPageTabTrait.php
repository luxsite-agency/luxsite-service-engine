<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * Вкладка «Сторінка» запису (app.entity_pages): slug, SEO-поля, noindex. Клас-хост має властивість `locales` (app.locales).
 * Сторінка є лише у запису зі slug uk і лише коли пак задав префікс типу в app.entity_pages.
 */
trait PublicPageTabTrait
{
    /** @return iterable<\EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface> */
    private function publicPageTab(): iterable
    {
        // uk і ru є завжди, en/es — за app.locales; у кожному блоці мови йдуть поруч (по дві в рядку)
        $langs = ['uk' => 'Uk', 'ru' => 'Ru'];
        foreach (['en' => 'En', 'es' => 'Es'] as $lang => $suffix) {
            if (\in_array($lang, $this->locales, true)) {
                $langs[$lang] = $suffix;
            }
        }

        yield FormField::addTab('Сторінка', 'fa fa-globe');

        yield FormField::addFieldset('Адреса сторінки')->setHelp(
            'Є слаг uk — є окрема сторінка /<префікс>/<слаг>/ (префікс задає пак: app.entity_pages). '
            . 'Порожній слаг uk — сторінки нема. Латиниця, цифри, дефіс. ⚠️ Зміна слага ламає вже проіндексовані посилання.'
        );
        foreach ($langs as $lang => $suffix) {
            yield TextField::new('slug' . $suffix, $lang)->hideOnIndex()->setRequired(false)->setColumns(12)
                ->setHelp('uk' === $lang ? 'Основна адреса сторінки.' : 'Порожньо = як слаг uk.');
        }

        yield FormField::addFieldset('Заголовок H1')->setHelp('Порожньо — береться заголовок запису.');
        foreach ($langs as $lang => $suffix) {
            yield TextField::new('h1' . $suffix, $lang)->hideOnIndex()->setRequired(false)->setColumns(12);
        }

        yield FormField::addFieldset('Пошукова видача')->setHelp('Те, що бачать у Google: порожні поля заповнюються з назви запису й сайту.');
        foreach ($langs as $lang => $suffix) {
            yield TextField::new('metaTitle' . $suffix, $lang)->hideOnIndex()->setRequired(false)->setColumns(12)
                ->setHelp('До ~60 символів.');
        }
        foreach ($langs as $lang => $suffix) {
            yield TextareaField::new('metaDesc' . $suffix, $lang)->hideOnIndex()->setRequired(false)->setColumns(12)
                ->setNumOfRows(3)->setHelp('~150–160 символів.');
        }

        yield FormField::addFieldset('Індексація');
        yield BooleanField::new('noindex', 'Не індексувати')->hideOnIndex()->setColumns(12)
            ->setHelp('noindex, follow на сторінці й поза sitemap.xml.');
    }
}
