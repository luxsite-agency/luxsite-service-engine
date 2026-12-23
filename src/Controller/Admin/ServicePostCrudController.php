<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServicePost;
use App\ServiceSite\CustomFields;
use App\ServiceSite\PostSections;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\BooleanFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_MODERATOR')]
class ServicePostCrudController extends AbstractCrudController
{
    use ExtraTabsTrait;

    use CancelActionTrait;
    use SeoTabTrait;
    use RelationsTabTrait;
    use FieldHintTrait;
    use ImageFieldsTrait;

    /**
     * Додаткові поля запису з паку (app.custom_fields); мови розгортання (app.locales) — які мовні поля показувати:
     * uk/ru на сайтах як були, англійські — лише там, де en увімкнено (22.10.2026).
     *
     * @param list<string> $locales
     */
    public function __construct(
        private readonly CustomFields $customFields,
        #[Autowire('%app.locales%')]
        private readonly array $locales = ['uk', 'ru'],
        private readonly ?PostSections $sections = null,
    ) {
    }

    /**
     * Вибір розділу (app.post_sections) — лише коли розділів більше одного: ключ => ключ; без вибору — типовий.
     *
     * @return array<string, string>|null
     */
    private function sectionChoices(): ?array
    {
        $keys = $this->sections?->keys() ?? [];

        return \count($keys) > 1 ? array_combine($keys, $keys) : null;
    }

    private function has(string $locale): bool
    {
        return \in_array($locale, $this->locales, true);
    }

    /** У списку виноситься наперед: заголовок статті, а не сайт */
    private const INDEX_PRIMARY = 'titleUk';

    public static function getEntityFqcn(): string
    {
        return ServicePost::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Пост блогу')
            ->setEntityLabelInPlural('Блог сервісів')
            ->setDefaultSort(['publishedAt' => 'DESC'])
            ->setSearchFields(array_merge(['titleUk', 'titleRu', 'slugUk', 'slugRu'], $this->has('en') ? ['titleEn', 'slugEn'] : [], $this->has('es') ? ['titleEs', 'slugEs'] : []))
            ->setEntityPermission('ROLE_MODERATOR');
    }

    public function configureFilters(Filters $filters): Filters
    {
        $filters
            ->add(EntityFilter::new('site', 'Сайт'))
            ->add(BooleanFilter::new('active', 'Активний'));
        if (($choices = $this->sectionChoices()) !== null) {
            $filters->add(ChoiceFilter::new('section', 'Розділ')->setChoices($choices));
        }

        return $filters;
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

        yield AdminTabs::main();
        yield AssociationField::new('site', 'Сайт')->setColumns(6)
            ->setHelp('Бренд, у блозі якого вийде стаття.');
        yield FormField::addFieldset('Заголовок і слаг');
        if ($this->has('uk')) {
            // колонки стали nullable (англомовні статті), тож обов'язковість — явно, як була
            yield TextField::new('titleUk', 'Заголовок uk')->setRequired($this->locales[0] === 'uk')
                ->setHelp('Заголовок статті.');
        }
        if ($this->has('ru')) {
            yield TextField::new('titleRu', 'Заголовок ru')->hideOnIndex();
        }
        if ($this->has('uk')) {
            yield TextField::new('slugUk', 'Слаг uk')->setRequired($this->locales[0] === 'uk')
                ->setHelp('Частина адреси латиницею. ⚠️ Після публікації краще не міняти.');
        }
        if ($this->has('ru')) {
            yield TextField::new('slugRu', 'Слаг ru')->hideOnIndex()
                ->setHelp('Порожньо = використовується український слаг');
        }
        if ($this->has('en')) {
            yield TextField::new('titleEn', 'Заголовок en')->setRequired($this->locales[0] === 'en')
                ->setHelp('Стаття існує англійською, лише коли є і заголовок, і слаг en.');
            yield TextField::new('slugEn', 'Слаг en')->setRequired($this->locales[0] === 'en')
                ->setHelp('Частина адреси латиницею. ⚠️ Після публікації краще не міняти.');
        }
        if ($this->has('es')) {
            yield TextField::new('titleEs', 'Заголовок es')->setRequired($this->locales[0] === 'es')
                ->setHelp('Стаття існує іспанською, лише коли є і заголовок, і слаг en.');
            yield TextField::new('slugEs', 'Слаг es')->setRequired($this->locales[0] === 'es')
                ->setHelp('Частина адреси латиницею. ⚠️ Після публікації краще не міняти.');
        }
        yield from $this->h1Fields(array_filter($this->formLangs(), fn (string $l): bool => $l !== 'ru' || $this->has('ru'), \ARRAY_FILTER_USE_KEY));
        if (($choices = $this->sectionChoices()) !== null) {
            yield ChoiceField::new('section', 'Розділ')->setChoices($choices)->setColumns(6)
                ->setFormTypeOption('placeholder', sprintf('типовий (%s)', $this->sections?->defaultKey()))
                ->setRequired(false)
                ->setHelp('Розділ статей — від нього залежить адреса статті (/<префікс розділу>/<слаг>/). Порожньо — типовий розділ. Зміна розділу переносить статтю: стара адреса відповідає 301 сама.');
        }
        yield FormField::addFieldset('Публікація');
        yield DateTimeField::new('publishedAt', 'Опубліковано')->setColumns(6)
            ->setHelp('Порожньо = чернетка, на сайті не видно');
        yield BooleanField::new('active', 'Активний')->setColumns(6)
            ->setHelp('Вимкнена стаття зникає з блогу і з карти сайту.');
        yield BooleanField::new('noindex', 'Не індексувати')->hideOnIndex()->setColumns(6)
            ->setHelp('noindex, follow (meta і X-Robots-Tag), поза sitemap.xml і HTML-картою. Стаття лишається в блозі.');
        yield FormField::addFieldset('Зображення');
        yield from $this->imageFields('/media/service_post');
        if ($this->has('en')) {
            yield TextField::new('imageAltEn', 'Alt обкладинки en')->hideOnIndex();
        }
        if ($this->has('es')) {
            yield TextField::new('imageAltEs', 'Alt обкладинки es')->hideOnIndex();
        }

        yield AdminTabs::texts();
        yield TextareaField::new('leadUk', 'Лід uk')->hideOnIndex()
            ->setHelp('Короткий вступ: видно в списку статей і в анонсі для Google.');
        if ($this->has('ru')) {
            yield TextareaField::new('leadRu', 'Лід ru')->hideOnIndex();
        }
        if ($this->has('en')) {
            yield TextareaField::new('leadEn', 'Лід en')->hideOnIndex();
        }
        if ($this->has('es')) {
            yield TextareaField::new('leadEs', 'Лід es')->hideOnIndex();
        }
        yield HtmlField::new('descUk', 'Текст uk')->hideOnIndex()
            ->setHelp('Текст статті.');
        if ($this->has('ru')) {
            yield HtmlField::new('descRu', 'Текст ru')->hideOnIndex();
        }
        if ($this->has('en')) {
            yield HtmlField::new('descEn', 'Текст en')->hideOnIndex();
        }
        if ($this->has('es')) {
            yield HtmlField::new('descEs', 'Текст es')->hideOnIndex();
        }

        yield from $this->extraTabs('post', 'Набір полів задає пак сайту (app.custom_fields).');

        yield from $this->relationsTab('post');

        yield from $this->seoTab(langs: array_filter($this->formLangs(), fn (string $l): bool => $l !== 'ru' || $this->has('ru'), \ARRAY_FILTER_USE_KEY));

        if ($this->has('ru')) {
            yield TextField::new('titleRu', 'Заголовок ru')->onlyOnIndex()
                ->formatValue(static fn ($v) => $v !== null && $v !== '' ? '✓' : '—');
        }
    }
}
