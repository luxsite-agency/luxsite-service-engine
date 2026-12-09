<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Twig;

use App\Entity\ServicePage;
use App\ServiceSite\PageSchema;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/** page_schema_enabled(), page_schema(…) — вузли JSON-LD з паку (App\ServiceSite\PageSchema); page_crumb_parent(page) — для видимих крихт паку */
final class PageSchemaExtension extends AbstractExtension
{
    public function __construct(private readonly PageSchema $schema)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('page_schema_enabled', $this->schema->enabled(...)),
            new TwigFunction('page_schema', fn (?ServicePage $page, string $locale, string $url, string $name, ?string $description, string $base): array => $this->schema->graph($page, $locale, $url, $name, $description, $base)),
            new TwigFunction('page_crumb_parent', $this->schema->crumbParent(...)),
        ];
    }
}
