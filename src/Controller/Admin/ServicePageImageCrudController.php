<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServicePageImage;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\Field;
use EasyCorp\Bundle\EasyAdminBundle\Field\ImageField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Vich\UploaderBundle\Form\Type\VichImageType;

/**
 * Рядок галереї сторінки (ServicePageImage). Окремого пункту меню нема: форма вбудована у вкладку «Галерея»
 * сторінки (ServicePageCrudController, CollectionField::useEntryCrudForm).
 */
#[IsGranted('ROLE_MODERATOR')]
class ServicePageImageCrudController extends AbstractCrudController
{
    use FieldHintTrait;

    /** Мови розгортання (app.locales): які підписи показувати у формі */
    public function __construct(
        #[Autowire('%app.locales%')]
        private readonly array $locales = ['uk', 'ru'],
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return ServicePageImage::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Зображення сторінки')
            ->setEntityLabelInPlural('Зображення сторінок')
            ->setDefaultSort(['position' => 'ASC'])
            ->setEntityPermission('ROLE_MODERATOR');
    }

    public function configureFields(string $pageName): iterable
    {
        yield from $this->withHints($this->fieldList());
    }

    private function fieldList(): iterable
    {
        yield Field::new('imageFile', 'Зображення')
            ->setFormType(VichImageType::class)
            ->setFormTypeOptions([
                'allow_delete' => false,
                'download_uri' => false,
                'image_uri' => true,
            ])
            ->setHelp('JPG/PNG/WebP до 10 МБ. Скан показується цілком, без обрізання; клік відкриває оригінал.')
            ->setColumns(12)
            ->onlyOnForms();
        yield ImageField::new('imageName', 'Зображення')->setBasePath('/media/service_page')->onlyOnIndex();
        yield TextField::new('captionUk', 'Підпис uk')
            ->setHelp('Під зображенням і в alt: «Ліцензія МОЗ на медичну практику».');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('captionEn', 'Підпис en')->setRequired(false)
                ->setHelp('Порожньо = український підпис.');
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('captionEs', 'Підпис es')->setRequired(false)
                ->setHelp('Порожньо = український підпис.');
        }
        yield TextField::new('captionRu', 'Підпис ru')
            ->setHelp('Порожньо = український підпис.');
        yield IntegerField::new('position', 'Порядок')->setColumns(2)
            ->setHelp('Менше = раніше.');
    }
}
