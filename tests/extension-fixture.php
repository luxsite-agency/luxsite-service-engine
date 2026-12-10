<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

/*
 * Розширення-фікстура в робочій копії рушія, як у релізі після bin/site deploy: CI проганяє з ним увесь набір тестів
 * (розширення не має ламати рушій). php tests/extension-fixture.php install|remove
 */

use App\Tests\Support\ExtensionFixture;

require \dirname(__DIR__) . '/vendor/autoload.php';

$root = \dirname(__DIR__);
match ($argv[1] ?? '') {
    'install' => ExtensionFixture::install($root, relative: true),
    'remove' => ExtensionFixture::remove($root),
    default => throw new InvalidArgumentException('php tests/extension-fixture.php install|remove'),
};
echo 'extension-fixture: ' . $argv[1] . " OK\n";
