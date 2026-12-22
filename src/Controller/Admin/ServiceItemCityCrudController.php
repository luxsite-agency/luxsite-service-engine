<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServiceItemCity;
use App\Form\ServiceFaqItemType;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Тексти послуги під місто (ServiceItemCity): сторінка послуги на міському хості бере заповнені тут поля,
 * порожні — з самої послуги. Назва тут — лише для H1/крихт/JSON-LD сторінки, меню й списки беруть назву послуги.
 */
#[IsGranted('ROLE_MODERATOR')]
class ServiceItemCityCrudController extends AbstractCrudController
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
        return ServiceItemCity::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Тексти послуги під місто')
            ->setEntityLabelInPlural('Послуги: тексти по містах')
            ->setDefaultSort(['city' => 'ASC', 'item' => 'ASC'])
            ->setSearchFields(array_merge(['titleUk', 'titleRu', 'item.titleUk', 'city.nameUk'], \in_array('en', $this->locales, true) ? ['titleEn'] : [], \in_array('es', $this->locales, true) ? ['titleEs'] : []))
            ->setEntityPermission('ROLE_MODERATOR');
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('city', 'Місто'))
            ->add(EntityFilter::new('item', 'Послуга'));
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
        yield AssociationField::new('item', 'Послуга')->setColumns(6)
            ->setHelp('Послуга сайту, тексти якої перевизначаються для міста.');
        yield AssociationField::new('city', 'Місто')->setColumns(6)
            ->setHelp('Місто (хост), для якого діють ці тексти. Одна пара послуга+місто.');
        yield TextField::new('titleUk', 'Назва uk')
            ->setHelp('H1, крихти й JSON-LD сторінки послуги в цьому місті. Порожньо = назва послуги. Меню й списки — завжди назва послуги.');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('titleEn', 'Назва en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('titleEs', 'Назва es')->hideOnIndex()->setRequired(false);
        }
        yield TextField::new('titleRu', 'Назва ru')->hideOnIndex();
        yield TextField::new('tabTitleUk', 'Назва вкладки uk')->hideOnIndex()
            ->setHelp('Коротка назва для вкладок/перемикачів, де вона використовується.');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('tabTitleEn', 'Назва вкладки en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('tabTitleEs', 'Назва вкладки es')->hideOnIndex()->setRequired(false);
        }
        yield TextField::new('tabTitleRu', 'Назва вкладки ru')->hideOnIndex();

        yield AdminTabs::texts();
        yield TextareaField::new('leadUk', 'Лід uk')->hideOnIndex()
            ->setHelp('Абзац під H1; порожньо = лід послуги.');
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('leadEn', 'Лід en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('leadEs', 'Лід es')->hideOnIndex()->setRequired(false);
        }
        yield TextareaField::new('leadRu', 'Лід ru')->hideOnIndex();
        yield HtmlField::new('descUk', 'Опис uk')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('descEn', 'Опис en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('descEs', 'Опис es')->hideOnIndex()->setRequired(false);
        }
        yield HtmlField::new('descRu', 'Опис ru')->hideOnIndex();
        yield HtmlField::new('desc2Uk', 'Опис 2 uk')->hideOnIndex()
            ->setHelp('Блок під прайсом.');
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
        yield CollectionField::new('faqUk', 'FAQ uk')->hideOnIndex()
            ->setEntryType(ServiceFaqItemType::class)->setEntryIsComplex()
            ->setHelp('Порожньо = FAQ послуги.');
        if (\in_array('en', $this->locales, true)) {
            yield CollectionField::new('faqEn', 'FAQ en')->hideOnIndex()
                ->setEntryType(ServiceFaqItemType::class)->setEntryIsComplex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield CollectionField::new('faqEs', 'FAQ es')->hideOnIndex()
                ->setEntryType(ServiceFaqItemType::class)->setEntryIsComplex()->setRequired(false);
        }
        yield CollectionField::new('faqRu', 'FAQ ru')->hideOnIndex()
            ->setEntryType(ServiceFaqItemType::class)->setEntryIsComplex();

        yield from $this->seoTab('; порожньо = мета послуги або згенерований.');
    }
}
