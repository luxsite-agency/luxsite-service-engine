<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Form;

use App\ServiceSite\CustomFields;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Рядок поля типу blocks: тип блока, «вимкнений», мови, назва, посилання на глобальний блок і підполя обраного типу.
 * Підполя кожного типу — окремий вузол `f_<тип>`, у формі видно лише той, що відповідає вибраному типу (data-show-if,
 * public/assets/admin-blocks.js); у збережений рядок іде лише `fields` обраного типу. Рядок у extra:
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
            $label = ['uk' => 'Глобальний блок: оберіть зі списку, щоб показати спільний блок (порожньо = власний блок)', 'ru' => 'Глобальный блок', 'en' => 'Shared block'];
            // є службова сторінка з іменованими блоками — вибір зі списку (з кількістю використань), ні — вільна назва
            $meta[] = $names !== []
                ? CustomFields::normalize(['key' => 'shared', 'type' => 'select', 'label' => $label, 'options' => array_map(static fn (string $n): array => ['value' => $n, 'label' => ['uk' => $n . ' (використано: ' . (int) ($usage[$n] ?? 0) . ')']], $names)], 'blocks', true)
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
            $builder->add($m['key'], ExtraNodeType::class, ['def' => $m, 'locales' => $locales, 'depth' => $depth, 'label' => $m['label']['uk'], 'row_attr' => $attr]);
        }
        foreach ($def['fields'] as $t) {
            $builder->add('f_' . $t['key'], ExtraNodeType::class, [
                'def' => ['key' => 'f_' . $t['key']] + $t,
                'locales' => $locales,
                'depth' => $depth,
                'label' => $t['label']['uk'],
                'row_attr' => ['data-field' => 'f_' . $t['key'], 'data-show-if' => json_encode(['field' => 'type', 'equals' => [$t['key']]], JSON_UNESCAPED_UNICODE)],
            ]);
        }

        $types = array_column($def['fields'], 'key');
        $builder->addModelTransformer(new CallbackTransformer(
            static function (mixed $row) use ($types): mixed {
                if (!\is_array($row)) {
                    return $row;
                }
                $type = (string) ($row['type']['data'] ?? '');
                if (isset($row['fields']) && \in_array($type, $types, true)) {
                    $row['f_' . $type] = $row['fields'];
                }
                unset($row['fields']);

                return $row;
            },
            static function (mixed $row) use ($types): mixed {
                if (!\is_array($row)) {
                    return $row;
                }
                $type = (string) ($row['type']['data'] ?? '');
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

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('def');
        $resolver->setDefaults(['shared_names' => [], 'shared_usage' => [], 'is_shared_page' => false, 'locales' => ['uk', 'ru'], 'depth' => 1, 'required' => false, 'data_class' => null, 'label' => false]);
        $resolver->setAllowedTypes('def', 'array');
        $resolver->setAllowedTypes('depth', 'int');
    }
}
