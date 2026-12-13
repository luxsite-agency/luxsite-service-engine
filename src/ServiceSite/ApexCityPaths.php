<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceCity;
use App\Entity\ServiceSite;
use App\Repository\ServiceCityRepository;

final class ApexCityPaths
{
    public function __construct(private readonly ServiceCityRepository $cities)
    {
    }

    public function cityForPath(ServiceSite $site, string $path): ?ServiceCity
    {
        $segment = explode('/', substr($path, 1), 2)[0];
        if (!str_starts_with($path, '/') || $segment === '') {
            return null;
        }
        $city = $this->cities->findActiveOnApexPath($site, $segment);

        return $city?->getApexPath() === $segment ? $city : null;
    }
}
