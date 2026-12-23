<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Form;

use App\ServiceSite\CustomFields;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Рядок поля типу blocks: тип блока, «вимкнений», мови, назва, посилання на глобальний блок і підполя обраного типу.
 * Підполя кожного типу — окремий вузол `f_<тип>`, у формі видно лише той, що відповідає вибраному типу (data-show-if,
 * public/assets/admin-blocks.js); у збережений рядок іде лише `fields` обраного типу. Рядок будує вузли тільки свого
 * (збереженого й надісланого) типу: усі типи в кожному з десятків блоків не вміщаються в час і пам'ять запиту. Усі разом
 * будують прототип колекції — звідти JS бере підполя, коли тип блока міняють, — і блоки, додані в цьому ж запиті (all_types: prototype_options діє на обох). Рядок у extra:
 * {type, disabled, langs, name, shared, fields} — усе вузли (див. CustomFields::resolveBlocks).
 */
final class ExtraBlockType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, mixed> $def */
        $def = $options['def'];
        $locales = (array) $options['locales'];
        $depth = (int) $options['depth'];
        $choices = array_map(static fn (array $t): array => ['value' => $t['key'], 'label' => $t['label']], $def['fields']);

        $meta = [
            CustomFields::normalize(['key' => 'type', 'type' => 'select', 'label' => ['uk' => 'Тип блока', 'ru' => 'Тип блока', 'en' => 'Block type'], 'options' => $choices], 'blocks', true),
            CustomFields::normalize(['key' => 'disabled', 'type' => 'checkbox', 'label' => ['uk' => 'Вимкнути блок (не показувати)', 'ru' => 'Отключить блок (не показывать)', 'en' => 'Disabled']], 'blocks', true),
            CustomFields::normalize(['key' => 'langs', 'type' => 'langs', 'label' => ['uk' => 'Мови (порожньо = усі)', 'ru' => 'Языки (пусто = все)', 'en' => 'Languages (empty = all)']], 'blocks', true),
            CustomFields::normalize(['key' => 'name', 'type' => 'string', 'label' => ['uk' => 'Назва (потрібна для глобального блока; використаний глобальний блок не перейменовуйте)', 'ru' => 'Название', 'en' => 'Name']], 'blocks', true),
        ];
        if ($def['shared'] !== null) {
            $names = array_values(array_filter((array) $options['shared_names'], 'is_string'));
            $usage = (array) $options['shared_usage'];
            $label = ['uk' => 'Глобальний блок', 'ru' => 'Глобальный блок', 'en' => 'Shared block'];
            // є службова сторінка з іменованими блоками — вибір зі списку (з кількістю використань), ні — вільна назва
            $meta[] = $names !== []
                ? CustomFields::normalize(['key' => 'shared', 'type' => 'select', 'label' => $label, 'options' => self::sharedOptions($names, $usage)], 'blocks', true)
                : CustomFields::normalize(['key' => 'shared', 'type' => 'string', 'label' => $label], 'blocks', true);
            if (!$options['is_shared_page']) {
                // дії при збереженні запису; видно лише коли доречно (show_if див. admin-blocks.js)
                $meta[] = CustomFields::normalize(['key' => 'make_shared', 'type' => 'checkbox', 'label' => ['uk' => 'Зробити глобальним: при збереженні блок (тип, назва й поля) перейде на службову сторінку, тут лишиться посилання. Назва обов\'язкова й має бути унікальною', 'ru' => 'Сделать глобальным', 'en' => 'Make shared']], 'blocks', true);
                $meta[] = CustomFields::normalize(['key' => 'make_own', 'type' => 'checkbox', 'label' => ['uk' => 'Зробити власну копію: при збереженні дані глобального блока копіюються сюди, далі він не залежить від глобального', 'ru' => 'Сделать собственную копию', 'en' => 'Make own copy']], 'blocks', true);
            }
        }
        // умови показу службових полів: make_shared лише для власного блока, make_own лише для глобального
        $showIf = ['make_shared' => ['field' => 'shared', 'empty' => true], 'make_own' => ['field' => 'shared']];
        foreach ($meta as $m) {
            $attr = ['data-field' => $m['key']];
            if (isset($showIf[$m['key']])) {
                $attr['data-show-if'] = json_encode($showIf[$m['key']]);
            }
            if ($m['key'] === 'name') {
                // кількість використань глобальних блоків: JS показує її в заголовку картки й питає підтвердження при видаленні
                $attr['data-usage'] = json_encode((object) array_map('intval', (array) $options['shared_usage']), JSON_UNESCAPED_UNICODE);
            }
            $extra = [];
            if ($m['key'] === 'shared' && \is_string($options['shared_edit_url'])) {
                // посилання видно, лише коли блок — посилання на глобальний (admin-blocks.js)
                $extra = ['help' => sprintf('<a class="blk-edit-shared link-primary text-decoration-underline" href="%s" target="_blank" rel="noopener">Редагувати глобальний блок</a>', htmlspecialchars($options['shared_edit_url'], \ENT_QUOTES)), 'help_html' => true];
            }
            $builder->add($m['key'], ExtraNodeType::class, ['def' => $m, 'locales' => $locales, 'depth' => $depth, 'label' => $m['label']['uk'], 'row_attr' => $attr] + $extra);
        }
        $types = array_column($def['fields'], 'key');
        $byType = array_column($def['fields'], null, 'key');
        /** @param FormBuilderInterface|FormInterface $to */
        $addType = static function (object $to, string $type) use ($byType, $locales, $depth): void {
            if (!isset($byType[$type]) || $to->has('f_' . $type)) {
                return;
            }
            $to->add('f_' . $type, ExtraNodeType::class, [
                'def' => ['key' => 'f_' . $type] + $byType[$type],
                'locales' => $locales,
                'depth' => $depth,
                'label' => $byType[$type]['label']['uk'],
                'row_attr' => ['data-field' => 'f_' . $type, 'data-show-if' => json_encode(['field' => 'type', 'equals' => [$type]], JSON_UNESCAPED_UNICODE)],
            ]);
        };
        if ($options['all_types']) {
            foreach ($types as $type) {
                $addType($builder, $type);
            }
        } else {
            $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $e) use ($addType): void {
                $row = $e->getData();
                if (\is_array($row)) {
                    $addType($e->getForm(), (string) ($row['type']['data'] ?? ''));
                }
            });
            $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $e) use ($addType, $types): void {
                $row = $e->getData();
                if (!\is_array($row)) {
                    return;
                }
                // обраний тип, а також підполя інших, які редактор відкривав перед тим, як передумати
                $chosen = \is_array($row['type'] ?? null) && \is_string($row['type']['data'] ?? null) ? $row['type']['data'] : '';
                foreach ($types as $type) {
                    if ($type === $chosen || isset($row['f_' . $type])) {
                        $addType($e->getForm(), $type);
                    }
                }
            });
        }
        // збережене значення, якого вже нема серед варіантів (тип прибрали з паку, глобальний блок перейменували чи
        // видалили), лишається варіантом вибору: інакше звичайне збереження форми стерло б його разом із даними блока
        $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $e) use ($meta, $types, $choices, $options, $locales, $depth): void {
            $row = $e->getData();
            if (!\is_array($row)) {
                return;
            }
            $form = $e->getForm();
            $names = array_values(array_filter((array) $options['shared_names'], 'is_string'));
            $type = (string) ($row['type']['data'] ?? '');
            $shared = (string) ($row['shared']['data'] ?? '');
            $add = static function (string $key, array $list) use ($form, $meta, $locales, $depth): void {
                $m = array_column($meta, null, 'key')[$key];
                $old = $form->get($key)->getConfig();
                $form->add($key, ExtraNodeType::class, [
                    'def' => CustomFields::normalize(['key' => $key, 'type' => 'select', 'label' => $m['label'], 'options' => $list], 'blocks', true),
                    'locales' => $locales, 'depth' => $depth, 'label' => $m['label']['uk'],
                    'row_attr' => $old->getOption('row_attr'), 'help' => $old->getOption('help'), 'help_html' => $old->getOption('help_html'),
                ]);
            };
            if ($type !== '' && !\in_array($type, $types, true)) {
                $add('type', [...$choices, ['value' => $type, 'label' => ['uk' => $type . ' — такого типу нема в паку, дані блока збережено']]]);
            }
            if ($shared !== '' && $names !== [] && !\in_array($shared, $names, true)) {
                $add('shared', [...self::sharedOptions($names, (array) $options['shared_usage']), ['value' => $shared, 'label' => ['uk' => $shared . ' — не знайдено (перейменований або видалений)']]]);
            }
        });
        if ($options['is_shared_page']) {
            // на службовій сторінці під назвою — записи, на яких стоїть блок
            $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $e) use ($options): void {
                $row = $e->getData();
                $name = \is_array($row) ? (string) ($row['name']['data'] ?? '') : '';
                if ($name === '') {
                    return;
                }
                $links = array_map(static fn (array $r): string => $r['url'] === null
                    ? htmlspecialchars($r['label'], \ENT_QUOTES)
                    : sprintf('<a href="%s">%s</a>', htmlspecialchars($r['url'], \ENT_QUOTES), htmlspecialchars($r['label'], \ENT_QUOTES)), (array) (($options['shared_used_on'])[$name] ?? []));
                $old = $e->getForm()->get('name')->getConfig();
                $e->getForm()->add('name', ExtraNodeType::class, [
                    'def' => $old->getOption('def'), 'locales' => $old->getOption('locales'), 'depth' => $old->getOption('depth'), 'label' => 'Назва глобального блока',
                    'row_attr' => $old->getOption('row_attr') + ['data-keep-visible' => '1'],
                    'help' => $links === [] ? 'Поки ніде не стоїть.' : 'Стоїть на: ' . implode(', ', $links), 'help_html' => true,
                ]);
            });
        }
        $builder->addModelTransformer(new CallbackTransformer(
            static function (mixed $row) use ($types): mixed {
                if (!\is_array($row)) {
                    return $row;
                }
                $type = (string) ($row['type']['data'] ?? '');
                // дані типу, якого нема в паку, лишаються під fields: форма їх не чіпає
                if (\in_array($type, $types, true)) {
                    if (isset($row['fields'])) {
                        $row['f_' . $type] = $row['fields'];
                    }
                    unset($row['fields']);
                }

                return $row;
            },
            static function (mixed $row) use ($types): mixed {
                if (!\is_array($row)) {
                    return $row;
                }
                $type = (string) ($row['type']['data'] ?? '');
                if (\in_array($type, $types, true)) {
                    unset($row['fields']);
                }
                foreach ($types as $t) {
                    if ($t === $type && isset($row['f_' . $t])) {
                        $row['fields'] = $row['f_' . $t];
                    }
                    unset($row['f_' . $t]);
                }

                return $row;
            },
        ));
    }

    /**
     * @param list<string>       $names
     * @param array<string, int> $usage
     *
     * @return list<array{value: string, label: array{uk: string}}>
     */
    private static function sharedOptions(array $names, array $usage): array
    {
        return array_map(static fn (string $n): array => ['value' => $n, 'label' => ['uk' => $n . ' (використано: ' . (int) ($usage[$n] ?? 0) . ')']], $names);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('def');
        $resolver->setDefaults(['shared_edit_url' => null, 'shared_used_on' => [], 'shared_names' => [], 'shared_usage' => [], 'is_shared_page' => false, 'all_types' => false, 'locales' => ['uk', 'ru'], 'depth' => 1, 'required' => false, 'data_class' => null, 'label' => false]);
        $resolver->setAllowedTypes('def', 'array');
        $resolver->setAllowedTypes('depth', 'int');
    }
}
