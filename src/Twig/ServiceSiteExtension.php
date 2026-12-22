<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Twig;

use App\Entity\ServiceItem;
use App\Entity\ServicePost;
use App\Entity\ServiceSite;
use App\Entity\ServiceCity;
use App\EventSubscriber\ServiceHostSubscriber;
use App\Entity\ServiceDistrict;
use App\Repository\ServiceCityRepository;
use App\Repository\ServiceDistrictRepository;
use App\Repository\ServiceItemCityRepository;
use App\Repository\ServiceItemRepository;
use App\Repository\ServicePageRepository;
use App\Repository\ServicePostRepository;
use App\ServiceSite\CalculatorAvailability;
use App\ServiceSite\CatalogUrls;
use App\ServiceSite\CustomFields;
use App\ServiceSite\DistrictLive;
use App\ServiceSite\SiteLocales;
use App\ServiceSite\LeadConsent;
use App\ServiceSite\LeadFields;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Бренди платформи різні: сайт працює на послуги, тож блог тут не напрям:
 * порожній розділ не повинен світитись ні в меню, ні в
 * карті сайту, тож наявність блогу перевіряється по факту публікацій.
 */
final class ServiceSiteExtension extends AbstractExtension implements \Symfony\Contracts\Service\ResetInterface
{
    /** @var array<string, bool> memo на запит: сайт + мова, меню рендериться двічі (шапка + підвал) */
    private array $hasBlog = [];

    /** @var array<int, int> memo на запит: активних міст сайту (title і H1 відгуків) */
    private array $activeCityCount = [];

    public function __construct(
        private readonly ServicePostRepository $posts,
        private readonly ServiceCityRepository $cities,
        private readonly CalculatorAvailability $calculator,
        private readonly CatalogUrls $catalogUrls,
        private readonly UrlGeneratorInterface $urls,
        private readonly ServiceItemCityRepository $itemTexts,
        private readonly RequestStack $requests,
        private readonly ServiceItemRepository $items,
        /** @var array<string, string> app.brand_name: {uk: …, ru: …} */
        #[Autowire('%app.brand_name%')]
        private readonly array $brandNames = [],
        /** app.reviews.title_city: auto | always | never */
        #[Autowire('%app.reviews.title_city%')]
        private readonly string $reviewsTitleCity = 'auto',
        /** @var array<string, array<string, string>> app.page_meta: маршрут → {title_uk, title_ru, desc_uk, desc_ru} */
        #[Autowire('%app.page_meta%')]
        private readonly array $pageMeta = [],
        private readonly ?CustomFields $customFields = null,
        private readonly ?ServicePageRepository $pages = null,
        #[Autowire('%app.pages%')]
        private readonly bool $pagesEnabled = false,
        private readonly ?SiteLocales $siteLocales = null,
        private readonly ?\App\ServiceSite\FixedPages $fixedPages = null,
        private readonly ?ServiceDistrictRepository $districts = null,
        private readonly ?LeadFields $leadFields = null,
        private readonly ?LeadConsent $leadConsent = null,
        private readonly ?\App\ServiceSite\RelationManager $relationManager = null,
        private readonly ?\App\ServiceSite\PostSections $postSections = null,
        private readonly ?\Symfony\Contracts\Translation\TranslatorInterface $translator = null,
        private readonly ?DistrictLive $districtLive = null,
        private readonly ?\App\ServiceSite\RecordPicker $recordPicker = null,
        private readonly ?\App\ServiceSite\EntityPages $entityPages = null,
        private readonly ?\App\ServiceSite\RecordList $recordList = null,
    ) {
    }

    /** Memo «чи є статті» — на запит (воркер між запитами його скидає: kernel.reset) */
    public function reset(): void
    {
        $this->hasBlog = [];
    }

    /**
     * Активні райони поточного міста (атрибут запиту service_city), згруповані за `group` мовою сторінки: [{name, districts}].
     * Порядок — position районів; група без назви (`name` = '') — ті, у кого групи нема. Район без назви цією мовою пропускається
     * (англійська сторінка не показує українського тексту). Без міста — [].
     *
     * @return list<array{name: string, districts: list<ServiceDistrict>}>
     */
    public function districtGroups(?string $locale = null): array
    {
        $request = $this->requests->getCurrentRequest();
        $city = $request?->attributes->get('service_city');
        if (!$city instanceof ServiceCity || $this->districts === null) {
            return [];
        }
        $locale ??= $request->getLocale();
        $groups = [];
        foreach ($this->districts->findActiveByCity($city) as $district) {
            if (trim((string) $district->loc('name', $locale)) === '') {
                continue;
            }
            $name = trim((string) $district->loc('group', $locale));
            $groups[$name] ??= ['name' => $name, 'districts' => []];
            $groups[$name]['districts'][] = $district;
        }

        return array_values($groups);
    }

    public function cityUrl(ServiceCity $city, string $locale): string
    {
        $prefix = $locale === $this->locales()->default() ? '' : $locale . '/';
        return $city->publicBaseUrl() . '/' . $prefix;
    }

    public function pathCity(): ?ServiceCity
    {
        $request = $this->requests->getMainRequest();
        $city = $request?->attributes->get(ServiceHostSubscriber::ATTR_CITY);
        return $city instanceof ServiceCity && $request->attributes->has(ServiceHostSubscriber::ATTR_CITY_FOLDER) ? $city : null;
    }

    /**
     * Адреса власної сторінки кейса чи учасника команди (app.entity_pages) мовою; null — сторінки нема: тип не ввімкнено,
     * запис вимкнений, без слага, без перекладу або з іншого міста (на цьому хості адреса дала б 404).
     */
    public function entityUrl(object $record, ?string $locale = null): ?string
    {
        if (!$record instanceof \App\Entity\ServiceWork && !$record instanceof \App\Entity\ServiceTeamMember) {
            return null;
        }
        $locale ??= $this->locales()->current();
        $prefix = $this->entityPages?->prefixOf(\App\ServiceSite\EntityPages::kindOfRecord($record));
        $city = $this->requests->getMainRequest()?->attributes->get(ServiceHostSubscriber::ATTR_CITY);
        if ($prefix === null || !$record->hasPublicPage() || !$record->isActive() || !$this->locales()->has($record, $locale)
            || ($city instanceof ServiceCity && $record->getCity() !== null && $record->getCity()->getId() !== $city->getId())) {
            return null;
        }

        return $this->urls->generate('sv_entity', ['prefix' => $prefix, 'slug' => $record->slug($locale), '_locale' => $locale]);
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('site_has_blog', $this->siteHasBlog(...)),
            // розділи статей (app.post_sections): чи є статті в розділі, адреса статті під префіксом її розділу, заголовки розділу
            new TwigFunction('site_has_posts', $this->siteHasPosts(...)),
            new TwigFunction('post_path', $this->postPath(...)),
            new TwigFunction('post_url', $this->postUrl(...)),
            new TwigFunction('post_section_trans', $this->postSectionTrans(...)),
            new TwigFunction('site_has_calculator', $this->siteHasCalculator(...)),
            new TwigFunction('calculator_available', $this->calculatorAvailable(...)),
            new TwigFunction('service_path', $this->servicePath(...)),
            new TwigFunction('city_url', $this->cityUrl(...)),
            new TwigFunction('path_city', $this->pathCity(...)),
            new TwigFunction('city_switcher', $this->citySwitcher(...)),
            new TwigFunction('city_in', $this->cityIn(...)),
            // райони поточного міста групами мовою сторінки — мегаменю «Локації», хаб, футер (05.11.2026)
            new TwigFunction('sv_district_groups', $this->districtGroups(...)),
            new TwigFunction('district_live', fn (ServiceDistrict $district, ?string $locale = null): bool => $this->districtLive?->isLive($district, $locale ?? $this->locales()->current()) ?? true),
            new TwigFunction('ov', $this->ov(...)),
            new TwigFunction('item_text', $this->itemText(...)),
            new TwigFunction('footer_catalog', $this->footerCatalog(...)),
            new TwigFunction('footer_pages', $this->footerPages(...)),
            new TwigFunction('site_brand', $this->siteBrand(...)),
            new TwigFunction('reviews_title_city', $this->reviewsTitleCity(...)),
            new TwigFunction('page_meta', $this->pageMeta(...)),
            new TwigFunction('custom_fields', $this->customFieldsOf(...)),
            new TwigFunction('custom_field', $this->customFieldOf(...)),
            // зв'язки між записами (app.relations): пов'язані записи мовою сторінки; reverse.key читає протилежний бік
            new TwigFunction('related', fn (object $entity, string $key, ?string $locale = null): array => $this->relationManager?->related($entity, $key, $locale) ?? []),
            // поле records блока: обрані записи в заданому порядку, мовою сторінки
            new TwigFunction('records', fn (mixed $value, ?string $locale = null): array => $this->recordPicker?->records($value, $locale) ?? []),
            // список записів сайту з фільтром, сортуванням і пагінацією: {items, total, page, pages}
            new TwigFunction('record_list', fn (string $type, array $options = [], ?string $locale = null): array => $this->recordList?->find($type, $options, $locale) ?? ['items' => [], 'total' => 0, 'page' => 1, 'pages' => 1]),
            // адреса власної сторінки запису (app.entity_pages) або null
            new TwigFunction('entity_url', fn (object $record, ?string $locale = null): ?string => $this->entityUrl($record, $locale)),
            new TwigFunction('related_primary', fn (object $entity, string $key, ?string $locale = null): ?object => $this->relationManager?->primary($entity, $key, $locale)),
            // мови розгортання й бренду (app.locales, ServiceSite.locales; 22.10.2026) — замість зашитих uk/ru
            new TwigFunction('sv_locale', fn (): string => $this->locales()->current()),
            new TwigFunction('sv_locales', fn (?ServiceSite $site = null): array => $this->locales()->enabled($site)),
            new TwigFunction('sv_default_locale', fn (): string => $this->locales()->default()),
            new TwigFunction('sv_locale_code', fn (string $locale, string $kind): string => $this->locales()->code($locale, $kind)),
            // запис є мовою сторінки (en без англійських полів — ні): меню й списки паків
            new TwigFunction('sv_has', fn (object $entity, ?string $locale = null): bool => $this->locales()->has($entity, $locale)),
            // посилання на privacy | terms: мовою сторінки, якщо нею є текст, інакше основною мовою; null — вимкнена (app.fixed_pages)
            new TwigFunction('sv_legal_path', $this->legalPath(...)),
            // посилання паку на сторінку app.pages за її uk-слагом (uk-шляхом «батько/слаг»): адреса мовою сторінки або null
            new TwigFunction('sv_page_path', $this->pagePath(...)),
            new TwigFunction('sv_path_locale', fn (): string => $this->locales()->fromPath()),
            new TwigFunction('lead_fields', $this->leadFieldsFor(...)),
            new TwigFunction('lead_consent', $this->leadConsentFor(...)),
        ];
    }

    /**
     * Чи додавати місто в title/H1 сторінки відгуків (app.reviews.title_city, власник 18.10.2026): always / never;
     * auto (і будь-яке інше значення) — так, якщо в сайту більше одного активного міста або поточне місто не апекс
     * (піддомен міста), інакше заголовки міст збігаються. Сайт одного міста на апексі — без міста.
     */
    public function reviewsTitleCity(ServiceSite $site, ServiceCity $city): bool
    {
        return match ($this->reviewsTitleCity) {
            'always' => true,
            'never' => false,
            default => !$city->isApex() || ($this->activeCityCount[(int) $site->getId()] ??= \count($this->cities->findAllActiveBySite($site))) > 1,
        };
    }

    /**
     * Коротка назва бренду мовою сторінки (власник 18.10.2026, «щоб автоматично підтягувало»): поле сайту в адмінці →
     * параметр паку app.brand_name {uk, ru} → назва сайту. Для «Відгуки клієнтів про компанію %site%» тощо.
     */
    public function siteBrand(ServiceSite $site, string $locale): string
    {
        $fromPack = (string) ($this->brandNames[$locale] ?? $this->brandNames['uk'] ?? '');

        return $site->brandName($locale) ?? ('' !== trim($fromPack) ? trim($fromPack) : $site->getName());
    }

    /**
     * Каталог для футера (app.footer_catalog): активні категорії сайту в порядку каталогу, у кожній — її активні послуги.
     * Один запит (ServiceItemRepository::findActiveBySite з join категорії); категорії без послуг не показуються.
     *
     * @return list<array{category: \App\Entity\ServiceCategory, items: list<ServiceItem>}>
     */
    public function footerCatalog(ServiceSite $site): array
    {
        $groups = [];
        $city = $this->requests->getCurrentRequest()?->attributes->get('service_city');
        // мовою без власного перекладу (en у [uk, ru, en]) — лише перекладені послуги й категорії
        $locales = $this->locales();
        foreach ($locales->only($this->items->findActiveBySite($site, $city instanceof ServiceCity ? $city : null)) as $item) {
            if (!$locales->has($item->getCategory())) {
                continue;
            }
            $cid = (int) $item->getCategory()->getId();
            $groups[$cid] ??= ['category' => $item->getCategory(), 'items' => []];
            $groups[$cid]['items'][] = $item;
        }

        return array_values($groups);
    }

    /** @var array<string, list<\App\Entity\ServicePage>> memo: id міста:мова → сторінки футера (smoke ганяє кілька хостів одним ядром) */
    private array $footerPages = [];

    /**
     * Сторінки app.pages з позначкою «У футері», видимі в поточному місті, у порядку position; app.pages: false — [].
     *
     * @return list<\App\Entity\ServicePage>
     */
    public function footerPages(ServiceSite $site): array
    {
        $city = $this->requests->getCurrentRequest()?->attributes->get('service_city');
        if (!$this->pagesEnabled || $this->pages === null || !$city instanceof ServiceCity) {
            return [];
        }

        $locale = $this->locales()->current();

        return $this->footerPages[(int) $city->getId() . ':' . $locale] ??= $this->locales()->only(array_filter(
            $this->pages->findLiveBySite($site, $city),
            static fn (\App\Entity\ServicePage $p): bool => $p->isInFooter(),
        ), $locale);
    }

    /** @var array<int, array<int, \App\Entity\ServiceItemCity>> кеш перевизначень на запит: id міста → (id послуги → тексти) */
    private array $cityItemTexts = [];

    /**
     * Текст послуги для поточного міста (атрибут запиту service_city): перевизначення ServiceItemCity, якщо є і поле
     * заповнене, інакше поле послуги. Для списків (картки в /services/, категорії, на головній, «інші послуги»),
     * де контролер не тягне override на кожну послугу: мапа міста вантажиться одним запитом і кешується на запит.
     */
    public function itemText(ServiceItem $item, string $property, string $locale): mixed
    {
        $city = $this->requests->getCurrentRequest()?->attributes->get('service_city');
        if ($city instanceof ServiceCity) {
            $cityId = (int) $city->getId();
            $this->cityItemTexts[$cityId] ??= $this->itemTexts->findByCityIndexed($city);
            $override = $this->cityItemTexts[$cityId][(int) $item->getId()] ?? null;
            if ($override !== null) {
                return $this->ov($override, $item, $property, $locale);
            }
        }

        return $item->loc($property, $locale);
    }

    /**
     * Значення поля з міського перевизначення (ServiceItemCity/ServiceCategoryCity) або з базової сутності:
     * ov(override, item, 'desc2', locale). Порожнє в перевизначенні (null/''/[]) = беремо базове.
     */
    public function ov(?object $override, object $base, string $property, string $locale): mixed
    {
        // Ланцюжок для ru: override.ru → base.ru → override.uk → base.uk (у полів із фолбеком). Раніше override->loc()
        // сам падав ru→uk усередині перевизначення, і /ru/ отримував українську назву міста замість base.ru
        // (типовий випадок: title_uk заповнено, title_ru ні → українська H1 на /ru/).
        $filled = static fn (mixed $v): bool => $v !== null && $v !== '' && $v !== [];
        $hasOverride = $override !== null && method_exists($override, 'locRaw');
        if ($hasOverride && $filled($v = $override->locRaw($property, $locale))) {
            return $v;
        }
        if (method_exists($base, 'locRaw') && $filled($v = $base->locRaw($property, $locale))) {
            return $v;
        }
        if ($locale === 'ru' && $hasOverride && $override->locFallsBack($property) && $filled($v = $override->locRaw($property, 'uk'))) {
            return $v;
        }

        return method_exists($base, 'loc') ? $base->loc($property, $locale) : null;
    }

    /**
     * Прийменник перед назвою міста (місцевий відмінок nameLoc).
     * Українською: перед голосною «в» («в Одесі»); перед в/ф і збігами льв/св/тв/хв/зв/дв — «у» («у Вінниці», «у Львові»);
     * перед іншою приголосною — «у» («у Києві»), але якщо передано $after (текст перед прийменником) і він закінчується
     * голосною, то «в» («про компанію «Майстри» в Чернівцях»; лапки й пробіли в кінці не враховуються).
     * Російською «в», перед «Вл/Вр/Льв…» — «во» («во Львове»).
     */
    public function cityIn(ServiceCity $city, string $locale, ?string $after = null): string
    {
        $name = trim((string) ($city->loc('nameLoc', $locale) ?? $city->name($locale)));
        if ($locale === 'en') {
            return 'in';
        }
        if ($locale === 'es') {
            return 'en';
        }
        if ($locale !== 'uk') {
            return preg_match('/^(В[^аеёиоуыэюяАЕЁИОУЫЭЮЯ]|Ф[^аеёиоуыэюя]|Льв|Мн)/u', $name) === 1 ? 'во' : 'в';
        }

        $name = trim((string) $city->loc('nameLoc', 'uk')) ?: $name;
        if (preg_match('/^[АЕЄИІЇОУЮЯ]/u', $name) === 1) {
            return 'в';
        }
        if (preg_match('/^([ВФ]|Льв|Св|Тв|Хв|Зв|Дв)/u', $name) === 1) {
            return 'у';
        }
        $tail = mb_strtolower(mb_substr((string) preg_replace('/[\s«»"\'„“”’.,:]+$/u', '', (string) $after), -1));

        return $tail !== '' && mb_strpos('аеєиіїоуюяaeiouy', $tail) !== false ? 'в' : 'у';
    }

    /**
     * Міста для перемикача в шапці: усі активні, включно з тими, що ще в
     * розробці. Посилання на закриті міста шаблон віддає з rel="nofollow" -
     * самі сторінки під noindex, тож в індекс вони не потраплять.
     *
     * @return ServiceCity[]
     */
    public function citySwitcher(ServiceSite $site, ServiceCity $current): array
    {
        return $this->cities->findAllActiveBySite($site);
    }

    /**
     * Чи є опубліковані статті в розділі $key (app.post_sections) поточною мовою — меню не показує порожній розділ.
     * Невідомий ключ — false; без розділів — як site_has_blog (єдиний розділ).
     */
    public function siteHasPosts(ServiceSite $site, string $key): bool
    {
        $sections = $this->postSections ?? new \App\ServiceSite\PostSections();
        if (!$sections->enabled()) {
            return $this->siteHasBlog($site);
        }
        if (!$sections->isKnown($key)) {
            return false;
        }
        $locale = $this->locales()->current();

        return $this->hasBlog[$site->getId() . ':' . $locale . ':' . $key] ??= $this->posts->countPublishedBySite($site, $locale, $sections->filter($key)) > 0;
    }

    /** Шлях статті під префіксом її розділу (замість path('sv_blog_post', {slug})); мова типово поточна */
    public function postPath(ServicePost $post, ?string $locale = null): string
    {
        return $this->postRoute($post, $locale, UrlGeneratorInterface::ABSOLUTE_PATH);
    }

    public function postUrl(ServicePost $post, ?string $locale = null): string
    {
        return $this->postRoute($post, $locale, UrlGeneratorInterface::ABSOLUTE_URL);
    }

    private function postRoute(ServicePost $post, ?string $locale, int $type): string
    {
        $locale ??= $this->locales()->current();
        $prefix = ($this->postSections ?? new \App\ServiceSite\PostSections([], null, $this->catalogUrls->blogPrefix()))->prefixOf($post);

        return $this->urls->generate('sv_blog_post', ['slug' => $post->slug($locale), 'blog_section' => $prefix, '_locale' => $locale], $type);
    }

    /**
     * Заголовок розділу статей ($field: title|h1|nav|meta) з перекладу blog.section.<key>.<field> (servicesite), без нього
     * чи без розділів — спільний $fallback (title.blog, blog.h1, nav.blog, meta.blog).
     *
     * @param array{key?: ?string}|null $section змінна section шаблонів блогу
     * @param array<string, mixed>      $params
     */
    public function postSectionTrans(?array $section, string $field, string $fallback, array $params = []): string
    {
        $t = $this->translator;
        if ($t === null) {
            return $fallback;
        }
        $key = $section['key'] ?? null;
        if (\is_string($key) && $key !== '') {
            $id = 'blog.section.' . $key . '.' . $field;
            $text = $t->trans($id, $params, 'servicesite');
            if ($text !== $id) {
                return $text;
            }
        }

        return $t->trans($fallback, $params, 'servicesite');
    }

    public function siteHasBlog(ServiceSite $site): bool
    {
        $locale = $this->locales()->current();

        return $this->hasBlog[$site->getId() . ':' . $locale] ??= $this->posts->countPublishedBySite($site, $locale) > 0;
    }

    /**
     * Чи є калькулятор у поточному місті (CalculatorAvailability: типи прибирання → «за площею», інакше позиції прайсу
     * з in_calculator → «за прайсом»; app.calculator.mode). Без калькулятора посилання на sv_calculator не рендеряться
     * (меню, футер, кнопка під цінами, міні-калькулятор) — сторінка відповіла б 404. Місто типово з запиту.
     */
    public function calculatorAvailable(?ServiceCity $city = null): bool
    {
        $request = $this->requests->getMainRequest();
        $site = $request?->attributes->get(ServiceHostSubscriber::ATTR_SITE);
        $city ??= $request?->attributes->get(ServiceHostSubscriber::ATTR_CITY);
        if (!$site instanceof ServiceSite || !$city instanceof ServiceCity) {
            return false;
        }

        return $this->calculator->isAvailable($site, $city);
    }

    /** Старе ім'я calculator_available() (шаблони паків): тепер теж з урахуванням режиму «за прайсом» і міста запиту. */
    public function siteHasCalculator(ServiceSite $site): bool
    {
        return $this->calculatorAvailable();
    }

    /**
     * Заповнені додаткові поля запису (app.custom_fields паку) для показу: [{key, label, value, raw, filter}].
     *
     * @return list<array{key: string, label: string, value: string, raw: string, filter: bool}>
     */
    public function customFieldsOf(object $entity, string $locale): array
    {
        return $this->customFields?->display($entity, $locale) ?? [];
    }

    /** Значення одного додаткового поля мовою сторінки: рядок, список чи вкладена мапа (list, group, link, gallery); null — не заповнено. */
    public function customFieldOf(object $entity, string $key, string $locale): mixed
    {
        return $this->customFields?->valueOf($entity, $key, $locale);
    }

    /**
     * Додаткові поля форми заявки з паку (app.lead_fields) мовою сторінки, варіанти select — для міста запиту; [] — форма
     * як була. $preset — заздалегідь обраний варіант за джерелом: {services: item.slugUk} на сторінці послуги.
     *
     * @param array<string, string> $preset
     *
     * @return list<array<string, mixed>>
     */
    public function leadFieldsFor(string $locale, array $preset = []): array
    {
        if ($this->leadFields === null || !$this->leadFields->enabled()) {
            return [];
        }
        $city = $this->requests->getCurrentRequest()?->attributes->get('service_city');

        return $this->leadFields->forForm($locale, $city instanceof ServiceCity ? $city : null, $preset);
    }

    /**
     * Чекбокс згоди на обробку персональних даних (app.lead_consent): {text, policy_text, policy_url} мовою сторінки
     * (порожнє — дефолт рушія в шаблоні); null — вимкнено.
     *
     * @return array{text: string, policy_text: string, policy_url: string}|null
     */
    public function leadConsentFor(string $locale): ?array
    {
        return $this->leadConsent?->forForm($locale);
    }

    /**
     * SEO-перевизначення фіксованої сторінки з паку (app.page_meta): title/desc поточного маршруту мовою сторінки —
     * для сторінок, чий заголовок рушій будує з перекладів (/about/, /news/, /privacy-policy/ …), коли після міграції
     * треба зберегти старий <title> 1:1. Ключ — назва маршруту без локалі (sv_blog). null = як у шаблоні.
     */
    public function pageMeta(string $field): ?string
    {
        $request = $this->requests->getCurrentRequest();
        if ($request === null || $this->pageMeta === []) {
            return null;
        }
        $route = (string) ($request->attributes->get('_canonical_route') ?? $request->attributes->get('_route') ?? '');
        $routes = [$route];
        // розділи статей: спершу «sv_blog.<ключ розділу>»; голий sv_blog — лише для типового розділу
        $prefix = $request->attributes->get('blog_section');
        if ($this->postSections?->enabled() && \is_string($prefix) && ($key = $this->postSections->keyForPrefix($prefix)) !== null) {
            $routes = $key === $this->postSections->defaultKey() ? [$route . '.' . $key, $route] : [$route . '.' . $key];
        }
        $value = null;
        foreach ($routes as $r) {
            $value = $this->pageMeta[$r][$field . '_' . $this->locales()->current()] ?? null;
            if (\is_string($value) && trim($value) !== '') {
                break;
            }
        }

        return \is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** Шлях сторінки послуги під схему URL каталогу сайту (flat, nested чи root) — замість path('sv_service'). */
    public function servicePath(ServiceItem $item, string $locale): string
    {
        return $this->urls->generate('sv_service', $this->catalogUrls->itemParams($item, $locale) + ['_locale' => $locale]);
    }

    /** @var array<string, array<string, \App\Entity\ServicePage>> memo: id міста → uk-шлях → сторінка */
    private array $pagesByUkPath = [];

    /**
     * Адреса сторінки app.pages за її uk-шляхом (`proektantam`, `batko/slug`) мовою поточної сторінки — для посилань у шаблонах
     * паку замість path('sv_page', {path: '<uk-слаг>'}): на /en/ uk-слаг не є адресою, а неперекладеної сторінки там нема.
     * null — сторінки нема в цьому місті, вона вимкнена або не має перекладу цією мовою (посилання не виводити).
     */
    public function pagePath(string $ukPath, ?string $locale = null): ?string
    {
        $city = $this->requests->getCurrentRequest()?->attributes->get('service_city');
        if (!$this->pagesEnabled || $this->pages === null || !$city instanceof ServiceCity) {
            return null;
        }
        $key = (string) $city->getId();
        if (!isset($this->pagesByUkPath[$key])) {
            $this->pagesByUkPath[$key] = [];
            foreach ($this->pages->findLiveBySite($city->getSite(), $city) as $p) {
                $this->pagesByUkPath[$key][$p->path('uk')] = $p;
            }
        }
        $page = $this->pagesByUkPath[$key][trim($ukPath, '/')] ?? null;
        $locale ??= $this->locales()->current();
        if ($page === null || !$this->locales()->has($page, $locale)) {
            return null;
        }

        return $this->urls->generate('sv_page', ['path' => $page->path($locale), '_locale' => $locale]);
    }

    /** Адреса юридичної сторінки (privacy | terms) мовою поточної сторінки або, якщо нею тексту нема, основною мовою */
    public function legalPath(string $field): ?string
    {
        // app.fixed_pages (#57): вимкнена — null, адреса паку — вона; мовна частина — там же (FixedPages::path)
        if ($this->fixedPages !== null) {
            return $this->fixedPages->path($field);
        }
        $locales = $this->locales();
        $site = $locales->currentSite();
        $locale = $locales->current();
        if ($site !== null) {
            $locale = $locales->legalLocale($site, $field, $locale) ?? $locales->default();
        }

        return $this->urls->generate('sv_' . $field, ['_locale' => $locale]);
    }

    private function locales(): SiteLocales
    {
        return $this->siteLocales ?? new SiteLocales($this->requests);
    }
}
