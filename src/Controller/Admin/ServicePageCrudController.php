<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServicePage;
use App\Form\ExtraFieldsType;
use App\ServiceSite\CustomFields;
use App\ServiceSite\RootSlugs;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Сторінки app.pages (ServicePage): вакансії, ліцензії, будь-який текст поза каталогом, від кореня сайту.
 * Пункт меню є лише з app.pages: true (DashboardController).
 */
#[IsGranted('ROLE_MODERATOR')]
class ServicePageCrudController extends AbstractCrudController
{
    use CancelActionTrait;
    use FieldHintTrait;
    use ImageFieldsTrait;
    use RootSlugConstraintsTrait;

    /** Додаткові поля з паку (app.custom_fields.page); RootSlugs — збіг адреси з послугою, категорією, фіксованим розділом */
    public function __construct(
        private readonly CustomFields $customFields,
        private readonly RootSlugs $rootSlugs,
        #[Autowire('%app.locales%')]
        private readonly array $locales = ['uk', 'ru'],
    ) {
    }

    /** У списку виноситься наперед: заголовок сторінки, а не сайт */
    private const INDEX_PRIMARY = 'titleUk';

    public static function getEntityFqcn(): string
    {
        return ServicePage::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Сторінка')
            ->setEntityLabelInPlural('Сторінки')
            ->setDefaultSort(['site' => 'ASC', 'parent' => 'ASC', 'position' => 'ASC'])
            ->setSearchFields(array_merge(['titleUk', 'titleRu', 'slugUk', 'slugRu'], \in_array('en', $this->locales, true) ? ['titleEn', 'slugEn'] : [], \in_array('es', $this->locales, true) ? ['titleEs', 'slugEs'] : []))
            ->setEntityPermission('ROLE_MODERATOR');
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('site', 'Сайт'))
            ->add(EntityFilter::new('parent', 'Батьківська')->autocomplete())
            ->add(BooleanFilter::new('active', 'Активна'));
    }

    public function configureActions(Actions $actions): Actions
    {
        return $this->addCancelAction($actions);
    }

    /**
     * Батька з дочірніми не видаляємо: зовнішній ключ (SET NULL) тихо переніс би їх у корінь сайту з новими адресами,
     * а каскад зніс би всі вакансії розділу. Спершу перенести або видалити дочірні.
     */
    public function deleteEntity(EntityManagerInterface $entityManager, $entityInstance): void
    {
        if ($entityInstance instanceof ServicePage && !$entityInstance->getChildren()->isEmpty()) {
            $this->addFlash('danger', sprintf('Сторінку «%s» не видалено: у неї є дочірні (%d). Спершу перенесіть або видаліть їх.',
                htmlspecialchars((string) $entityInstance->getTitleUk(), \ENT_QUOTES), $entityInstance->getChildren()->count())); // флеші EasyAdmin — |raw

            return;
        }
        parent::deleteEntity($entityManager, $entityInstance);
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
        yield FormField::addFieldset('Розміщення');
        yield AssociationField::new('site', 'Сайт')->hideOnIndex()->setColumns(6)
            ->setHelp('Бренд (сайт), якому належить сторінка.');
        yield AssociationField::new('parent', 'Батьківська сторінка')->setColumns(6)
            ->autocomplete()
            ->setQueryBuilder(static fn (QueryBuilder $qb): QueryBuilder => $qb->leftJoin('entity.parent', 'up')->andWhere('up.parent IS NULL'))
            ->setHelp('Порожньо = адреса /<слаг>/. Обрано «Вакансії» = /vakansii/<слаг>/, і сторінка з’явиться в списку на «Вакансіях». '
                . 'Адреса — до трьох сегментів: батьком може бути сторінка першого або другого рівня. Пошук — за назвою чи слагом.');
        yield FormField::addFieldset('Заголовок і адреса');
        yield TextField::new('titleUk', 'Заголовок uk')->setRequired(!array_intersect(['en', 'es'], $this->locales) || \in_array('uk', $this->locales, true))->setFormTypeOption('empty_data', '')->setColumns(6)
            ->setHelp('H1 сторінки і назва в списках, футері, хлібних крихтах.');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('titleEn', 'Заголовок en')->setColumns(6)->hideOnIndex()->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('titleEs', 'Заголовок es')->setColumns(6)->hideOnIndex()->setRequired(false);
        }
        yield TextField::new('titleRu', 'Заголовок ru')->hideOnIndex()->setColumns(6)
            ->setHelp('Порожньо - показується український заголовок.');
        yield TextField::new('h1Uk', 'H1 uk')->hideOnIndex()->setColumns(6)
            ->setHelp('Якщо H1 має бути довшим за назву в меню й крихтах. Порожньо = заголовок.');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('h1En', 'H1 en')->hideOnIndex()->setColumns(6)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('h1Es', 'H1 es')->hideOnIndex()->setColumns(6)->setRequired(false);
        }
        yield TextField::new('h1Ru', 'H1 ru')->hideOnIndex()->setColumns(6)
            ->setHelp('Порожньо = заголовок ru, далі H1 uk.');
        yield TextField::new('slugUk', 'Слаг uk')->setRequired(!array_intersect(['en', 'es'], $this->locales) || \in_array('uk', $this->locales, true))->setFormTypeOption('empty_data', '')->hideOnIndex()->setColumns(6)
            ->setFormTypeOption('constraints', $this->rootSlugConstraints('uk'))
            ->setHelp('Частина адреси латиницею: licenzii-i-sertifikaty → /licenzii-i-sertifikaty/. ⚠️ Зміна ламає посилання, які вже є в Google. '
                . 'Не може збігатися зі слагом послуги, категорії чи фіксованого розділу (about, contacts, services…).');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('slugEn', 'Слаг en')->hideOnIndex()->setColumns(6)
                ->setFormTypeOption('constraints', $this->rootSlugConstraints('en'))->setRequired(false)->setHelp('Порожньо = використовується український слаг');
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('slugEs', 'Слаг es')->hideOnIndex()->setColumns(6)
                ->setFormTypeOption('constraints', $this->rootSlugConstraints('es'))->setRequired(false)->setHelp('Порожньо = використовується український слаг');
        }
        yield TextField::new('slugRu', 'Слаг ru')->hideOnIndex()->setColumns(6)
            ->setFormTypeOption('constraints', $this->rootSlugConstraints('ru'))
            ->setHelp('Порожньо = український слаг: /ru/<слаг uk>/.');
        yield TextField::new('slugUk', 'Адреса')->onlyOnIndex()
            ->formatValue(static fn ($v, ?ServicePage $p) => $p !== null ? '/' . $p->path('uk') . '/' : '');
        yield FormField::addFieldset('Шаблон');
        yield TextField::new('template', 'Шаблон')->setColumns(6)
            ->setHelp('page — текст; hub — текст і картки послуг, обраних нижче; sitemap — текст і автоматична карта сайту (каталог, '
                . 'сторінки, блог, розділи; без noindex); form:<ключ> — текст і форма services/page/form/<ключ>.html.twig з паку чи рушія '
                . '(form:lead — стандартна форма заявки); view:<ключ> — уся сторінка шаблоном паку services/page/view/<ключ>.html.twig (калькулятор, свій JS); folder — розділ без власної сторінки: /<розділ>/<дочірня>/ працює, /<розділ>/ — 404.');
        yield AssociationField::new('items', 'Послуги хаба')->hideOnIndex()->setColumns(6)
            ->setFormTypeOption('by_reference', false)
            ->setHelp('Лише для шаблону hub: картки цих послуг (будь-яких категорій цього сайту) у порядку каталогу. '
                . 'Вимкнені й не надавані в місті не показуються.');
        yield FormField::addFieldset('Показ');
        yield IntegerField::new('position', 'Порядок')->setColumns(4)
            ->setHelp('Порядок серед сторінок одного батька і в футері: менше число — вище.');
        yield BooleanField::new('inFooter', 'У футері')->setColumns(4)
            ->setHelp('Посилання на сторінку в нижньому меню сайту, поруч із «Контактами».');
        yield BooleanField::new('active', 'Активна')->setColumns(4)
            ->setHelp('Вимкнена сторінка (і всі її дочірні) віддає 404 і зникає з карти сайту.');
        yield BooleanField::new('noindex', 'Не індексувати')->setColumns(4)
            ->setHelp('noindex, follow (meta і X-Robots-Tag), поза sitemap і HTML-картою; дочірні теж.');
        yield BooleanField::new('inSitemap', 'У карті сайту')->hideOnIndex()->setColumns(4)
            ->setHelp('Вимкнено — сторінка індексується, але її нема в sitemap.xml і HTML-карті. Сторінки з noindex там не буває ніколи.');
        yield AssociationField::new('hiddenCities', 'Не показувати в містах')->hideOnIndex()->setColumns(6)
            ->setFormTypeOption('by_reference', false)
            ->setHelp('На хостах цих міст (філій) сторінка віддає 404 і її нема в карті сайту й футері. Порожньо = на всіх.');
        yield FormField::addFieldset('Обкладинка');
        yield from $this->imageFields('/media/service_page');

        yield FormField::addTab('Текст', 'fa fa-align-left');
        yield TextareaField::new('leadUk', 'Вступ uk')->hideOnIndex()->setColumns(6)
            ->setHelp('Абзац під заголовком; він же опис у списку дочірніх і meta description, якщо свого нема.');
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('leadEn', 'Вступ en')->hideOnIndex()->setColumns(6)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('leadEs', 'Вступ es')->hideOnIndex()->setColumns(6)->setRequired(false);
        }
        yield TextareaField::new('leadRu', 'Вступ ru')->hideOnIndex()->setColumns(6);
        yield HtmlField::new('descUk', 'Текст uk')->hideOnIndex()->setColumns(12)
            ->setHelp('Основний текст сторінки.');
        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('descEn', 'Текст en')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('descEs', 'Текст es')->hideOnIndex()->setColumns(12)->setRequired(false);
        }
        yield HtmlField::new('descRu', 'Текст ru')->hideOnIndex()->setColumns(12);

        yield FormField::addTab('Галерея', 'fa fa-images');
        yield CollectionField::new('images', 'Зображення')->hideOnIndex()->setColumns(12)
            ->useEntryCrudForm(ServicePageImageCrudController::class)
            ->setFormTypeOption('by_reference', false)
            ->allowAdd()->allowDelete()
            ->setHelp('Скани ліцензій і сертифікатів, фото: сіткою під текстом, без обрізання, клік відкриває оригінал.');

        if ($this->customFields->has('page')) {
            yield FormField::addTab('Додаткові поля', 'fa fa-list');
            yield Field::new('extra', 'Додаткові поля')->hideOnIndex()->setFormType(ExtraFieldsType::class)
                ->setFormTypeOption('record_type', 'page')
                ->setHelp('Набір полів задає пак сайту (app.custom_fields.page).');
        }

        yield FormField::addTab('SEO', 'fa fa-magnifying-glass');
        yield TextField::new('metaTitleUk', 'Meta title uk')->hideOnIndex()->setColumns(6)
            ->setHelp('До ~60 символів; порожньо = «Заголовок - назва сайту».');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('metaTitleEn', 'Meta title en')->hideOnIndex()->setColumns(6)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('metaTitleEs', 'Meta title es')->hideOnIndex()->setColumns(6)->setRequired(false);
        }
        yield TextField::new('metaTitleRu', 'Meta title ru')->hideOnIndex()->setColumns(6);
        yield TextareaField::new('metaDescUk', 'Meta description uk')->hideOnIndex()->setColumns(6)
            ->setHelp('~150-160 символів; порожньо = вступ.');
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('metaDescEn', 'Meta description en')->hideOnIndex()->setColumns(6)->setRequired(false);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('metaDescEs', 'Meta description es')->hideOnIndex()->setColumns(6)->setRequired(false);
        }
        yield TextareaField::new('metaDescRu', 'Meta description ru')->hideOnIndex()->setColumns(6);

        yield TextField::new('titleRu', 'ru')->onlyOnIndex()
            ->formatValue(static fn ($v) => $v !== null && $v !== '' ? '✓' : '—');
    }
}
