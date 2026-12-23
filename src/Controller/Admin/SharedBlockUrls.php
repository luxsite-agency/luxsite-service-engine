<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServiceCategory;
use App\Entity\ServiceItem;
use App\Entity\ServicePage;
use App\Entity\ServicePost;
use App\Entity\ServiceSite;
use App\Entity\ServiceTeamMember;
use App\Entity\ServiceWork;
use App\ServiceSite\Relations;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Router\AdminUrlGeneratorInterface;

/** Адреси адмінки для глобальних блоків: службова сторінка з ними й записи, на яких блок стоїть. */
final class SharedBlockUrls
{
    private const array CONTROLLERS = [
        ServiceItem::class => ServiceItemCrudController::class,
        ServiceCategory::class => ServiceCategoryCrudController::class,
        ServicePage::class => ServicePageCrudController::class,
        ServicePost::class => ServicePostCrudController::class,
        ServiceWork::class => ServiceWorkCrudController::class,
        ServiceTeamMember::class => ServiceTeamMemberCrudController::class,
    ];

    public function __construct(
        private readonly AdminUrlGeneratorInterface $urls,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /** Редагування службової сторінки сайту; null — сторінки нема. */
    public function sharedPage(string $slug, ?ServiceSite $site): ?string
    {
        $page = $site?->getId() === null ? null : $this->em->getRepository(ServicePage::class)->findOneBy(['site' => $site, 'slugUk' => $slug]);

        return $page === null ? null : $this->edit(ServicePageCrudController::class, (int) $page->getId());
    }

    /**
     * @param list<object> $records
     *
     * @return list<array{label: string, url: ?string}>
     */
    public function records(array $records): array
    {
        $out = [];
        foreach ($records as $record) {
            $controller = null;
            foreach (self::CONTROLLERS as $class => $c) {
                if ($record instanceof $class) {
                    $controller = $c;
                }
            }
            $out[] = ['label' => Relations::recordLabel($record), 'url' => $controller === null ? null : $this->edit($controller, (int) $record->getId())];
        }

        return $out;
    }

    private function edit(string $controller, int $id): string
    {
        return $this->urls->unsetAll()->setController($controller)->setAction('edit')->setEntityId($id)->generateUrl();
    }
}
