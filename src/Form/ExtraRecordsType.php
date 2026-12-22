<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Form;

use App\ServiceSite\RecordPicker;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\ChoiceList\View\ChoiceView;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Вибір записів (поле records) із збереженням порядку: <select multiple>, порядок option = порядок вибору. Список із
 * пошуком і кнопками «вище/нижче/прибрати» малює public/assets/admin-blocks.js (data-records-picker).
 */
final class ExtraRecordsType extends AbstractType
{
    public function __construct(private readonly ?RecordPicker $picker = null)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // ChoiceType multiple зливає надіслане з попереднім списком і тримає старий порядок — повертаємо надісланий
        $sent = [];
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $e) use (&$sent): void {
            $sent = \is_array($e->getData()) ? array_values($e->getData()) : [];
        });
        $builder->addEventListener(FormEvents::SUBMIT, static function (FormEvent $e) use (&$sent): void {
            $data = array_map('strval', \is_array($e->getData()) ? $e->getData() : []);
            $e->setData(array_values(array_intersect($sent, $data)));
        }, -10);
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        // обрані — першими й у збереженому порядку
        $rank = array_flip(array_map('strval', (array) $form->getData()));
        $choices = $view->vars['choices'];
        uasort($choices, static fn (ChoiceView $a, ChoiceView $b): int => ($rank[$a->value] ?? \PHP_INT_MAX) <=> ($rank[$b->value] ?? \PHP_INT_MAX));
        $view->vars['choices'] = $choices;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('of');
        $resolver->setDefaults([
            'choices' => fn (Options $o): array => $this->picker?->choices((string) $o['of']) ?? [],
            'multiple' => true,
            'required' => false,
            'choice_translation_domain' => false,
            'attr' => ['data-records-picker' => '1'],
        ]);
    }

    public function getParent(): string
    {
        return ChoiceType::class;
    }
}
