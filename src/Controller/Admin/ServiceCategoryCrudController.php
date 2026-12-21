<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServiceCategory;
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
class ServiceCategoryCrudController extends AbstractCrudController
{
    use ExtraTabsTrait;

    use CancelActionTrait;
    use RelationsTabTrait;
    use FieldHintTrait;
    use ImageFieldsTrait;
    use RootSlugConstraintsTrait;

    /**
     * Додаткові поля запису з паку (app.custom_fields); RootSlugs — заборонені слаги, коли категорія живе в корені
     * (схеми root і slug): слаг фіксованого розділу (services, districts, about, faq, префікс блогу…), «ru», слаг
     * сторінки app.pages чи (у slug) послуги зробив би одну з адрес недосяжною. У flat/nested обмеження нема.
     */
    public function __construct(
        private readonly CustomFields $customFields,
        private readonly RootSlugs $rootSlugs,
        #[Autowire('%app.locales%')]
        private readonly array $locales = ['uk', 'ru'],
    ) {
    }

    /** У списку виноситься наперед: назва категорії, а не сайт */
    private const INDEX_PRIMARY = 'titleUk';

    public static function getEntityFqcn(): string
    {
        return ServiceCategory::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Категорія послуг')
            ->setEntityLabelInPlural('Категорії послуг')
            ->setDefaultSort(['site' => 'ASC', 'position' => 'ASC'])
            ->setSearchFields(array_merge(['titleUk', 'titleRu', 'slugUk', 'slugRu'], \in_array('en', $this->locales, true) ? ['titleEn', 'slugEn'] : [], \in_array('es', $this->locales, true) ? ['titleEs', 'slugEs'] : []))
            ->setEntityPermission('ROLE_MODERATOR');
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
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
        yield IdField::new('id')->onlyOnIndex();

        yield FormField::addTab('Основне', 'fa fa-gear');
        yield AssociationField::new('site', 'Сайт')->setColumns(6)
            ->setHelp('Бренд (сайт), якому належить категорія.');
        yield FormField::addFieldset('Назва')->setHelp('Назва групи послуг у каталозі: «Хімчистка меблів і килимів».');
        yield TextField::new('titleUk', 'uk')->setRequired(!array_intersect(['en', 'es'], $this->locales) || \in_array('uk', $this->locales, true))->setFormTypeOption('empty_data', '')->setColumns(12);
        yield TextField::new('titleRu', 'ru')->hideOnIndex()->setColumns(12)
            ->setHelp('Порожньо - показується українська назва.');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('titleEn', 'en')->setColumns(12)->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('titleEs', 'es')->setColumns(12)->hideOnIndex()->setRequired(false);
        }
        yield FormField::addFieldset('Слаг')->setHelp(
                'Частина адреси латиницею. ⚠️ Зміна ламає всі посилання на категорію, які вже є в '
                . 'Google.'
            );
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
        yield FormField::addFieldset('Налаштування');
        yield IntegerField::new('position', 'Порядок')->setColumns(6)
            ->setHelp('Порядок у каталозі: чим менше число, тим вище категорія.');
        yield BooleanField::new('active', 'Активна')->setColumns(6)
            ->setHelp('Вимкнена категорія зникає з каталогу разом зі своїми послугами.');
        yield BooleanField::new('landing', 'Посадкова сторінка')->setColumns(6)
            ->setHelp('Так: повна сторінка категорії (верх як у послуги, лід, сітка послуг, SEO-блоки), у sitemap, з крихт і каталогу на неї є посилання. '
                . 'Ні: адреси послуг не змінюються, але сторінка категорії noindex, без sitemap і без посилань на неї. Діє в схемах URL зі сторінками категорій (nested, root, slug).');
        yield BooleanField::new('noindex', 'Не індексувати')->hideOnIndex()->setColumns(6)
            ->setHelp('Посадкова сторінка лишається (крихти, посилання з каталогу), але noindex, follow (meta і X-Robots-Tag), без sitemap і HTML-карти. '
                . 'Послуг категорії не стосується.');
        yield FormField::addFieldset('Зображення');
        yield from $this->imageFields('/media/service_category');

        yield FormField::addTab('Тексти', 'fa fa-align-left');
        yield FormField::addFieldset('Лід')->setHelp('Вступ під заголовком сторінки категорії. Порожньо = нема.');
        yield TextareaField::new('leadUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextareaField::new('leadRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('leadEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('leadEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Опис')->setHelp('Текст угорі сторінки категорії, над переліком послуг.');
        yield HtmlField::new('descUk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('descRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('descEn', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('descEs', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Опис 2')->setHelp('Другий блок тексту - під переліком послуг.');
        yield HtmlField::new('desc2Uk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('desc2Ru', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('desc2En', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('desc2Es', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield FormField::addFieldset('Опис 3')->setHelp('Третій блок - у самому низу сторінки.');
        yield HtmlField::new('desc3Uk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('desc3Ru', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('desc3En', 'en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('desc3Es', 'es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }

        yield FormField::addTab('FAQ', 'fa fa-circle-question');
        yield FormField::addFieldset('FAQ')->setHelp('Питання і відповіді внизу сторінки категорії (мікророзмітка FAQ).');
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

        yield from $this->extraTabs('category', 'Набір полів задає пак сайту (app.custom_fields).');

        yield from $this->relationsTab('category');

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

        yield TextField::new('titleRu', 'ru')->onlyOnIndex()
            ->formatValue(static fn ($v) => $v !== null && $v !== '' ? '✓' : '—');
    }
}
