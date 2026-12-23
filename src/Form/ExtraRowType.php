<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Рядок списку чи група додаткових полів: {підключ: вузол}. Кожне підполе — ExtraNodeType, а він для list/group
 * створює такі ж рядки, тож вкладеність (list у list, group у list) довільна.
 */
final class ExtraRowType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        foreach ((array) $options['fields'] as $sub) {
            $builder->add($sub['key'], ExtraNodeType::class, [
                'def' => $sub,
                'locales' => $options['locales'],
                'depth' => $options['depth'],
                'label' => $sub['label']['uk'],
                // data-field/data-show-if читає public/assets/admin-blocks.js
                'row_attr' => ['data-field' => $sub['key']] + ($sub['show_if'] !== null ? ['data-show-if' => json_encode($sub['show_if'], JSON_UNESCAPED_UNICODE)] : []),
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('fields');
        $resolver->setDefaults(['locales' => ['uk', 'ru'], 'depth' => 1, 'required' => false, 'data_class' => null, 'label' => false]);
        $resolver->setAllowedTypes('fields', 'array');
        $resolver->setAllowedTypes('depth', 'int');
    }
}
