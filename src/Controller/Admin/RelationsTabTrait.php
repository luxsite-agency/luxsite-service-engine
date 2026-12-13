<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServicePage;
use App\Form\RelationsType;
use App\ServiceSite\RelationManager;
use App\ServiceSite\Relations;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Вкладка «Зв'язки» у CRUD запису (app.relations паку): з'являється, коли для типу запису є хоч один прямий чи зворотний
 * зв'язок. Підключення в configureFields: `yield from $this->relationsTab('post');`.
 */
trait RelationsTabTrait
{
    private ?RelationManager $relationManager = null;

    #[Required]
    public function setRelationManager(RelationManager $relationManager): void
    {
        $this->relationManager = $relationManager;
    }

    /** @return iterable<FormField|Field> */
    protected function relationsTab(string $type, bool $tab = true): iterable
    {
        $record = $this->getContext()?->getEntity()->getInstance();
        if ($this->relationManager === null || !\is_object($record) || Relations::typeOf($record) !== $type) {
            return;
        }
        $relations = $this->relationManager->relations();
        $parentSlug = $record instanceof ServicePage ? $record->getParent()?->getSlugUk() : null;
        if ($relations->forward($type, $parentSlug) === [] && $relations->reverse($type) === []) {
            return;
        }

        yield $tab ? FormField::addTab('Зв\'язки', 'fa fa-link') : FormField::addFieldset('Зв\'язки');
        yield Field::new('relations', 'Зв\'язки')->onlyOnForms()->setFormType(RelationsType::class)
            ->setFormTypeOption('record', $record)
            ->setFormTypeOption('mapped', false)
            ->setFormTypeOption('label', false)
            ->setHelp('Зв\'язки між записами задає пак сайту (app.relations).');
    }
}
