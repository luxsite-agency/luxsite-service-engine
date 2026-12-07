<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Validator;

use Symfony\Component\Validator\Constraint;

/** Сторінка app.pages разом із дочірніми — не глибше ServicePage::MAX_DEPTH, без циклу в батьках */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class PageDepth extends Constraint
{
    public function getTargets(): string
    {
        return self::CLASS_CONSTRAINT;
    }
}
