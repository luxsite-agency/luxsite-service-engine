<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;

/**
 * Спільні вкладки форм адмінки: їхні назви й іконки лише тут (унікальні для однієї форми вкладки лишаються в контролері). Порядок у формі: «Основне», тексти/фото, «FAQ», «Блоки»,
 * «Додаткові поля», «Зв'язки», «Сторінка», «SEO».
 */
final class AdminTabs
{
    public static function main(): FormField
    {
        return FormField::addTab('Основне', 'fa fa-gear');
    }

    public static function texts(): FormField
    {
        return FormField::addTab('Тексти', 'fa fa-align-left');
    }

    public static function faq(): FormField
    {
        return FormField::addTab('FAQ', 'fa fa-circle-question');
    }

    public static function blocks(): FormField
    {
        return FormField::addTab('Блоки', 'fa fa-cubes');
    }

    public static function extra(): FormField
    {
        return FormField::addTab('Додаткові поля', 'fa fa-list');
    }

    public static function relations(): FormField
    {
        return FormField::addTab('Зв\'язки', 'fa fa-link');
    }

    public static function page(): FormField
    {
        return FormField::addTab('Сторінка', 'fa fa-globe');
    }

    public static function seo(): FormField
    {
        return FormField::addTab('SEO', 'fa fa-magnifying-glass');
    }
}
