<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Form;

use App\Controller\Admin\SharedBlockUrls;
use App\ServiceSite\CustomFields;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Додаткові поля запису в адмінці (app.custom_fields паку): по вузлу ExtraNodeType на кожне поле типу запису;
 * переклади текстового поля згруповані під його назвою. Значення — масив {ключ: {uk, ru}} (ExtraFieldsTrait::$extra).
 */
final class ExtraFieldsType extends AbstractType
{
    public function __construct(
        private readonly CustomFields $fields,
        #[Autowire('%app.locales%')]
        private readonly array $locales = ['uk', 'ru'],
        private readonly ?\EasyCorp\Bundle\EasyAdminBundle\Contracts\Provider\AdminContextProviderInterface $admin = null,
        private readonly ?SharedBlockUrls $urls = null,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $defs = $this->fields->definitions((string) $options['record_type']);
        // вкладки «Блоки» й «Додаткові поля» — дві форми на одну колонку extra: only = blocks | plain | all
        $blockKeys = array_column(array_filter($defs, static fn (array $d): bool => $d['type'] === 'blocks'), 'key');
        $only = (string) $options['only'];
        $stash = $options['stash'];
        if ($only !== 'all') {
            $defs = array_values(array_filter($defs, static fn (array $d): bool => ($d['type'] === 'blocks') === ($only === 'blocks')));
        }
        // назви глобальних блоків сайту редагованого запису: вибір зі списку в рядку blocks
        $entity = $this->admin?->getContext()?->getEntity()?->getInstance();
        $shared = \is_object($entity) ? $this->fields->sharedNames($entity, (string) $options['record_type']) : [];
        $usage = \is_object($entity) ? $this->fields->sharedUsage($entity, (string) $options['record_type']) : [];
        $isSharedPage = \is_object($entity) && $this->fields->isSharedPage($entity, (string) $options['record_type']);
        $usedOn = $isSharedPage ? $this->fields->sharedUsedOn($entity, (string) $options['record_type']) : [];
        if ($isSharedPage) {
            // сторінку відкривають заради блоків: admin-blocks.js перемикає на вкладку «Блоки»
            $builder->setAttribute('shared_page', true);
        }
        foreach ($defs as $def) {
            $scope = $def['categories'] !== [] ? ' (розділи: ' . implode(', ', $def['categories']) . ')' : '';
            $suffix = trim($def['suffix']['uk']);
            $help = ($suffix !== '' ? 'Без одиниці: «' . $suffix . '» допишеться сам.' : '') . ($def['filter'] ? ' Поле для фільтра списку.' : '') . $scope;
            // кожне поле — один вузол: текстові {мова: текст} (мови згруповані), решта {data: …}, вкладене будує ExtraNodeType
            $builder->add($def['key'], ExtraNodeType::class, [
                'def' => $def,
                'locales' => $this->locales,
                'shared_names' => $shared[$def['key']] ?? [],
                'shared_usage' => $usage[$def['key']] ?? [],
                'is_shared_page' => $isSharedPage,
                'shared_edit_url' => !$isSharedPage && $def['shared'] !== null && \is_object($entity) ? $this->urls?->sharedPage($def['shared']['page'], $this->fields->siteOf($entity)) : null,
                'shared_used_on' => array_map(fn (array $records): array => $this->urls?->records($records) ?? [], $usedOn[$def['key']] ?? []),
                'label' => $def['label']['uk'],
                'help' => trim($help . ($def['type'] === 'list' ? ' Повторюваний блок: кнопка «Додати» додає рядок.' : '')) ?: null,
            ]);
        }

        $builder->addModelTransformer(new CallbackTransformer(
            static fn (?array $extra): array => array_filter((array) $extra, 'is_array'),
            // назад. У масиві лишаються й ключі, яких у формі нема (мапер пише лише в поля-діти): так зберігаються
            // значення полів, прибраних з паку. Але для нелокалізованого поля в формі є лише uk, а ru з імпорту
            // лишалося б старим і /ru/ показував би його (extraValue бере ru першим) — тому ru таких полів прибираємо.
            static function (?array $flat) use ($defs, $only, $stash, $blockKeys): ?array {
                $localized = [];
                foreach ($defs as $def) {
                    $localized[$def['key']] = (bool) $def['localized'];
                }
                $extra = [];
                foreach ((array) $flat as $name => $value) {
                    if (!\is_array($value)) {
                        continue;
                    }
                    if (\array_key_exists('data', $value)) {
                        // вузол {data: …} (list, group, select…): чистка порожнього — на будь-якій глибині
                        $node = \App\ServiceSite\ExtraTree::clean($value);
                        if ($node !== null) {
                            $extra[(string) $name] = $node;
                        }
                        continue;
                    }
                    foreach ($value as $lang => $text) {
                        if ($lang === 'ru' && isset($localized[$name]) && !$localized[$name]) {
                            continue;
                        }
                        $text = trim((string) $text);
                        if ($text !== '') {
                            $extra[(string) $name][$lang] = $text;
                        }
                    }
                }

                // «Блоки» ідуть у формі першими: свої ключі лишають у stash, а форма «Додаткові поля», що пише останньою, їх підставляє
                if ($stash instanceof \ArrayObject) {
                    if ($only === 'blocks') {
                        $stash['blocks'] = array_intersect_key($extra, array_flip($blockKeys));
                    } elseif ($only === 'plain' && isset($stash['blocks'])) {
                        $extra = array_diff_key($extra, array_flip($blockKeys)) + (array) $stash['blocks'];
                    }
                }

                return $extra === [] ? null : $extra;
            },
        ));
    }

    public function finishView(\Symfony\Component\Form\FormView $view, \Symfony\Component\Form\FormInterface $form, array $options): void
    {
        // мітка для стилів admin-blocks.js: EasyAdmin ховає всі підписи всередині json-поля (.field-array)
        $view->vars['attr']['data-extra-fields'] = $form->getConfig()->getAttribute('shared_page') ? 'shared' : '1';
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => null, 'record_type' => 'item', 'required' => false, 'only' => 'all', 'stash' => null]);
        $resolver->setAllowedValues('only', ['all', 'blocks', 'plain']);
        $resolver->setAllowedValues('record_type', ['item', 'post', 'category', 'page', 'work', 'member']);
        // EasyAdmin бачить json-поле як колекцію і підмішує свої опції (allow_add,
        // entry_type тощо). Нам вони не потрібні, але без оголошення форма падає
        // з UndefinedOptionsException — сторінка редагування запису віддавала 500.
        $resolver->setDefined(['allow_add', 'allow_delete', 'delete_empty', 'entry_type', 'entry_options']);
    }
}
