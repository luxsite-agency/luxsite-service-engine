<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

/*
 * Окремий процес PHP для SiteExtensionsTest: ядро з розширенням-фікстурою так, як його запускає веб-сервер.
 *   php tests/Support/extension-handle.php <тека з config/site/extensions.php> boot    — прогріти кеш (як deploy: cache:clear)
 *   php tests/Support/extension-handle.php <тека> handle                               — перший запит без boot(), як під FPM
 * У процесі тестів клас бандла вже завантажений попередніми тестами, тому веб-шлях перевіряється лише в чистому процесі.
 */

use App\Tests\Support\ExtensionKernel;
use Symfony\Component\HttpFoundation\Request;

require \dirname(__DIR__) . '/bootstrap.php';

ExtensionKernel::$root = $argv[1] ?? '';
$kernel = new ExtensionKernel('test', false);
if (($argv[2] ?? '') === 'boot') {
    $kernel->boot();
    echo "booted\n";
    exit(0);
}
// HttpKernel::handle() на незавантаженому ядрі йде через preBoot(), а не boot(): список бандлів береться з кешу
$response = $kernel->handle(Request::create('http://extension-handle.test/__no-such-page__/'));
echo 'status ' . $response->getStatusCode() . ' bundles ' . implode(',', array_keys($kernel->getBundles())) . "\n";
