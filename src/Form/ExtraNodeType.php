<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Form;

use App\Controller\Admin\HtmlField;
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
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Вузол додаткового поля (ExtraTree): текстові типи — {мова: текст}, решта — {data: значення|структура}.
 * Форма `data` для list/group/link/gallery будується вкладеними ExtraRowType/ExtraMediaType, тож вкладеність довільна.
 * Опції: def — опис поля (CustomFields::normalize), locales — app.locales, depth — глибина (імена прототипів колекцій).
 */
final class ExtraNodeType extends AbstractType
{
    /** @var \WeakMap<FormInterface, list<int|string>> порядок блоків, у якому їх надіслано (для повторного показу форми) */
    private \WeakMap $sentOrder;

    public function __construct()
    {
        $this->sentOrder = new \WeakMap();
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var array<string, mixed> $def */
        $def = $options['def'];
        $locales = (array) $options['locales'];
        $depth = (int) $options['depth'];

        if (\in_array($def['type'], CustomFields::LANG_TYPES, true)) {
            // переклади одного поля — група: заголовок = назва поля, всередині підписи uk/ru/en/es
            $langs = self::langs($def, $locales);
            $options = [];
            foreach ($langs as $lang) {
                $options[$lang] = self::leafOptions($def, $lang);
                if (\count($langs) > 1) {
                    $options[$lang]['label'] = $lang;
                }
                $builder->add($lang, self::leafType($def['type']), $options[$lang]);
            }
            // імпортований багаторядковий текст у однорядковому полі: <input> викинув би переноси при збереженні
            $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event) use ($options): void {
                $data = $event->getData();
                foreach ($options as $lang => $opts) {
                    // html і textarea вже багаторядкові: підміна зняла б із html редактор і захист від перезапису
                    if ($event->getForm()->get($lang)->getConfig()->getType()->getInnerType() instanceof TextType
                        && \is_array($data) && \is_string($data[$lang] ?? null) && str_contains($data[$lang], "\n")) {
                        $event->getForm()->add($lang, TextareaType::class, $opts);
                    }
                }
            });

            return;
        }

        $common = ['label' => false, 'required' => false];
        if ($def['localized'] && \in_array($def['type'], CustomFields::LOCALIZABLE_TYPES, true)) {
            // окреме значення на мову: {data: {uk: вузол, ru: вузол…}}, кожна мова — звичайний вузол цього ж поля без localized
            $perLang = [];
            foreach (self::langs($def, $locales) as $lang) {
                $perLang[] = ['key' => $lang, 'localized' => false, 'show_if' => null, 'label' => ['uk' => $lang] + $def['label']] + $def;
            }
            $builder->add('data', ExtraRowType::class, $common + ['fields' => $perLang, 'locales' => $locales, 'depth' => $depth + 1]);
            // значення, збережене до localized: true (одне на всі мови), лягає в кожну мову форми: інакше після збереження
            // воно лишилось би тільки в uk і зникло б на en/es. ru не заповнюємо — порожнє ru бере uk.
            $copyTo = array_values(array_diff(self::langs($def, $locales), ['ru']));
            $builder->get('data')->addModelTransformer(new CallbackTransformer(
                static fn (mixed $v): mixed => $v === null || CustomFields::isLangMap($v) ? $v : array_fill_keys($copyTo, ['data' => $v]),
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
                $builder->addEventListener(FormEvents::PRE_SET_DATA, static function (FormEvent $event) use ($common): void {
                    $data = $event->getData();
                    if (\is_array($data) && \is_string($data['data'] ?? null) && str_contains($data['data'], "\n")) {
                        $event->getForm()->add('data', TextareaType::class, $common);
                    }
                });
                break;
            case 'url':
                // не UrlType: його <input type="url"> браузер приймає лише з протоколом, а тут і /шлях
                $builder->add('data', TextType::class, $common + ['attr' => ['inputmode' => 'url', 'placeholder' => '/шлях або https://…']]);
                break;
            case 'number':
                $builder->add('data', TextType::class, $common + ['attr' => ['inputmode' => 'decimal']]);
                break;
            case 'checkbox':
                // підпис на самій галочці (штатний form-check), а не окремим рядком над нею
                $builder->add('data', CheckboxType::class, ['label' => $def['label']['uk'], 'label_attr' => ['class' => 'ps-1']] + $common);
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
            case 'records':
                $builder->add('data', ExtraRecordsType::class, $common + ['of' => $def['of']]);
                break;
            case 'blocks':
                $entry = ['def' => $def, 'locales' => $locales, 'depth' => $depth + 1, 'label' => false];
                foreach (['shared_names', 'shared_usage', 'is_shared_page', 'shared_edit_url', 'shared_used_on'] as $name) {
                    $entry[$name] = $options[$name];
                }
                $builder->add('data', CollectionType::class, $common + [
                    'entry_type' => ExtraBlockType::class,
                    'entry_options' => $entry,
                    'prototype_options' => ['all_types' => true],
                    'allow_add' => true,
                    'allow_delete' => true,
                    'prototype_name' => '__blk' . $depth . '__',
                    'by_reference' => false,
                ]);
                $this->keepSentOrder($builder->get('data'));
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

    /**
     * Порядок блоків = порядок, у якому їх надіслав браузер (як стоять картки після перетягування). Імена полів при цьому
     * не міняються: кожен блок лишається зі своїм індексом, тож те, чого нема у формі (мови поза app.locales, прибрані
     * підполя, тип, якого вже нема в паку), не переїжджає до сусіда.
     */
    private function keepSentOrder(FormBuilderInterface $blocks): void
    {
        $sent = new \WeakMap();
        $blocks->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $e) use ($sent): void {
            $sent[$e->getForm()] = \is_array($e->getData()) ? array_keys($e->getData()) : [];
        });
        $blocks->addEventListener(FormEvents::SUBMIT, function (FormEvent $e) use ($sent): void {
            $data = \is_array($e->getData()) ? $e->getData() : [];
            $order = $sent[$e->getForm()] ?? [];
            $out = [];
            foreach ($order as $k) {
                if (\array_key_exists($k, $data)) {
                    $out[] = $data[$k];
                    unset($data[$k]);
                }
            }
            $this->sentOrder[$e->getForm()] = $order;
            $e->setData([...$out, ...array_values($data)]);
        }, -10);
    }

    /** Група з самих галочок (довідник «тип кейсу» тощо): показується блоком, галочки в ряд. */
    private static function isCheckboxGroup(array $def): bool
    {
        return $def['type'] === 'group' && !$def['localized'] && $def['fields'] !== []
            && array_filter($def['fields'], static fn (array $f): bool => $f['type'] !== 'checkbox' || $f['localized']) === [];
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        $def = $options['def'];
        $isText = \in_array($def['type'], CustomFields::LANG_TYPES, true);
        if ($def['type'] === 'checkbox' && !$def['localized']) {
            $view->vars['label'] = false;
        }
        if (self::isCheckboxGroup($def)) {
            $view->vars['check_group'] = true;
            array_splice($view->vars['block_prefixes'], -1, 0, 'lang_group');
        }
        if ($isText && \count($form) === 1) {
            // одна мова: групи нема, назву поля вже несе сам інпут
            $view->vars['label'] = false;
        } elseif ($isText || ($def['localized'] && \in_array($def['type'], CustomFields::LOCALIZABLE_TYPES, true))) {
            // templates/admin/form/lang_group.html.twig; унікальний префікс блока лишається останнім
            array_splice($view->vars['block_prefixes'], -1, 0, 'lang_group');
        }
        if ($def['type'] !== 'blocks' || !$form->has('data')) {
            return;
        }
        $order = $this->sentOrder[$form->get('data')] ?? null;
        if ($order === null) {
            return;
        }
        // форма з помилкою валідації: картки лишаються в тому порядку, в якому їх виставили
        $rank = array_flip(array_map('strval', $order));
        uksort($view['data']->children, static fn ($a, $b): int => ($rank[(string) $a] ?? \PHP_INT_MAX) <=> ($rank[(string) $b] ?? \PHP_INT_MAX));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('def');
        $resolver->setDefaults(['shared_edit_url' => null, 'shared_used_on' => [], 'shared_names' => [], 'shared_usage' => [], 'is_shared_page' => false, 'locales' => ['uk', 'ru'], 'depth' => 0, 'required' => false, 'label' => false]);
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
    public static function leafOptions(array $def, string $lang): array
    {
        $opts = ['required' => false, 'label' => $def['label'][$lang]];
        if ($def['type'] === 'textarea') {
            $opts['attr'] = ['rows' => 4];
        } elseif ($def['type'] === 'html') {
            $opts['attr'] = ['rows' => 8, 'class' => 'font-monospace', 'spellcheck' => 'false', 'data-html-editor' => HtmlField::editorVersion()];
        }
        if ($lang === 'ru' && $def['localized']) {
            $opts['help'] = 'Порожньо = як uk';
        }

        return $opts;
    }
}
