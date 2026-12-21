<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServiceCity;
use App\Form\ServiceFaqItemType;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\BooleanField;
use EasyCorp\Bundle\EasyAdminBundle\Field\CollectionField;
use EasyCorp\Bundle\EasyAdminBundle\Field\FormField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IdField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ADMIN')]
class ServiceCityCrudController extends AbstractCrudController
{
    use CancelActionTrait;
    use FieldHintTrait;

    /** У списку виноситься наперед: назва міста, а не хост */
    private const INDEX_PRIMARY = 'nameNomUk';

    /** @param list<string> $locales app.locales — вкладка English лише там, де en увімкнено (22.10.2026) */
    public function __construct(
        #[Autowire('%app.locales%')]
        private readonly array $locales = ['uk', 'ru'],
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return ServiceCity::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Місто сервісу')
            ->setEntityLabelInPlural('Міста сервісів')
            ->setDefaultSort(['site' => 'ASC', 'isApex' => 'DESC'])
            ->setEntityPermission('ROLE_ADMIN');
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
        yield AssociationField::new('site', 'Сайт')->setColumns(6);
        yield TextField::new('host', 'Хост')->setColumns(6)
            ->setHelp('Прод-хост: апекс (example.com.ua), піддомен (kharkiv.example.com.ua) '
                . 'або окремий домен міста');
        yield TextField::new('slug', 'Slug')->setColumns(6)
            ->setHelp('Dev-хост = <slug>.<site>.localhost. Міняти обережно.');
        yield FormField::addRow();
        yield TextField::new('apexPath', 'Адреса на основному сайті')->setColumns(6)
            ->setHelp('Напр. kharkiv: сайт міста працює в /kharkiv/, усі адреси піддомену переносяться 301 у цю теку.');

        yield BooleanField::new('isApex', 'Апекс')->setColumns(6)
            ->setHelp('Головне місто бренду; живе на апекс-домені й dev-хості без піддомена');
        yield BooleanField::new('active', 'Активне')->setColumns(6);

        yield FormField::addFieldset('Аналітика та індексація');
        yield TextareaField::new('apexIndexPaths', 'Шляхи теки для індексації')
            ->hideOnIndex()->setColumns(6)
            ->setHelp('По одному шляху на рядок, без теки та префікса мови. * — усі сторінки. Порожнє поле — лише /.');
        yield BooleanField::new('noindex', 'Місто в розробці (noindex)')->setColumns(6)
            ->setHelp('Закриває місто від пошуковиків: meta robots, robots.txt і карта сайту');
        yield TextField::new('gtmId', 'Лічильник аналітики')->hideOnIndex()->setColumns(6)
            ->setHelp(
                'Вставте сюди код, який дав Google - цілком, разом зі script. '
                . 'Ідентифікатор витягнеться сам і стане куди треба: GTM-… у head і body, '
                . 'G-… або AW-… окремим тегом у head. Можна вставити й сам ідентифікатор. '
                . 'Порожньо - діє GTM сайту з «Налаштування сайту» (якщо задано), інакше лічильника не буде. '
                . 'Заповнене поле міста має пріоритет: GTM сайту в цьому місті не виводиться.'
            );

        yield FormField::addTab('Контакти', 'fa fa-address-book');
        yield TextField::new('phone', 'Телефон')->hideOnIndex()->setColumns(6)
            ->setHelp(
                'Номер у шапці й у кнопках дзвінка. Кліки по ньому рахуються в аналітиці як подія '
                . 'phone_click.'
            );
        yield TextField::new('email', 'Публічний email')->hideOnIndex()->setColumns(6)
            ->setHelp('Показується у футері та на сторінці контактів');
        yield TextField::new('viber', 'Viber')->hideOnIndex()->setColumns(4)
            ->setHelp('Номер у міжнародному форматі: 380969293247 (можна з +, пробілами — зайве приберемо). Порожньо = кнопки нема. Кліки — подія messenger_click.');
        yield TextField::new('telegram', 'Telegram')->hideOnIndex()->setColumns(4)
            ->setHelp('Username без @ (або посилання t.me/…). Порожньо = кнопки нема.');
        yield TextField::new('whatsapp', 'WhatsApp')->hideOnIndex()->setColumns(4)
            ->setHelp('Номер у міжнародному форматі: 380969293247. Порожньо = кнопки нема.');
        yield TextField::new('leadEmails', 'Пересилка заявок')->hideOnIndex()->setColumns(12)
            ->setHelp('Адреси через кому; порожньо = заявки йдуть на публічний email');
        yield TextField::new('hours', 'Години роботи')->hideOnIndex()->setColumns(6)
            ->setHelp('Графік, як його видно на сайті: «Пн-Нд, 9:00-21:00».');
        yield FormField::addFieldset('Адреса')->setHelp('Показується у футері. Кілька адрес - кожна з нового рядка; у розмітку Google іде лише перший рядок. Порожньо - адреси на сайті немає.');
        yield TextareaField::new('addressUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextareaField::new('addressRu', 'ru')->hideOnIndex()->setColumns(12)
            ->setHelp('Порожньо - на ru-сторінках буде українська.');
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('addressEn', 'en')->hideOnIndex()->setColumns(12);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('addressEs', 'es')->hideOnIndex()->setColumns(12);
        }
        yield FormField::addFieldset('«Про нас»: де працюємо')->setHelp('Абзац під заголовком «Де ми працюємо» на сторінці «Про нас»: райони й передмістя цього міста. Порожньо - розділу не буде.');
        yield TextareaField::new('aboutWhereUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextareaField::new('aboutWhereRu', 'ru')->hideOnIndex()->setColumns(12);
        if (\in_array('en', $this->locales, true)) {
            yield TextareaField::new('aboutWhereEn', 'en')->hideOnIndex()->setColumns(12);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextareaField::new('aboutWhereEs', 'es')->hideOnIndex()->setColumns(12);
        }
        yield FormField::addFieldset('«Про нас» для міста')->setHelp('Повний текст сторінки «Про нас» лише для цього міста (можна з маркером <!--city-where-->). Порожньо = спільний текст бренду.');
        yield HtmlField::new('aboutUk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('aboutRu', 'ru')->hideOnIndex()->setColumns(12);
        yield FormField::addFieldset('Умова про ціни для міста')->setHelp('Один рядок лише для цього міста, напр. «Мінімальний виклик — від 1500 грн»: під таблицями цін на головній і сторінці послуги, біля підсумку калькулятора й під заголовком форми заявки. Порожньо - рядка нема.');
        yield TextField::new('priceNoteUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextField::new('priceNoteRu', 'ru')->hideOnIndex()->setColumns(12)
            ->setHelp('Порожньо - на ru-сторінках буде українська.');
        if (\in_array('en', $this->locales, true)) {
            yield TextField::new('priceNoteEn', 'en')->hideOnIndex()->setColumns(12);
        }
        if (\in_array('es', $this->locales, true)) {
            yield TextField::new('priceNoteEs', 'es')->hideOnIndex()->setColumns(12);
        }
        yield TextField::new('mapEmbedUrl', 'Карта: посилання для вставки')->hideOnIndex()->setColumns(12)
            ->setHelp('Google Maps: «Поділитися → Вставити карту», скопіювати адресу з src="…". Порожньо - блок карти на контактах не показуємо');
        yield TextField::new('mapLinkUrl', 'Карта: посилання на листинг')->hideOnIndex()->setColumns(12)
            ->setHelp('Куди веде кнопка «Відкрити на Google Картах»: посилання з кнопки «Поділитися» у картці компанії');
        yield FormField::addTab('Назва міста', 'fa fa-spell-check');
        yield FormField::addFieldset('Називний')->setHelp('Називний відмінок: «Київ». Використовується в назвах і перемикачі міст.');
        yield TextField::new('nameNomUk', 'uk')->setColumns(12);
        yield TextField::new('nameNomRu', 'ru')->hideOnIndex()->setColumns(12);
        yield FormField::addFieldset('Родовий')->setHelp('Родовий: «Києва» - «райони Києва».');
        yield TextField::new('nameGenUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextField::new('nameGenRu', 'ru')->hideOnIndex()->setColumns(12);
        yield FormField::addFieldset('Давальний')->setHelp('Давальний: «Києву».');
        yield TextField::new('nameDatUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextField::new('nameDatRu', 'ru')->hideOnIndex()->setColumns(12);
        yield FormField::addFieldset('Місцевий')->setHelp('«у Києві» - без прийменника');
        yield TextField::new('nameLocUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextField::new('nameLocRu', 'ru')->hideOnIndex()->setColumns(12);

        yield FormField::addTab('Тексти головної', 'fa fa-align-left');
        yield FormField::addFieldset('H1')->setHelp('Заголовок H1 головної сторінки міста.');
        yield TextField::new('introTitleUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextField::new('introTitleRu', 'ru')->hideOnIndex()->setColumns(12);
        yield FormField::addFieldset('Інтро')->setHelp('Текст під заголовком на головній.');
        yield HtmlField::new('introTextUk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('introTextRu', 'ru')->hideOnIndex()->setColumns(12);
        yield FormField::addFieldset('Блок 2')->setHelp('Другий блок тексту головної - під переліком послуг.');
        yield HtmlField::new('text2Uk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('text2Ru', 'ru')->hideOnIndex()->setColumns(12);
        yield FormField::addFieldset('Блок 3')->setHelp('Третій блок - під таблицею цін.');
        yield HtmlField::new('text3Uk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('text3Ru', 'ru')->hideOnIndex()->setColumns(12);
        yield FormField::addFieldset('Інтро районів')->setHelp('Вступний текст на сторінці переліку районів.');
        yield HtmlField::new('districtsIntroUk', 'uk')->hideOnIndex()->setColumns(12);
        yield HtmlField::new('districtsIntroRu', 'ru')->hideOnIndex()->setColumns(12);

        if (\in_array('en', $this->locales, true)) {
            yield HtmlField::new('districtsIntroEn', 'Інтро районів en')->hideOnIndex()->setColumns(6);
        }
        if (\in_array('es', $this->locales, true)) {
            yield HtmlField::new('districtsIntroEs', 'Інтро районів es')->hideOnIndex()->setColumns(6);
        }
        yield FormField::addTab('FAQ', 'fa fa-circle-question');
        yield FormField::addFieldset('FAQ')->setHelp('Питання і відповіді на головній. Потрапляють у мікророзмітку FAQ.');
        yield CollectionField::new('faqUk', 'uk')->hideOnIndex()->setColumns(12)
            ->setEntryType(ServiceFaqItemType::class)
            ->allowAdd()->allowDelete();
        yield CollectionField::new('faqRu', 'ru')->hideOnIndex()->setColumns(12)
            ->setEntryType(ServiceFaqItemType::class)
            ->allowAdd()->allowDelete()
            ->setHelp('Порядок пунктів у ru має збігатися з uk');

        yield FormField::addTab('SEO', 'fa fa-magnifying-glass');
        yield FormField::addFieldset('Meta title')->setHelp('До ~60 символів');
        yield TextField::new('metaTitleUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextField::new('metaTitleRu', 'ru')->hideOnIndex()->setColumns(12);
        yield FormField::addFieldset('Meta description')->setHelp('~150-160 символів');
        yield TextareaField::new('metaDescUk', 'uk')->hideOnIndex()->setColumns(12);
        yield TextareaField::new('metaDescRu', 'ru')->hideOnIndex()->setColumns(12);

        if (\in_array('en', $this->locales, true)) {
            yield FormField::addTab('English', 'fa fa-language');
            yield TextField::new('nameNomEn', 'Назва міста en')->hideOnIndex()->setColumns(6)
                ->setHelp('Без фолбеку на uk: порожньо — назва з поля uk.');
            yield TextField::new('introTitleEn', 'H1 en')->hideOnIndex()->setColumns(6);
            yield HtmlField::new('introTextEn', 'Інтро en')->hideOnIndex()->setColumns(12);
            yield HtmlField::new('text2En', 'Блок 2 en')->hideOnIndex()->setColumns(6);
            yield HtmlField::new('text3En', 'Блок 3 en')->hideOnIndex()->setColumns(6);
            yield HtmlField::new('aboutEn', '«Про нас» для міста (en)')->hideOnIndex()->setColumns(12);
            yield CollectionField::new('faqEn', 'FAQ en')->hideOnIndex()->setColumns(12)
                ->setEntryType(ServiceFaqItemType::class)
                ->allowAdd()->allowDelete();
            yield TextField::new('metaTitleEn', 'Meta title en')->hideOnIndex()->setColumns(6);
            yield TextareaField::new('metaDescEn', 'Meta description en')->hideOnIndex()->setColumns(6);
        }
        if (\in_array('es', $this->locales, true)) {
            yield FormField::addTab('English', 'fa fa-language');
            yield TextField::new('nameNomEs', 'Назва міста es')->hideOnIndex()->setColumns(6)
                ->setHelp('Без фолбеку на uk: порожньо — назва з поля uk.');
            yield TextField::new('introTitleEs', 'H1 es')->hideOnIndex()->setColumns(6);
            yield HtmlField::new('introTextEs', 'Інтро es')->hideOnIndex()->setColumns(12);
            yield HtmlField::new('text2Es', 'Блок 2 es')->hideOnIndex()->setColumns(6);
            yield HtmlField::new('text3Es', 'Блок 3 es')->hideOnIndex()->setColumns(6);
            yield HtmlField::new('aboutEs', '«Про нас» для міста (en)')->hideOnIndex()->setColumns(12);
            yield CollectionField::new('faqEs', 'FAQ es')->hideOnIndex()->setColumns(12)
                ->setEntryType(ServiceFaqItemType::class)
                ->allowAdd()->allowDelete();
            yield TextField::new('metaTitleEs', 'Meta title es')->hideOnIndex()->setColumns(6);
            yield TextareaField::new('metaDescEs', 'Meta description es')->hideOnIndex()->setColumns(6);
        }
    }
}
