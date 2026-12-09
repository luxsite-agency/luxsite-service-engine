<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

/** Без app.site_receiver у паку адрес /__lead і /__visit на сайті нема — 404, у БД нічого */
final class SiteReceiverOffTest extends SeoTestCase
{
    public function testReceiverIsOffByDefault(): void
    {
        $count = fn (): int => (int) $this->db()->fetchOne('SELECT COUNT(*) FROM service_lead WHERE city_id = ?', [$this->apexCityId]);
        $before = $count();
        foreach (['/__lead', '/__visit'] as $path) {
            foreach (['GET', 'POST'] as $method) {
                $r = $this->http($method, 'https://' . $this->apex . $path, ['name' => 'A', 'phone' => '+1 212 555 0100'], ['HTTP_ORIGIN' => 'https://' . $this->apex]);
                self::assertSame(404, $r->getStatusCode(), $method . ' ' . $path);
            }
        }
        self::assertSame($before, $count());
    }
}
