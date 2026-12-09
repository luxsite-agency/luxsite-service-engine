<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;

/**
 * Розділ «Мережа» (сайти-бренди, міста) для модератора (07.12.2026): бачить і редагує лише свої сайти (межа —
 * App\Security\AdminSiteScope), а створення, видалення й поля, що міняють адреси та індексацію, — лише адміну.
 */
trait NetworkAccessTrait
{
    private function adminOnlyCreateDelete(Actions $actions): Actions
    {
        return $actions
            ->setPermission(Action::NEW, 'ROLE_ADMIN')
            ->setPermission(Action::DELETE, 'ROLE_ADMIN')
            ->setPermission(Action::BATCH_DELETE, 'ROLE_ADMIN');
    }

    /**
     * Поле лише для читання, якщо користувач не адмін: значення видно, форма його не приймає.
     *
     * @template T of FieldInterface
     *
     * @param T $field
     *
     * @return T
     */
    private function adminOnly(FieldInterface $field): FieldInterface
    {
        if (!$this->isGranted('ROLE_ADMIN')) {
            $dto = $field->getAsDto();
            $dto->setFormTypeOption('disabled', true); // ajaxEdit EasyAdmin теж відмовляє такому полю
            if ($dto->getCustomOption(BooleanField::OPTION_RENDER_AS_SWITCH) !== null) {
                $dto->setCustomOption(BooleanField::OPTION_RENDER_AS_SWITCH, false); // у списку — значок, не перемикач
            }
            $dto->setHelp(trim((string) $dto->getHelp() . ' Змінює адміністратор.'));
        }

        return $field;
    }
}
