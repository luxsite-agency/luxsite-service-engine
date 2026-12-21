<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Form\ExtraFieldsType;
use App\ServiceSite\CustomFields;
use Doctrine\ORM\EntityManagerInterface;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;

/**
 * Вкладки додаткових полів запису (app.custom_fields): «Блоки» (поля типу blocks) окремо від «Додаткові поля».
 * Обидві форми пишуть в одну колонку extra, тож «Блоки» стоять першими й передають свої значення другій через stash.
 * Контролер має властивість $customFields (CustomFields).
 */
trait ExtraTabsTrait
{
    public function persistEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $this->applyBlockActions($entityInstance);
        parent::persistEntity($entityManager, $entityInstance);
    }

    public function updateEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        $this->applyBlockActions($entityInstance);
        parent::updateEntity($entityManager, $entityInstance);
    }

    /** «Зробити глобальним» / «Зробити власну копію» у блоках запису (CustomFields::applyBlockActions); про результат — повідомлення. */
    private function applyBlockActions(object $entity): void
    {
        $type = CustomFields::typeOf($entity);
        if ($type === null || !$this->customFields->has($type)) {
            return;
        }
        foreach ($this->customFields->applyBlockActions($entity, $type) as [$level, $text]) {
            $this->addFlash($level, $text);
        }
    }

    /** @return iterable<\EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface> */
    private function extraTabs(string $recordType, string $help): iterable
    {
        $defs = $this->customFields->definitions($recordType);
        $blocks = array_filter($defs, static fn (array $d): bool => $d['type'] === 'blocks');
        $plain = array_filter($defs, static fn (array $d): bool => $d['type'] !== 'blocks');
        $stash = new \ArrayObject();

        if ($blocks !== []) {
            yield FormField::addTab('Блоки', 'fa fa-cubes');
            yield Field::new('extra', false)->hideOnIndex()->setColumns(12)->setFormType(ExtraFieldsType::class)
                ->setFormTypeOptions(['record_type' => $recordType, 'only' => 'blocks', 'stash' => $stash])
                ->setHelp('Блоки сторінки: додати, вимкнути, переставити. Типи блоків задає пак (app.custom_fields.' . $recordType . ').');
        }
        if ($plain !== []) {
            yield FormField::addTab('Додаткові поля', 'fa fa-list');
            // коли блоків нема, це та сама єдина форма, що й раніше
            yield Field::new($blocks === [] ? 'extra' : 'extraPlain', 'Додаткові поля')->hideOnIndex()->setColumns(12)->setFormType(ExtraFieldsType::class)
                ->setFormTypeOptions(['record_type' => $recordType, 'only' => $blocks === [] ? 'all' : 'plain', 'stash' => $stash] + ($blocks === [] ? [] : ['property_path' => 'extra']))
                ->setHelp($help);
        }
    }
}
