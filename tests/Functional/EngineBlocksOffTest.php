<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\BarePackKernel;

/** Пак перекрив блоки порожніми — ні скриптів рушія, ні плаваючої кнопки, ні модальної форми; <main> з id паку; решта на місці */
final class EngineBlocksOffTest extends EngineBlocksTest
{
    protected static function getKernelClass(): string
    {
        return BarePackKernel::class;
    }

    public function testEngineScriptsAndLeadWidgetByDefault(): void
    {
        foreach (['/', '/contacts/'] as $path) {
            $html = $this->page($path);
            foreach (self::MARKERS as $marker => $what) {
                self::assertStringNotContainsString($marker, $html, $path . ': ' . $what);
            }
            self::assertStringContainsString('<main id="main">', $html, $path . ': атрибути <main> з паку (ціль посилання «до змісту»)');
        }
    }
}
