<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Doctrine;

use App\ServiceSite\RelationManager;
use App\ServiceSite\Relations;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * Зв'язки app.relations живуть у поліморфній таблиці без зовнішніх ключів, тож БД сама їх не чистить:
 * - onFlush запам'ятовує записи, що видаляються (після видалення id у сутності вже null);
 * - postFlush прибирає їхні зв'язки й записує те, що адмінка чи API підготували через RelationManager::stage()
 *   (у нового запису id з'являється лише після flush).
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
final class RelationsListener
{
    /** @var list<array{string, int}> */
    private array $removed = [];

    public function __construct(private readonly RelationManager $relations)
    {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        foreach ($args->getObjectManager()->getUnitOfWork()->getScheduledEntityDeletions() as $entity) {
            $type = Relations::typeOf($entity);
            if ($type !== null && method_exists($entity, 'getId') && $entity->getId() !== null) {
                $this->removed[] = [$type, (int) $entity->getId()];
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $removed = $this->removed;
        $this->removed = [];
        foreach ($removed as [$type, $id]) {
            $this->relations->forget($type, $id);
        }
        $this->relations->writePending();
    }
}
