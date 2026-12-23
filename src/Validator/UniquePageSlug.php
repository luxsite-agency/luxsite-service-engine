<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/**
 * Адреса сторінки запису (app.entity_pages) унікальна там, де вона відкривається: у місті запису, а запис без міста —
 * у всіх містах. Порожній слаг мови = слаг uk, тому порівнюються адреси, а не окремі поля.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class UniquePageSlug extends Constraint
{
    public string $message = 'Адреса «{{ slug }}» уже зайнята записом «{{ other }}».';

    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
