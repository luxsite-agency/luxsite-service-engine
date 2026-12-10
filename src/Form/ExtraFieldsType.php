<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Form;

use App\ServiceSite\CustomFields;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Додаткові поля запису в адмінці (app.custom_fields паку): по текстовому полю на кожне поле типу запису,
 * для localized — пара uk/ru. Значення — масив {ключ: {uk, ru}} (ExtraFieldsTrait::$extra).
 */
final class ExtraFieldsType extends AbstractType
{
    public function __construct(
        private readonly CustomFields $fields,
        #[Autowire('%app.locales%')]
        private readonly array $locales = ['uk', 'ru'],
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $defs = $this->fields->definitions((string) $options['record_type']);
        foreach ($defs as $def) {
            $scope = $def['categories'] !== [] ? ' (розділи: ' . implode(', ', $def['categories']) . ')' : '';
            $suffix = trim($def['suffix']['uk']);
            $help = ($suffix !== '' ? 'Без одиниці: «' . $suffix . '» допишеться сам.' : '') . ($def['filter'] ? ' Поле для фільтра списку.' : '') . $scope;
            if (!\in_array($def['type'], CustomFields::LANG_TYPES, true)) {
                // select, url, number, checkbox, image, file, gallery, link, group, list: один вузол {data: …}, вкладене будує ExtraNodeType
                $builder->add($def['key'], ExtraNodeType::class, [
                    'def' => $def,
                    'locales' => $this->locales,
                    'label' => $def['label']['uk'],
                    'help' => trim($help . ($def['type'] === 'list' ? ' Повторюваний блок: кнопка «Додати» додає рядок.' : '')) ?: null,
                ]);
                continue;
            }
            $builder->add($def['key'] . '__uk', ExtraNodeType::leafType($def['type']), ['help' => trim($help) ?: null] + ExtraNodeType::leafOptions($def, 'uk', $def['localized']));
            if ($def['localized']) {
                $builder->add($def['key'] . '__ru', ExtraNodeType::leafType($def['type']), ExtraNodeType::leafOptions($def, 'ru', true));
            }
            foreach (array_intersect(\App\ServiceSite\SiteLocales::OWN_CONTENT, $this->locales) as $l) {
                $builder->add($def['key'] . '__' . $l, ExtraNodeType::leafType($def['type']), ExtraNodeType::leafOptions($def, $l, true));
            }
        }

        $builder->addModelTransformer(new CallbackTransformer(
            // {key: {uk, ru}} → {key__uk, key__ru}
            static function (?array $extra): array {
                $flat = [];
                foreach ((array) $extra as $key => $langs) {
                    if (\is_array($langs) && \array_key_exists('data', $langs)) {
                        $flat[(string) $key] = $langs;
                        continue;
                    }
                    foreach ((array) $langs as $lang => $value) {
                        $flat[$key . '__' . $lang] = (string) $value;
                    }
                }

                return $flat;
            },
            // назад. У масиві лишаються й ключі, яких у формі нема (мапер пише лише в поля-діти): так зберігаються
            // значення полів, прибраних з паку. Але для нелокалізованого поля в формі є лише __uk, а ru з імпорту
            // лишалося б старим і /ru/ показував би його (extraValue бере ru першим) — тому ru таких полів прибираємо.
            static function (?array $flat) use ($defs): ?array {
                $localized = [];
                foreach ($defs as $def) {
                    $localized[$def['key']] = (bool) $def['localized'];
                }
                $extra = [];
                foreach ((array) $flat as $name => $value) {
                    if (!str_contains((string) $name, '__')) {
                        // вузол {data: …} (list, group, select…): чистка порожнього — на будь-якій глибині
                        $node = \is_array($value) ? \App\ServiceSite\ExtraTree::clean($value) : null;
                        if ($node !== null) {
                            $extra[(string) $name] = $node;
                        }
                        continue;
                    }
                    [$key, $lang] = explode('__', (string) $name, 2);
                    if ($lang === 'ru' && isset($localized[$key]) && !$localized[$key]) {
                        continue;
                    }
                    $value = trim((string) $value);
                    if ($value !== '') {
                        $extra[$key][$lang] = $value;
                    }
                }

                return $extra === [] ? null : $extra;
            },
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'record_type' => 'item', 'required' => false]);
        $resolver->setAllowedValues('record_type', ['item', 'post', 'category', 'page', 'work', 'member']);
        // EasyAdmin бачить json-поле як колекцію і підмішує свої опції (allow_add,
        // entry_type тощо). Нам вони не потрібні, але без оголошення форма падає
        // з UndefinedOptionsException — сторінка редагування запису віддавала 500.
        $resolver->setDefined(['allow_add', 'allow_delete', 'delete_empty', 'entry_type', 'entry_options']);
    }
}
