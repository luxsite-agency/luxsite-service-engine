<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Form;

use App\Entity\ServicePage;
use App\ServiceSite\RelationManager;
use App\ServiceSite\Relations;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Вкладка «Зв'язки» запису в адмінці (app.relations паку): по списку вибору на кожен прямий зв'язок типу запису,
 * для зворотних (reverse.key) — список лише для читання. Вибір із пошуком; порядок = порядок вибору (для ordered), перший
 * основний (для primary). Збереження не тут: список іде в RelationManager::stage(), а запис після flush робить RelationsListener.
 */
final class RelationsType extends AbstractType
{
    public function __construct(private readonly RelationManager $manager)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $record = $options['record'];
        if (!\is_object($record)) {
            return;
        }
        $relations = $this->manager->relations();
        $type = Relations::typeOf($record);
        if ($type === null) {
            return;
        }
        $parentSlug = $record instanceof ServicePage ? $record->getParent()?->getSlugUk() : null;

        $forward = $relations->forward($type, $parentSlug);
        $submitted = new \ArrayObject();
        foreach ($forward as $def) {
            $current = $this->manager->ids($record, $def['key']);
            $builder->add($def['key'], ChoiceType::class, [
                'label' => $def['label']['uk'],
                'choices' => $this->manager->choices($def, $record),
                'choice_value' => static fn (mixed $v): string => (string) $v,
                'multiple' => $def['multiple'],
                'required' => false,
                'placeholder' => $def['multiple'] ? false : '— не обрано —',
                'data' => $def['multiple'] ? $current : ($current[0] ?? null),
                'help' => $this->help($def),
                'attr' => ['data-ea-widget' => 'ea-autocomplete'],
            ]);
            // що саме й в якому порядку надіслано: ChoiceType multiple далі зливає це з початковим списком і порядок губиться
            $builder->get($def['key'])->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $e) use ($submitted, $def): void {
                $submitted[$def['key']] = $e->getData();
            });
        }
        foreach ($relations->reverse($type) as $def) {
            $related = $this->manager->all($record, $def['reverse']['key']);
            $choices = [];
            foreach ($related as $r) {
                $choices[Relations::recordLabel($r)] = (int) $r->getId();
            }
            $builder->add($def['reverse']['key'], ChoiceType::class, [
                'label' => $def['reverse']['label']['uk'],
                'choices' => $choices,
                'choice_value' => static fn (mixed $v): string => (string) $v,
                'multiple' => true,
                'disabled' => true,
                'required' => false,
                'data' => array_values($choices),
                'help' => 'Лише читання: зв\'язок обирають на іншому боці («' . $def['label']['uk'] . '»).',
            ]);
        }

        $keys = array_map(static fn (array $d): string => $d['key'], $forward);
        $builder->addEventListener(FormEvents::POST_SUBMIT, function (FormEvent $event) use ($record, $keys, $submitted): void {
            $form = $event->getForm();
            foreach ($keys as $key) {
                $value = $submitted[$key] ?? null;
                try {
                    $this->manager->stage($record, $key, array_values(\is_array($value) ? $value : (($value === null || $value === '') ? [] : [$value])));
                } catch (\InvalidArgumentException $e) {
                    $form->get($key)->addError(new FormError($e->getMessage()));
                }
            }
        });
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['record' => null, 'mapped' => false, 'required' => false, 'data_class' => null, 'compound' => true]);
        $resolver->setAllowedTypes('record', ['null', 'object']);
        // EasyAdmin підмішує опції колекції до json/віртуальних полів (як у ExtraFieldsType)
        $resolver->setDefined(['allow_add', 'allow_delete', 'delete_empty', 'entry_type', 'entry_options']);
    }

    /** @param array<string, mixed> $def */
    private function help(array $def): string
    {
        $parts = [];
        if ($def['multiple'] && $def['ordered']) {
            $parts[] = $def['primary'] ? 'Перший у списку — основний; порядок = порядок вибору.' : 'Порядок = порядок вибору.';
        }
        if ($def['to_parent'] !== []) {
            $parts[] = 'Лише сторінки з батьком «' . implode('», «', $def['to_parent']) . '».';
        }
        if ($def['to_category'] !== []) {
            $parts[] = 'Розділи: ' . implode(', ', $def['to_category']) . '.';
        }

        if ($def['to_city'] !== []) {
            $parts[] = 'Міста: ' . implode(', ', $def['to_city']) . '.';
        }

        return implode(' ', $parts);
    }
}
