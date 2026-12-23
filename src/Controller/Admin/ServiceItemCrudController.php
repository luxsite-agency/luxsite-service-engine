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
    use SeoTabTrait;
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

        yield AdminTabs::main();
        yield FormField::addFieldset('Розміщення');
        yield AssociationField::new('site', 'Сайт')->hideOnIndex()->setColumns(6);
        yield AssociationField::new('category', 'Категорія')->setColumns(6)
            ->setHelp('Група в каталозі, під якою послуга показується.');
        yield AssociationField::new('parent', 'Батьківська послуга')->hideOnIndex()->setColumns(6)->setRequired(false)
            ->setQueryBuilder(static fn (\Doctrine\ORM\QueryBuilder $qb) => $qb->andWhere('entity.parent IS NULL')->orderBy('entity.titleUk', 'ASC'))
            ->setHelp('Порожньо = послуга верхнього рівня. Обрано = адреса сторінки йде через батьківську (/<категорія>/<батьківська>/<ця>/), '
                . 'у списку категорії сторінки нема — її показує батьківська. Та сама категорія, один рівень вкладеності.');
        yield TextField::new('titleUk', 'Назва uk')->setRequired(!array_intersect(['en', 'es'], $this->locales) || \in_array('uk', $this->locales, true))->setFormTypeOption('empty_data', '')
            ->setHelp('Назва послуги, як її бачить відвідувач і як вона стоїть у заголовку сторінки.');
        yield TextField::new('titleRu', 'Назва ru')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('titleEn', 'Назва en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('titleEs', 'Назва es')->hideOnIndex()->setRequired(false);
        }
        yield from $this->h1Fields($this->formLangs());
        yield TextField::new('slugUk', 'Слаг uk')->setRequired(!array_intersect(['en', 'es'], $this->locales) || \in_array('uk', $this->locales, true))->setFormTypeOption('empty_data', '')
            ->setFormTypeOption('constraints', $this->rootSlugConstraints('uk'));
        yield TextField::new('slugRu', 'Слаг ru')->hideOnIndex()
            ->setFormTypeOption('constraints', $this->rootSlugConstraints('ru'))
            ->setHelp('Порожньо = використовується український слаг');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('slugEn', 'Слаг en')
                ->setFormTypeOption('constraints', $this->rootSlugConstraints('en'))->hideOnIndex()->setRequired(false)->setHelp('Порожньо = використовується український слаг');
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('slugEs', 'Слаг es')
                ->setFormTypeOption('constraints', $this->rootSlugConstraints('es'))->hideOnIndex()->setRequired(false)->setHelp('Порожньо = використовується український слаг');
        }
        yield TextField::new('nameUk', 'Коротка назва uk')->hideOnIndex()
            ->setHelp('Для карток і меню («Самоскиди»). Порожньо = повна назва.');
        yield TextField::new('nameRu', 'Коротка назва ru')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('nameEn', 'Коротка назва en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('nameEs', 'Коротка назва es')->hideOnIndex()->setRequired(false);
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

        yield AdminTabs::texts();
        yield TextareaField::new('leadUk', 'Лід uk')->hideOnIndex()
            ->setHelp('Один-два рядки під заголовком. Ідуть також в опис для Google і в мікророзмітку.');
        yield TextareaField::new('leadRu', 'Лід ru')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('leadEn', 'Лід en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('leadEs', 'Лід es')->hideOnIndex()->setRequired(false);
        }
        yield HtmlField::new('descUk', 'Опис uk')->hideOnIndex()
            ->setHelp('Основний текст сторінки, над таблицею цін.');
        yield HtmlField::new('descRu', 'Опис ru')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('descEn', 'Опис en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('descEs', 'Опис es')->hideOnIndex()->setRequired(false);
        }
        yield HtmlField::new('desc2Uk', 'Опис 2 uk')->hideOnIndex()
            ->setHelp('Другий блок - під таблицею цін.');
        yield HtmlField::new('desc2Ru', 'Опис 2 ru')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('desc2En', 'Опис 2 en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('desc2Es', 'Опис 2 es')->hideOnIndex()->setRequired(false);
        }
        yield HtmlField::new('desc3Uk', 'Опис 3 uk')->hideOnIndex()
            ->setHelp('Третій блок - у самому низу.');
        yield HtmlField::new('desc3Ru', 'Опис 3 ru')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('desc3En', 'Опис 3 en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('desc3Es', 'Опис 3 es')->hideOnIndex()->setRequired(false);
        }
        yield TextField::new('tabTitleUk', 'Підпис вкладки цін uk')->hideOnIndex();
        yield TextField::new('tabTitleRu', 'Підпис вкладки цін ru')->hideOnIndex();
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('tabTitleEn', 'Підпис вкладки цін en')->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('tabTitleEs', 'Підпис вкладки цін es')->hideOnIndex()->setRequired(false);
        }

        yield AdminTabs::faq();
        yield CollectionField::new('faqUk', 'FAQ uk')->hideOnIndex()
            ->setEntryType(ServiceFaqItemType::class)
            ->allowAdd()->allowDelete()
            ->setHelp('Питання і відповіді внизу сторінки. Потрапляють у мікророзмітку FAQ.');
        yield CollectionField::new('faqRu', 'FAQ ru')->hideOnIndex()
            ->setEntryType(ServiceFaqItemType::class)
            ->allowAdd()->allowDelete()
            ->setHelp('Порядок пунктів у ru має збігатися з uk');
        if (\in_array('en', $this->locales, true)) {
            yield CollectionField::new('faqEn', 'FAQ en')->hideOnIndex()
                ->setEntryType(ServiceFaqItemType::class)
                ->allowAdd()->allowDelete()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield CollectionField::new('faqEs', 'FAQ es')->hideOnIndex()
                ->setEntryType(ServiceFaqItemType::class)
                ->allowAdd()->allowDelete()->setRequired(false);
        }

        yield from $this->extraTabs('item', 'Набір полів задає пак сайту (app.custom_fields). Показуються таблицею на сторінці й у картці.');

        yield from $this->relationsTab('item');

        yield from $this->seoTab();

        // індикатор перекладу в списку (той самий titleRu, інший рендер)
        yield TextField::new('titleRu', 'Назва ru')->onlyOnIndex()
            ->formatValue(static fn ($v) => $v !== null && $v !== '' ? '✓' : '—');
    }
}
