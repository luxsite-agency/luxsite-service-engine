<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceCity;
use App\Entity\ServiceSite;
use App\Repository\ServiceCityRepository;

/**
 * Місто, що переїхало з піддомену на апекс (ServiceCity.apexPath): розділ /<apexPath>/ основного домену (ru — /ru/<apexPath>/).
 * За шляхом сторінки визначає місто розділу — для заявки зі сторінки й для шапки (телефон, перемикач міст).
 */
final class ApexCityPaths
{
    public function __construct(private readonly ServiceCityRepository $cities, private readonly SiteLocales $locales)
    {
    }

    public function cityForPath(ServiceSite $site, string $path): ?ServiceCity
    {
        $locale = $this->locales->ofPath($path);
        if ($locale !== $this->locales->default()) {
            $path = substr($path, strlen($locale) + 1);
        }

        $segment = explode('/', ltrim($path, '/'))[0];

        return $segment === '' ? null : $this->cities->findActiveOnApexPath($site, $segment);
    }
}
