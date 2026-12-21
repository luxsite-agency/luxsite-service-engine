<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Form;

use App\ServiceSite\CustomFields;
use App\ServiceSite\SiteLocales;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Вузол додаткового поля (ExtraTree): текстові типи — {мова: текст}, решта — {data: значення|структура}.
 * Форма `data` для list/group/link/gallery будується вкладеними ExtraRowType/ExtraMediaType, тож вкладеність довільна.
 * Опції: def — опис поля (CustomFields::normalize), locales — app.locales, depth — глибина (імена прототипів колекцій).
 */
final class ExtraNodeType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, mixed> $def */
        $def = $options['def'];
        $locales = (array) $options['locales'];
        $depth = (int) $options['depth'];

        if (\in_array($def['type'], CustomFields::LANG_TYPES, true)) {
            foreach (self::langs($def, $locales) as $lang) {
                $builder->add($lang, self::leafType($def['type']), self::leafOptions($def, $lang, $lang !== 'uk' || $def['localized']));
            }

            return;
        }

        $common = ['label' => false, 'required' => false];
        if ($def['localized'] && \in_array($def['type'], CustomFields::LOCALIZABLE_TYPES, true)) {
            // окреме значення на мову: {data: {uk: вузол, ru: вузол…}}, кожна мова — звичайний вузол цього ж поля без localized
            $perLang = [];
            foreach (self::langs($def, $locales) as $lang) {
                $perLang[] = ['key' => $lang, 'localized' => false, 'show_if' => null, 'label' => ['uk' => $def['label']['uk'] . ' (' . $lang . ')'] + $def['label']] + $def;
            }
            $builder->add('data', ExtraRowType::class, $common + ['fields' => $perLang, 'locales' => $locales, 'depth' => $depth + 1]);
            // значення, збережене до localized: true (одне на всі мови), показуємо як uk
            $builder->get('data')->addModelTransformer(new CallbackTransformer(
                static fn (mixed $v): mixed => $v === null || CustomFields::isLangMap($v) ? $v : ['uk' => ['data' => $v]],
                static fn (mixed $v): mixed => $v,
            ));

            return;
        }
        switch ($def['type']) {
            case 'select':
                $choices = [];
                foreach ($def['options'] as $o) {
                    $choices[$o['label']['uk']] = $o['value'];
                }
                $builder->add('data', ChoiceType::class, $common + ['choices' => $choices, 'placeholder' => '—']);
                break;
            case 'string':
                $builder->add('data', TextType::class, $common);
                break;
            case 'url':
                // не UrlType: його <input type="url"> браузер приймає лише з протоколом, а тут і /шлях
                $builder->add('data', TextType::class, $common + ['attr' => ['inputmode' => 'url', 'placeholder' => '/шлях або https://…']]);
                break;
            case 'number':
                $builder->add('data', TextType::class, $common + ['attr' => ['inputmode' => 'decimal']]);
                break;
            case 'checkbox':
                $builder->add('data', CheckboxType::class, $common);
                $builder->get('data')->addModelTransformer(new CallbackTransformer(
                    static fn (mixed $v): bool => $v === '1' || $v === 1 || $v === true,
                    static fn (mixed $v): ?string => $v ? '1' : null,
                ));
                break;
            case 'image':
            case 'file':
                $builder->add('data', ExtraMediaType::class, $common + ['image_only' => $def['type'] === 'image']);
                break;
            case 'gallery':
                $builder->add('data', CollectionType::class, $common + [
                    'entry_type' => ExtraMediaType::class,
                    'entry_options' => ['image_only' => true, 'label' => false],
                    'allow_add' => true,
                    'allow_delete' => true,
                    'prototype_name' => '__img' . $depth . '__',
                    'by_reference' => false,
                ]);
                break;
            case 'group':
            case 'link':
                $builder->add('data', ExtraRowType::class, $common + ['fields' => $def['fields'], 'locales' => $locales, 'depth' => $depth + 1]);
                break;
            case 'langs':
                $choices = [];
                foreach (array_unique(['uk', ...array_intersect(['ru', 'en', 'es'], $locales)]) as $l) {
                    $choices[$l] = $l;
                }
                $builder->add('data', ChoiceType::class, $common + ['choices' => $choices, 'multiple' => true, 'expanded' => true]);
                break;
            case 'blocks':
                $builder->add('data', CollectionType::class, $common + [
                    'entry_type' => ExtraBlockType::class,
                    'entry_options' => ['def' => $def, 'locales' => $locales, 'depth' => $depth + 1, 'label' => false, 'shared_names' => (array) $options['shared_names'], 'shared_usage' => (array) $options['shared_usage'], 'is_shared_page' => (bool) $options['is_shared_page']],
                    'allow_add' => true,
                    'allow_delete' => true,
                    'prototype_name' => '__blk' . $depth . '__',
                    'by_reference' => false,
                ]);
                break;
            case 'list':
                $builder->add('data', CollectionType::class, $common + [
                    'entry_type' => ExtraRowType::class,
                    'entry_options' => ['fields' => $def['fields'], 'locales' => $locales, 'depth' => $depth + 1, 'label' => false],
                    'allow_add' => true,
                    'allow_delete' => true,
                    'prototype_name' => '__row' . $depth . '__',
                    'by_reference' => false,
                ]);
                break;
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('def');
        $resolver->setDefaults(['shared_names' => [], 'shared_usage' => [], 'is_shared_page' => false, 'locales' => ['uk', 'ru'], 'depth' => 0, 'required' => false, 'label' => false]);
        $resolver->setAllowedTypes('def', 'array');
        $resolver->setAllowedTypes('depth', 'int');
    }

    /** Мови полів форми текстового типу: uk; ru, коли localized; en/es з app.locales (як було в ExtraFieldsType). @return list<string> */
    public static function langs(array $def, array $locales): array
    {
        $langs = ['uk'];
        if ($def['localized']) {
            $langs[] = 'ru';
        }
        foreach (array_intersect(SiteLocales::OWN_CONTENT, $locales) as $l) {
            $langs[] = $l;
        }

        return $langs;
    }

    /** @return class-string */
    public static function leafType(string $type): string
    {
        return match ($type) {
            'textarea' => TextareaType::class,
            'html' => HtmlSourceType::class,
            default => TextType::class,
        };
    }

    /** @return array<string, mixed> */
    public static function leafOptions(array $def, string $lang, bool $withLangLabel): array
    {
        $opts = ['required' => false, 'label' => $def['label'][$lang] . ($withLangLabel ? ' (' . $lang . ')' : '')];
        if ($def['type'] === 'textarea') {
            $opts['attr'] = ['rows' => 4];
        } elseif ($def['type'] === 'html') {
            $opts['attr'] = ['rows' => 8, 'class' => 'font-monospace', 'spellcheck' => 'false'];
        }
        if ($lang === 'ru' && $def['localized']) {
            $opts['help'] = 'Порожньо = як uk';
        }

        return $opts;
    }
}
