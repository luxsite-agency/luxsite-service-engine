<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServiceDistrict;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ArrayField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_MODERATOR')]
class ServiceDistrictCrudController extends AbstractCrudController
{
    use CancelActionTrait;
    use FieldHintTrait;
    use RelationsTabTrait;

    /** У списку виноситься наперед: назва району, а не місто */
    private const INDEX_PRIMARY = 'nameUk';

    public function __construct(
        #[Autowire('%app.locales%')]
        private readonly array $locales = ['uk', 'ru'],
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return ServiceDistrict::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Район')
            ->setEntityLabelInPlural('Райони')
            ->setDefaultSort(['city' => 'ASC', 'position' => 'ASC'])
            ->setSearchFields(array_merge(['nameUk', 'nameRu', 'slugUk', 'slugRu', 'groupUk'], \in_array('en', $this->locales, true) ? ['nameEn', 'slugEn', 'groupEn'] : [], \in_array('es', $this->locales, true) ? ['nameEs', 'slugEs', 'groupEs'] : []))
            ->setEntityPermission('ROLE_MODERATOR');
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('city', 'Місто'))
            ->add(BooleanFilter::new('active', 'Активний'));
    }

    public function configureActions(Actions $actions): Actions
    {
        return $this->addCancelAction($actions);
    }

    public function configureFields(string $pageName): iterable
    {
        // підказки в шапці таблиці беруться з setHelp() самих полів
        yield from $this->withHints($this->primaryFirst($this->fieldList($pageName), $pageName));
    }

    /** @return iterable<\EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface> */
    private function fieldList(string $pageName): iterable
    {
        yield IdField::new('id')->onlyOnIndex();

        yield FormField::addTab('Основне', 'fa fa-gear');
        yield AssociationField::new('city', 'Місто')->setColumns(6)
            ->setHelp('Місто, у якому цей район. Сторінка буде доступна лише на його сайті.');
        yield FormField::addFieldset('Назва')->setHelp('Назва району, як її говорять місцеві: «Поділ», «Холодна Гора».');
        yield TextField::new('nameUk', 'uk')->setRequired(!array_intersect(['en', 'es'], $this->locales) || \in_array('uk', $this->locales, true))->setFormTypeOption('empty_data', '')->setColumns(12);
        yield TextField::new('nameRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('nameEn', 'en')->setColumns(12)->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('nameEs', 'es')->setColumns(12)->hideOnIndex()->setRequired(false);
        }
        yield FormField::addFieldset('Слаг')->setHelp('Частина адреси латиницею. ⚠️ Зміна ламає посилання, які вже проіндексовані.');
        yield TextField::new('slugUk', 'uk')->setRequired(!array_intersect(['en', 'es'], $this->locales) || \in_array('uk', $this->locales, true))->setFormTypeOption('empty_data', '')->setColumns(12);
        yield TextField::new('slugRu', 'ru')->hideOnIndex()->setColumns(12)
            ->setHelp('Порожньо = використовується український слаг');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('slugEn', 'en')->setColumns(12)->hideOnIndex()->setRequired(false)->setHelp('Порожньо = використовується український слаг');
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('slugEs', 'es')->setColumns(12)->hideOnIndex()->setRequired(false)->setHelp('Порожньо = використовується український слаг');
        }
        yield FormField::addFieldset('Група (адмінрайон)')->setHelp('Заголовок в акордеоні «Де ми працюємо», напр. «Оболонський район»; порожньо = група «Інші райони»');
        yield TextField::new('groupUk', 'uk')->setColumns(12);
        yield TextField::new('groupRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('groupEn', 'en')->setColumns(12)->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('groupEs', 'es')->setColumns(12)->hideOnIndex()->setRequired(false);
        }
        yield FormField::addFieldset('Налаштування');
        yield IntegerField::new('minPrice', 'Мін. виїзд, грн')->hideOnIndex()->setColumns(4)
            ->setHelp('Ціна «від», яку видно в шапці сторінки району. Порожньо - блок не показується.');
        yield IntegerField::new('position', 'Порядок')->setColumns(4)
            ->setHelp(
                'Порядок у списку районів. Заодно визначає, яке фото береться з загального пулу, якщо '
                . 'своє не задане.'
            );
        yield BooleanField::new('active', 'Активний')->setColumns(4);
        yield BooleanField::new('isPrimary', 'Офіційний район')->setColumns(4)
            ->setHelp('Верхній рівень лінк-мережі: такі сторінки виводяться на головній, у хабі й на послугах');
        yield TextField::new('imageName', 'Файл обкладинки')->hideOnIndex()
            ->setHelp('Порожньо - шаблон бере фото з пулу district-1..10');
        yield TextField::new('imageAlt', 'Опис обкладинки')->hideOnIndex()
            ->setHelp('Опис фото для пошуку і читачів екрана. Українською, навіть на ru-сторінці.');
        yield FormField::addFieldset('FAQ')->setHelp('Масив {q, a}; дає блок питань і FAQPage-розмітку');
        yield ArrayField::new('faqUk', 'uk')->setColumns(12)->hideOnIndex();
        yield ArrayField::new('faqRu', 'ru')->setColumns(12)->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield ArrayField::new('faqEn', 'en')->setColumns(12)->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield ArrayField::new('faqEs', 'es')->setColumns(12)->hideOnIndex()->setRequired(false);
        }

        yield FormField::addTab('Тексти', 'fa fa-align-left');
        yield FormField::addFieldset('Заголовок')->setHelp('Заголовок H1. Порожньо - збирається автоматично з назви району.');
        yield TextField::new('titleUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextField::new('titleRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('titleEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('titleEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Лід')->setHelp('Один-два рядки під заголовком, жирним.');
        yield TextareaField::new('leadUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextareaField::new('leadRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('leadEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('leadEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Опис')->setHelp('Основний текст сторінки району.');
        yield HtmlField::new('descUk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('descRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('descEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('descEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Вулиці/мікрорайони')->setHelp('По одному на рядок - для акордеона районів');
        yield TextareaField::new('subAreasUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextareaField::new('subAreasRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('subAreasEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('subAreasEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }

        yield FormField::addTab('SEO', 'fa fa-magnifying-glass');
        yield FormField::addFieldset('Meta title')->setHelp('До ~60 символів');
        yield TextField::new('metaTitleUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextField::new('metaTitleRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('metaTitleEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('metaTitleEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Meta description')->setHelp('~150-160 символів');
        yield TextareaField::new('metaDescUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextareaField::new('metaDescRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('metaDescEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('metaDescEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }

        yield TextField::new('nameRu', 'ru')->onlyOnIndex()
            ->formatValue(static fn ($v) => $v !== null && $v !== '' ? '✓' : '—');

        yield from $this->relationsTab('district');
    }
}
