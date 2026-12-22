<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServiceCategoryCity;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/** Тексти категорії під місто (ServiceCategoryCity): /services/<категорія>/ на міському хості; порожні поля — з категорії. */
#[IsGranted('ROLE_MODERATOR')]
class ServiceCategoryCityCrudController extends AbstractCrudController
{
    use CancelActionTrait;
    use SeoTabTrait;
    use FieldHintTrait;

    public function __construct(
        #[Autowire('%app.locales%')]
        private readonly array $locales = ['uk', 'ru'],
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return ServiceCategoryCity::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Тексти категорії під місто')
            ->setEntityLabelInPlural('Категорії: тексти по містах')
            ->setDefaultSort(['city' => 'ASC', 'category' => 'ASC'])
            ->setSearchFields(array_merge(['titleUk', 'titleRu', 'category.titleUk', 'city.nameUk'], \in_array('en', $this->locales, true) ? ['titleEn'] : [], \in_array('es', $this->locales, true) ? ['titleEs'] : []))
            ->setEntityPermission('ROLE_MODERATOR');
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('city', 'Місто'))
            ->add(EntityFilter::new('category', 'Категорія'));
    }

    public function configureActions(Actions $actions): Actions
    {
        return $this->addCancelAction($actions);
    }

    public function configureFields(string $pageName): iterable
    {
        yield from $this->withHints($this->fieldList());
    }

    /** @return iterable<\EasyCorp\Bundle\EasyAdminBundle\Contracts\Field\FieldInterface> */
    private function fieldList(): iterable
    {
        yield IdField::new('id')->onlyOnIndex();

        yield AdminTabs::main();
        yield AssociationField::new('category', 'Категорія')->setColumns(6);
        yield AssociationField::new('city', 'Місто')->setColumns(6)
            ->setHelp('Одна пара категорія+місто.');
        yield TextField::new('titleUk', 'Назва uk')
            ->setHelp('H1 і крихти сторінки категорії в цьому місті; порожньо = назва категорії. Меню — завжди назва категорії.');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('titleEn', 'Назва en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('titleEs', 'Назва es')->hideOnIndex()->setRequired(false);
        }
        yield TextField::new('titleRu', 'Назва ru')->hideOnIndex();

        yield AdminTabs::texts();
        yield HtmlField::new('descUk', 'Опис uk')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('descEn', 'Опис en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('descEs', 'Опис es')->hideOnIndex()->setRequired(false);
        }
        yield HtmlField::new('descRu', 'Опис ru')->hideOnIndex();
        yield HtmlField::new('desc2Uk', 'Опис 2 uk')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('desc2En', 'Опис 2 en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('desc2Es', 'Опис 2 es')->hideOnIndex()->setRequired(false);
        }
        yield HtmlField::new('desc2Ru', 'Опис 2 ru')->hideOnIndex();
        yield HtmlField::new('desc3Uk', 'Опис 3 uk')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('desc3En', 'Опис 3 en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('desc3Es', 'Опис 3 es')->hideOnIndex()->setRequired(false);
        }
        yield HtmlField::new('desc3Ru', 'Опис 3 ru')->hideOnIndex();

        yield from $this->seoTab();
    }
}
