<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;

/**
 * Вкладки «Сторінка» і «SEO» запису (app.entity_pages): slug, H1, noindex, meta. Клас-хост має властивість `locales`
 * (app.locales). Сторінка є лише у запису зі slug uk і лише коли пак задав префікс типу в app.entity_pages.
 */
trait PublicPageTabTrait
{
    use SeoTabTrait;

    /** @return iterable<\EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface> */
    private function publicPageTab(): iterable
    {
        $langs = $this->formLangs();

        yield AdminTabs::page();

        foreach ($langs as $lang => $suffix) {
            yield TextField::new('slug' . $suffix, 'Адреса сторінки ' . $lang)->hideOnIndex()->setRequired(false)
                ->setHelp('uk' === $lang
                    ? 'Є слаг uk — є окрема сторінка /<префікс>/<слаг>/ (префікс задає пак: app.entity_pages). '
                        . 'Порожній слаг uk — сторінки нема. Латиниця, цифри, дефіс. ⚠️ Зміна слага ламає вже проіндексовані посилання. '
                        . 'Основна адреса сторінки.'
                    : 'Порожньо = як слаг uk.');
        }
        yield from $this->h1Fields($langs);

        yield FormField::addFieldset('Індексація');
        yield BooleanField::new('noindex', 'Не індексувати')->hideOnIndex()->setColumns(12)
            ->setHelp('noindex, follow на сторінці й поза sitemap.xml.');

        yield from $this->seoTab(tabHelp: 'Те, що бачать у Google: порожні поля заповнюються з назви запису й сайту.');
    }
}
