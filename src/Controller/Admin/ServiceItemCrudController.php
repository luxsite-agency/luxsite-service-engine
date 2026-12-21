<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServiceItem;
use App\Form\ServiceFaqItemType;
use App\ServiceSite\CustomFields;
use App\ServiceSite\RootSlugs;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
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
class ServiceItemCrudController extends AbstractCrudController
{
    use ExtraTabsTrait;

    use CancelActionTrait;
    use RelationsTabTrait;
    use FieldHintTrait;
    use ImageFieldsTrait;
    use RootSlugConstraintsTrait;

    /** Додаткові поля запису з паку (app.custom_fields); RootSlugs — збіг слага в корені (схема slug: /<послуга>/) */
    public function __construct(
        private readonly CustomFields $customFields,
        private readonly RootSlugs $rootSlugs,
        #[Autowire('%app.locales%')]
        private readonly array $locales = ['uk', 'ru'],
    ) {
    }

    /** У списку виноситься наперед: назва послуги, а не категорія */
    private const INDEX_PRIMARY = 'titleUk';

    public static function getEntityFqcn(): string
    {
        return ServiceItem::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Послуга')
            ->setEntityLabelInPlural('Послуги')
            ->setDefaultSort(['category' => 'ASC', 'position' => 'ASC'])
            ->setSearchFields(array_merge(['titleUk', 'titleRu', 'slugUk', 'slugRu'], \in_array('en', $this->locales, true) ? ['titleEn', 'slugEn'] : [], \in_array('es', $this->locales, true) ? ['titleEs', 'slugEs'] : []))
            ->setEntityPermission('ROLE_MODERATOR');
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('category', 'Категорія'))
            ->add(EntityFilter::new('site', 'Сайт'))
            ->add(BooleanFilter::new('active', 'Активна'));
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
        // індекс (таби діють лише на форму; порядок колонок = порядок оголошення)
        yield IdField::new('id')->onlyOnIndex();

        yield FormField::addTab('Основне', 'fa fa-gear');
        yield FormField::addFieldset('Розміщення');
        yield AssociationField::new('site', 'Сайт')->hideOnIndex()->setColumns(6);
        yield AssociationField::new('category', 'Категорія')->setColumns(6)
            ->setHelp('Група в каталозі, під якою послуга показується.');
        yield AssociationField::new('parent', 'Батьківська послуга')->hideOnIndex()->setColumns(6)->setRequired(false)
            ->setQueryBuilder(static fn (\Doctrine\ORM\QueryBuilder $qb) => $qb->andWhere('entity.parent IS NULL')->orderBy('entity.titleUk', 'ASC'))
            ->setHelp('Порожньо = послуга верхнього рівня. Обрано = адреса сторінки йде через батьківську (/<категорія>/<батьківська>/<ця>/), '
                . 'у списку категорії сторінки нема — її показує батьківська. Та сама категорія, один рівень вкладеності.');
        yield FormField::addFieldset('Назва')->setHelp('Назва послуги, як її бачить відвідувач і як вона стоїть у заголовку сторінки.');
        yield TextField::new('titleUk', 'uk')->setRequired(!array_intersect(['en', 'es'], $this->locales) || \in_array('uk', $this->locales, true))->setFormTypeOption('empty_data', '')->setColumns(12);
        yield TextField::new('titleRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('titleEn', 'en')->setColumns(12)->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('titleEs', 'es')->setColumns(12)->hideOnIndex()->setRequired(false);
        }
        yield FormField::addFieldset('Слаг');
        yield TextField::new('slugUk', 'uk')->setRequired(!array_intersect(['en', 'es'], $this->locales) || \in_array('uk', $this->locales, true))->setFormTypeOption('empty_data', '')->setColumns(12)
            ->setFormTypeOption('constraints', $this->rootSlugConstraints('uk'));
        yield TextField::new('slugRu', 'ru')->hideOnIndex()->setColumns(12)
            ->setFormTypeOption('constraints', $this->rootSlugConstraints('ru'))
            ->setHelp('Порожньо = використовується український слаг');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('slugEn', 'en')->setColumns(12)
                ->setFormTypeOption('constraints', $this->rootSlugConstraints('en'))->hideOnIndex()->setRequired(false)->setHelp('Порожньо = використовується український слаг');
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('slugEs', 'es')->setColumns(12)
                ->setFormTypeOption('constraints', $this->rootSlugConstraints('es'))->hideOnIndex()->setRequired(false)->setHelp('Порожньо = використовується український слаг');
        }
        yield FormField::addFieldset('Коротка назва')->setHelp('Для карток і меню («Самоскиди»). Порожньо = повна назва.');
        yield TextField::new('nameUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextField::new('nameRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('nameEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('nameEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Налаштування');
        yield IntegerField::new('position', 'Порядок')->setColumns(4)
            ->setHelp('Порядок усередині категорії.');
        yield BooleanField::new('utp', 'УТП-блок')->hideOnIndex()->setColumns(4)
            ->setHelp('Увімкнено = блок «переваги», вимкнено = блок «довіра»');
        yield BooleanField::new('active', 'Активна')->setColumns(4)
            ->setHelp('Вимкнена послуга зникає з каталогу, меню і сторінок районів.');
        yield BooleanField::new('noindex', 'Не індексувати')->hideOnIndex()->setColumns(4)
            ->setHelp('Сторінка лишається на сайті й у меню, але noindex, follow (meta і заголовок X-Robots-Tag), без sitemap і HTML-карти. '
                . 'Для сторінок без власного змісту, однакових з іншими з точністю до назви.');
        yield FormField::addFieldset('Міста');
        yield AssociationField::new('hiddenCities', 'Не надається в містах')->hideOnIndex()->setColumns(6)
            ->setFormTypeOption('by_reference', false)
            ->setHelp('Оберіть міста, де цієї послуги нема: там вона зникає з каталогу, головної, районів, футера і карти сайту, '
                . 'а її сторінка веде на місто, де послуга є. Порожньо = послуга в усіх містах.');
        yield AssociationField::new('priceHiddenCities', 'Ціни не показувати в містах')->hideOnIndex()->setColumns(6)
            ->setFormTypeOption('by_reference', false)
            ->setHelp('Послуга в цих містах є, але без цін: без таблиці цін, вкладки на головній і калькулятора. '
                . 'Самі ціни лишаються в розділі «Ціни». Порожньо = ціни всюди, де вони заповнені.');
        yield AssociationField::new('calcType', 'Калькулятор: тип прибирання')->hideOnIndex()
            ->setColumns(6)
            ->setHelp('Обраний тип вмикає міні-калькулятор на сторінці послуги; порожньо - без калькулятора');
        yield FormField::addFieldset('Зображення');
        yield from $this->imageFields('/media/service_item');

        yield FormField::addTab('Тексти', 'fa fa-align-left');
        yield FormField::addFieldset('Лід')->setHelp('Один-два рядки під заголовком. Ідуть також в опис для Google і в мікророзмітку.');
        yield TextareaField::new('leadUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextareaField::new('leadRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('leadEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('leadEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Опис')->setHelp('Основний текст сторінки, над таблицею цін.');
        yield HtmlField::new('descUk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('descRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('descEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('descEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Опис 2')->setHelp('Другий блок - під таблицею цін.');
        yield HtmlField::new('desc2Uk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('desc2Ru', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('desc2En', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('desc2Es', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Опис 3')->setHelp('Третій блок - у самому низу.');
        yield HtmlField::new('desc3Uk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('desc3Ru', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('desc3En', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('desc3Es', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Підпис вкладки цін');
        yield TextField::new('tabTitleUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextField::new('tabTitleRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('tabTitleEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('tabTitleEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }

        yield FormField::addTab('FAQ', 'fa fa-circle-question');
        yield FormField::addFieldset('FAQ')->setHelp('Питання і відповіді внизу сторінки. Потрапляють у мікророзмітку FAQ.');
        yield CollectionField::new('faqUk', 'uk')->hideOnIndex()->setColumns(12)
            ->setEntryType(ServiceFaqItemType::class)
            ->allowAdd()->allowDelete();
        yield CollectionField::new('faqRu', 'ru')->hideOnIndex()->setColumns(12)
            ->setEntryType(ServiceFaqItemType::class)
            ->allowAdd()->allowDelete()
            ->setHelp('Порядок пунктів у ru має збігатися з uk');
        if (\in_array('en', $this->locales, true)) {
            yield CollectionField::new('faqEn', 'en')->hideOnIndex()->setColumns(12)
                ->setEntryType(ServiceFaqItemType::class)
                ->allowAdd()->allowDelete()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield CollectionField::new('faqEs', 'es')->hideOnIndex()->setColumns(12)
                ->setEntryType(ServiceFaqItemType::class)
                ->allowAdd()->allowDelete()->setRequired(false);
        }

        yield from $this->extraTabs('item', 'Набір полів задає пак сайту (app.custom_fields). Показуються таблицею на сторінці й у картці.');

        yield from $this->relationsTab('item');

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

        // індикатор перекладу в списку (той самий titleRu, інший рендер)
        yield TextField::new('titleRu', 'ru')->onlyOnIndex()
            ->formatValue(static fn ($v) => $v !== null && $v !== '' ? '✓' : '—');
    }
}
