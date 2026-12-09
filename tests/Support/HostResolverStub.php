<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use App\AdminApi\HostResolver;

/** DNS для тестів завантаження картинок: private.* — приватна адреса, решта — публічна (TEST-NET-3). */
final class HostResolverStub extends HostResolver
{
    public function resolve(string $host): array
    {
        return [str_starts_with($host, 'private.') ? '10.0.0.5' : '203.0.113.10'];
    }
}
