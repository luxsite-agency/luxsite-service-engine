<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;

/**
 * Кругла підказка біля назви колонки у списку.
 *
 * EasyAdmin 5.5 показує setHelp() лише у формах, а в таблиці назви колонок
 * лишаються голими - «Множник», «Передобраний». Для того, хто заходить раз на
 * місяць, це нічого не означає.
 *
 * ⛔ Не вкладати HTML у саму мітку: цей же рядок іде в `data-label` кожної
 * комірки, а на вузьких екранах EasyAdmin виводить його як текст через
 * `content: attr(data-label)` - користувач побачив би сиру розмітку.
 *
 * Тому текст підказки їде в `data-hint` на комірках, а `public/assets/admin-hints.js`
 * переносить його в заголовок колонки і вішає бутстрапівський тултіп.
 */
trait FieldHintTrait
{
    /**
     * Атрибути комірки з текстом підказки. Для випадків, коли в списку
     * доречне інше формулювання, ніж під полем у формі.
     *
     * @return array<string, string>
     */
    private function hint(string $text): array
    {
        return ['data-hint' => $text];
    }

    /**
     * У списку першою має стояти назва, а не службова прив'язка: очима шукають
     * «Прибирання квартир», а не «Прибирання квартир і будинків». Константа
     * INDEX_PRIMARY кожного контролера каже, яке поле винести наперед.
     *
     * Чіпаємо тільки список: у формі порядок задає розкладка по вкладках і
     * блоках, там перестановка все б зламала.
     */
    private function primaryFirst(iterable $fields, string $pageName): iterable
    {
        $primary = \defined(static::class . '::INDEX_PRIMARY') ? static::INDEX_PRIMARY : null;
        if ($pageName !== 'index' || $primary === null) {
            yield from $fields;

            return;
        }

        $all = is_array($fields) ? $fields : iterator_to_array($fields, false);
        $found = null;
        foreach ($all as $i => $field) {
            if ($field instanceof FieldInterface && $field->getAsDto()->getProperty() === $primary) {
                $found = $i;
                break;
            }
        }
        if ($found === null) {
            yield from $all;

            return;
        }

        // одразу за id, якщо він є першим - інакше найпершою колонкою
        $insertAt = ($all[0] ?? null) instanceof FieldInterface
            && $all[0]->getAsDto()->getProperty() === 'id' ? 1 : 0;

        $moved = $all[$found];
        unset($all[$found]);
        $all = array_values($all);
        array_splice($all, $insertAt, 0, [$moved]);

        yield from $all;
    }

    /**
     * Один вигляд мовних полів у всіх формах: блок із назвою поля, всередині uk, ru, en, es списком на всю ширину.
     * Контролер оголошує звичайні поля з мітками «Назва uk», «Назва ru»; назва блока — мітка без мови, підказка блока —
     * підказка першого поля (uk). Мови одного поля збираються туди, де стоїть перша. Єдине місце, де задається вигляд
     * мовних груп у CRUD-формах (ширина, заголовок, підписи).
     *
     * @param list<mixed> $fields
     *
     * @return list<mixed>
     */
    private function languageGroups(array $fields, string $page): array
    {
        $isLayout = static fn (FieldInterface $f): bool => \is_a((string) $f->getAsDto()->getFieldFqcn(), FormField::class, true);
        $isTab = static fn (FieldInterface $f): bool => str_contains((string) $f->getAsDto()->getFormType(), 'Tab');
        // рядок і колонка лише розкладають поля: блока вони не закривають
        $isRow = static fn (FieldInterface $f): bool => $f->getAsDto()->getProperty() === 'ea_form_row';
        $order = ['Uk' => 0, 'Ru' => 1, 'En' => 2, 'Es' => 3];

        // мовні поля: основа назви властивості → поля; $keys[i] — група i-го поля
        $groups = $keys = [];
        foreach ($fields as $i => $field) {
            if (!$field instanceof FieldInterface || !$field->getAsDto()->isDisplayedOn($page) || $isLayout($field)) {
                continue;
            }
            if (preg_match('~^(\w+)(Uk|Ru|En|Es)$~', $field->getAsDto()->getProperty(), $m)) {
                $keys[$i] = $key = $m[1];
                $groups[$key][$order[$m[2]]] = ['field' => $field, 'lang' => strtolower($m[2])];
            }
        }

        // самотнє поле uk (сайт з однією мовою) блока не потребує
        $groups = array_filter($groups, static fn (array $group): bool => \count($group) > 1 || !isset($group[0]));

        $out = [];
        $emitted = [];
        $insideGroup = false;
        foreach ($fields as $i => $field) {
            $key = $keys[$i] ?? null;
            if ($key === null || !isset($groups[$key])) {
                if ($field instanceof FieldInterface && $field->getAsDto()->isDisplayedOn($page) && !$isRow($field)) {
                    // звичайне поле після блока мов не має опинитись під його заголовком
                    if ($insideGroup && !$isLayout($field)) {
                        $out[] = FormField::addFieldset();
                    }
                    $insideGroup = false;
                }
                $out[] = $field;

                continue;
            }
            if (isset($emitted[$key])) {
                continue;
            }
            $emitted[$key] = true;
            ksort($groups[$key]);
            $first = reset($groups[$key]);
            $dto = $first['field']->getAsDto();
            $help = $dto->getHelp();
            $fieldset = FormField::addFieldset(trim((string) preg_replace('~\s+(uk|ru|en|es)$~u', '', (string) $dto->getLabel())));
            if ($help) {
                $fieldset->setHelp($help);
            }
            $out[] = $fieldset;
            $dto->setHelp('');
            foreach ($groups[$key] as $g) {
                $g['field']->getAsDto()->setLabel($g['lang']);
                $g['field']->getAsDto()->setColumns('col-12');
                $out[] = $g['field'];
            }
            $insideGroup = true;
        }

        // заголовки й вкладки, під якими після збирання нічого не лишилось: ідемо з кінця
        $result = [];
        $inFieldset = $inTab = false;
        foreach (array_reverse($out) as $field) {
            if ($field instanceof FieldInterface && $field->getAsDto()->isDisplayedOn($page) && !$isRow($field)) {
                if (!$isLayout($field)) {
                    $inFieldset = $inTab = true;
                } elseif ($isTab($field)) {
                    $keep = $inTab;
                    $inFieldset = $inTab = false;
                    if (!$keep) {
                        continue;
                    }
                } else {
                    $keep = $inFieldset;
                    $inFieldset = false;
                    if (!$keep) {
                        continue;
                    }
                }
            }
            array_unshift($result, $field);
        }

        return $result;
    }

    /**
     * Проганяє поля і підставляє підказку з їхнього ж setHelp(), щоб не писати
     * один текст двічі. Те, що вже має власний data-hint, лишається як є.
     */
    private function withHints(iterable $fields): iterable
    {
        $page = $this->getContext()?->getCrud()?->getCurrentPage();
        if (\in_array($page, ['edit', 'new'], true)) {
            $fields = $this->languageGroups(\is_array($fields) ? $fields : iterator_to_array($fields, false), $page);
        }

        foreach ($fields as $field) {
            if ($field instanceof FieldInterface) {
                $dto = $field->getAsDto();
                $attributes = $dto->getHtmlAttributes();
                $help = $dto->getHelp();

                if (!isset($attributes['data-hint']) && \is_string($help) && trim($help) !== '') {
                    // лише справжня розмітка: strip_tags з’їдав і <слаг>, <ключ> у тексті підказки
                    $text = (string) preg_replace('~</?(?:a|abbr|b|br|code|div|em|i|li|p|small|span|strong|u|ul|ol)(?=[\s/>])[^>]*>~i', ' ', $help);
                    $attributes['data-hint'] = trim((string) preg_replace('~\s+~u', ' ', html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5)));
                    $field->setHtmlAttributes($attributes);
                }
            }

            yield $field;
        }
    }
}
