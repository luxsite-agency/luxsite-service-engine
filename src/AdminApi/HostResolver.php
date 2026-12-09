<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\AdminApi;

/** Усі адреси хоста (A, AAAA) для ImageFetcher; окремий клас, щоб тести не ходили в DNS. */
class HostResolver
{
    /** @return list<string> порожньо — хост не резолвиться */
    public function resolve(string $host): array
    {
        $ips = [];
        // на невдачі обидві функції віддають false ((array) false = [false] → TypeError), тому ?: []
        foreach (@dns_get_record($host, \DNS_A | \DNS_AAAA) ?: [] as $rec) {
            if (isset($rec['ip'])) {
                $ips[] = $rec['ip'];
            } elseif (isset($rec['ipv6'])) {
                $ips[] = $rec['ipv6'];
            }
        }
        if ($ips === []) {
            foreach (@gethostbynamel($host) ?: [] as $ip) {
                $ips[] = $ip;
            }
        }

        return array_values(array_unique($ips));
    }
}
