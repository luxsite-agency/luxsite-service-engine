<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\AdminApi;

use App\AdminApi\Auth\ApiTokenContext;
use App\Entity\ServiceCategory;
use App\Entity\ServiceCategoryCity;
use App\Entity\ServiceCity;
use App\Entity\ServiceDistrict;
use App\Entity\ServiceItem;
use App\Entity\ServiceItemCity;
use App\Entity\ServicePage;
use App\Entity\ServicePost;
use App\Entity\ServicePrice;
use App\Entity\ServiceReview;
use App\Entity\ServiceSite;
use App\Entity\ServiceTeamMember;
use App\Entity\ServiceWork;
use App\Repository\ServiceCityRepository;
use App\Repository\ServiceSiteRepository;
use App\ServiceSite\RootSlugs;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Операції контенту для менеджерів — одне ядро для REST (/api/admin/v1) і MCP (/mcp). Лише те, що менеджер і так
 * править в адмінці: тексти, SEO, FAQ, активність послуг/категорій/районів/постів/робіт/команди/відгуків, тексти по
 * містах, прайс і slug_en каталогу. Жодних заявок, користувачів, сайтів, міст. Фото — ImageService (окремі маршрути …/image), у GET
 * записів з фото є блок image (ImageInfo). Дозволи перевіряються тут (ScopeVoter), зміни — одразу в БД з логом.
 */
final class ContentService
{
    public const string KINDS = 'items|categories|districts|posts|prices|item-texts|category-texts|works|team|reviews|pages';

    /** Поля, які можна читати й правити, за видом запису (ключ JSON → властивість сутності). */
    public const array FIELDS = [
        'items' => ['h1_uk' => 'h1Uk', 'h1_ru' => 'h1Ru', 'h1_en' => 'h1En', 'h1_es' => 'h1Es', 'title_uk' => 'titleUk', 'title_ru' => 'titleRu', 'lead_uk' => 'leadUk', 'lead_ru' => 'leadRu', 'desc_uk' => 'descUk', 'desc_ru' => 'descRu',
            'desc2_uk' => 'desc2Uk', 'desc2_ru' => 'desc2Ru', 'desc3_uk' => 'desc3Uk', 'desc3_ru' => 'desc3Ru', 'tab_title_uk' => 'tabTitleUk', 'tab_title_ru' => 'tabTitleRu',
            'meta_title_uk' => 'metaTitleUk', 'meta_title_ru' => 'metaTitleRu', 'meta_desc_uk' => 'metaDescUk', 'meta_desc_ru' => 'metaDescRu',
            'faq_uk' => 'faqUk', 'faq_ru' => 'faqRu', 'image_alt' => 'imageAlt', 'active' => 'active', 'noindex' => 'noindex',
            'slug_en' => 'slugEn', 'title_en' => 'titleEn', 'lead_en' => 'leadEn', 'desc_en' => 'descEn', 'desc2_en' => 'desc2En', 'desc3_en' => 'desc3En', 'tab_title_en' => 'tabTitleEn', 'name_en' => 'nameEn', 'meta_title_en' => 'metaTitleEn', 'meta_desc_en' => 'metaDescEn', 'faq_en' => 'faqEn',
            'slug_es' => 'slugEs', 'title_es' => 'titleEs', 'lead_es' => 'leadEs', 'desc_es' => 'descEs', 'desc2_es' => 'desc2Es', 'desc3_es' => 'desc3Es', 'tab_title_es' => 'tabTitleEs', 'name_es' => 'nameEs', 'meta_title_es' => 'metaTitleEs', 'meta_desc_es' => 'metaDescEs', 'faq_es' => 'faqEs'],
        'categories' => ['h1_uk' => 'h1Uk', 'h1_ru' => 'h1Ru', 'h1_en' => 'h1En', 'h1_es' => 'h1Es', 'title_uk' => 'titleUk', 'title_ru' => 'titleRu', 'desc_uk' => 'descUk', 'desc_ru' => 'descRu', 'desc2_uk' => 'desc2Uk', 'desc2_ru' => 'desc2Ru',
            'desc3_uk' => 'desc3Uk', 'desc3_ru' => 'desc3Ru', 'meta_title_uk' => 'metaTitleUk', 'meta_title_ru' => 'metaTitleRu', 'meta_desc_uk' => 'metaDescUk',
            'meta_desc_ru' => 'metaDescRu', 'image_alt' => 'imageAlt', 'active' => 'active', 'landing' => 'landing', 'noindex' => 'noindex',
            'lead_en' => 'leadEn', 'faq_en' => 'faqEn', 'slug_en' => 'slugEn', 'title_en' => 'titleEn', 'desc_en' => 'descEn', 'desc2_en' => 'desc2En', 'desc3_en' => 'desc3En', 'meta_title_en' => 'metaTitleEn', 'meta_desc_en' => 'metaDescEn',
            'lead_es' => 'leadEs', 'faq_es' => 'faqEs', 'slug_es' => 'slugEs', 'title_es' => 'titleEs', 'desc_es' => 'descEs', 'desc2_es' => 'desc2Es', 'desc3_es' => 'desc3Es', 'meta_title_es' => 'metaTitleEs', 'meta_desc_es' => 'metaDescEs'],
        'districts' => ['noindex' => 'noindex', 'name_uk' => 'nameUk', 'name_ru' => 'nameRu', 'title_uk' => 'titleUk', 'title_ru' => 'titleRu', 'lead_uk' => 'leadUk', 'lead_ru' => 'leadRu',
            'desc_uk' => 'descUk', 'desc_ru' => 'descRu', 'meta_title_uk' => 'metaTitleUk', 'meta_title_ru' => 'metaTitleRu', 'meta_desc_uk' => 'metaDescUk',
            'meta_desc_ru' => 'metaDescRu', 'sub_areas_uk' => 'subAreasUk', 'sub_areas_ru' => 'subAreasRu', 'faq_uk' => 'faqUk', 'faq_ru' => 'faqRu', 'active' => 'active',
            'group_en' => 'groupEn', 'slug_en' => 'slugEn', 'name_en' => 'nameEn', 'title_en' => 'titleEn', 'lead_en' => 'leadEn', 'desc_en' => 'descEn', 'meta_title_en' => 'metaTitleEn', 'meta_desc_en' => 'metaDescEn', 'sub_areas_en' => 'subAreasEn', 'faq_en' => 'faqEn',
            'group_es' => 'groupEs', 'slug_es' => 'slugEs', 'name_es' => 'nameEs', 'title_es' => 'titleEs', 'lead_es' => 'leadEs', 'desc_es' => 'descEs', 'meta_title_es' => 'metaTitleEs', 'meta_desc_es' => 'metaDescEs', 'sub_areas_es' => 'subAreasEs', 'faq_es' => 'faqEs'],
        'posts' => ['h1_uk' => 'h1Uk', 'h1_ru' => 'h1Ru', 'h1_en' => 'h1En', 'h1_es' => 'h1Es', 'noindex' => 'noindex', 'title_uk' => 'titleUk', 'title_ru' => 'titleRu', 'lead_uk' => 'leadUk', 'lead_ru' => 'leadRu', 'desc_uk' => 'descUk', 'desc_ru' => 'descRu',
            'meta_title_uk' => 'metaTitleUk', 'meta_title_ru' => 'metaTitleRu', 'meta_desc_uk' => 'metaDescUk', 'meta_desc_ru' => 'metaDescRu',
            'image_alt' => 'imageAlt', 'image_alt_ru' => 'imageAltRu', 'active' => 'active',
            // англійська (22.10.2026): без фолбеку на uk; слаг — як і uk/ru, лише в адмінці
            'title_en' => 'titleEn', 'lead_en' => 'leadEn', 'desc_en' => 'descEn', 'meta_title_en' => 'metaTitleEn',
            'title_es' => 'titleEs', 'lead_es' => 'leadEs', 'desc_es' => 'descEs', 'meta_title_es' => 'metaTitleEs',
            'meta_desc_en' => 'metaDescEn', 'image_alt_en' => 'imageAltEn',
            'meta_desc_es' => 'metaDescEs', 'image_alt_es' => 'imageAltEs',
            // розділ статей (app.post_sections): ключ розділу, null — типовий
            'section' => 'section'],
        'prices' => ['name_uk' => 'nameUk', 'name_ru' => 'nameRu', 'desc_uk' => 'descUk', 'desc_ru' => 'descRu', 'price' => 'price', 'price_prefix' => 'pricePrefix',
            'price_text_uk' => 'priceTextUk', 'price_text_ru' => 'priceTextRu', 'unit_uk' => 'unitUk', 'unit_ru' => 'unitRu', 'position' => 'position', 'active' => 'active', 'in_calculator' => 'inCalculator',
            'name_en' => 'nameEn', 'desc_en' => 'descEn', 'price_text_en' => 'priceTextEn', 'unit_en' => 'unitEn',
            'name_es' => 'nameEs', 'desc_es' => 'descEs', 'price_text_es' => 'priceTextEs', 'unit_es' => 'unitEs'],
        'item-texts' => ['title_uk' => 'titleUk', 'title_ru' => 'titleRu', 'lead_uk' => 'leadUk', 'lead_ru' => 'leadRu', 'desc_uk' => 'descUk', 'desc_ru' => 'descRu',
            'desc2_uk' => 'desc2Uk', 'desc2_ru' => 'desc2Ru', 'desc3_uk' => 'desc3Uk', 'desc3_ru' => 'desc3Ru', 'tab_title_uk' => 'tabTitleUk', 'tab_title_ru' => 'tabTitleRu',
            'meta_title_uk' => 'metaTitleUk', 'meta_title_ru' => 'metaTitleRu', 'meta_desc_uk' => 'metaDescUk', 'meta_desc_ru' => 'metaDescRu', 'faq_uk' => 'faqUk', 'faq_ru' => 'faqRu',
            'title_en' => 'titleEn', 'lead_en' => 'leadEn', 'desc_en' => 'descEn', 'desc2_en' => 'desc2En', 'desc3_en' => 'desc3En', 'tab_title_en' => 'tabTitleEn', 'meta_title_en' => 'metaTitleEn', 'meta_desc_en' => 'metaDescEn', 'faq_en' => 'faqEn',
            'title_es' => 'titleEs', 'lead_es' => 'leadEs', 'desc_es' => 'descEs', 'desc2_es' => 'desc2Es', 'desc3_es' => 'desc3Es', 'tab_title_es' => 'tabTitleEs', 'meta_title_es' => 'metaTitleEs', 'meta_desc_es' => 'metaDescEs', 'faq_es' => 'faqEs'],
        'category-texts' => ['title_uk' => 'titleUk', 'title_ru' => 'titleRu', 'desc_uk' => 'descUk', 'desc_ru' => 'descRu', 'desc2_uk' => 'desc2Uk', 'desc2_ru' => 'desc2Ru',
            'desc3_uk' => 'desc3Uk', 'desc3_ru' => 'desc3Ru', 'meta_title_uk' => 'metaTitleUk', 'meta_title_ru' => 'metaTitleRu', 'meta_desc_uk' => 'metaDescUk', 'meta_desc_ru' => 'metaDescRu',
            'title_en' => 'titleEn', 'desc_en' => 'descEn', 'desc2_en' => 'desc2En', 'desc3_en' => 'desc3En', 'meta_title_en' => 'metaTitleEn', 'meta_desc_en' => 'metaDescEn',
            'title_es' => 'titleEs', 'desc_es' => 'descEs', 'desc2_es' => 'desc2Es', 'desc3_es' => 'desc3Es', 'meta_title_es' => 'metaTitleEs', 'meta_desc_es' => 'metaDescEs'],
        'works' => ['title_uk' => 'titleUk', 'title_ru' => 'titleRu', 'caption_uk' => 'captionUk', 'caption_ru' => 'captionRu', 'image_alt' => 'imageAlt', 'position' => 'position', 'active' => 'active',
            'title_en' => 'titleEn', 'caption_en' => 'captionEn',
            'title_es' => 'titleEs', 'caption_es' => 'captionEs',
            'slug_uk' => 'slugUk', 'slug_ru' => 'slugRu', 'slug_en' => 'slugEn', 'slug_es' => 'slugEs',
            'h1_uk' => 'h1Uk', 'h1_ru' => 'h1Ru', 'h1_en' => 'h1En', 'h1_es' => 'h1Es',
            'meta_title_uk' => 'metaTitleUk', 'meta_title_ru' => 'metaTitleRu', 'meta_title_en' => 'metaTitleEn', 'meta_title_es' => 'metaTitleEs',
            'meta_desc_uk' => 'metaDescUk', 'meta_desc_ru' => 'metaDescRu', 'meta_desc_en' => 'metaDescEn', 'meta_desc_es' => 'metaDescEs', 'noindex' => 'noindex'],
        'team' => ['name_uk' => 'nameUk', 'name_ru' => 'nameRu', 'role_uk' => 'roleUk', 'role_ru' => 'roleRu', 'desc_uk' => 'descUk', 'desc_ru' => 'descRu', 'image_alt' => 'imageAlt',
            'position' => 'position', 'active' => 'active',
            'name_en' => 'nameEn', 'role_en' => 'roleEn', 'desc_en' => 'descEn',
            'name_es' => 'nameEs', 'role_es' => 'roleEs', 'desc_es' => 'descEs',
            'slug_uk' => 'slugUk', 'slug_ru' => 'slugRu', 'slug_en' => 'slugEn', 'slug_es' => 'slugEs',
            'h1_uk' => 'h1Uk', 'h1_ru' => 'h1Ru', 'h1_en' => 'h1En', 'h1_es' => 'h1Es',
            'meta_title_uk' => 'metaTitleUk', 'meta_title_ru' => 'metaTitleRu', 'meta_title_en' => 'metaTitleEn', 'meta_title_es' => 'metaTitleEs',
            'meta_desc_uk' => 'metaDescUk', 'meta_desc_ru' => 'metaDescRu', 'meta_desc_en' => 'metaDescEn', 'meta_desc_es' => 'metaDescEs', 'noindex' => 'noindex'],
        'pages' => ['title_uk' => 'titleUk', 'title_ru' => 'titleRu', 'h1_uk' => 'h1Uk', 'h1_ru' => 'h1Ru', 'lead_uk' => 'leadUk', 'lead_ru' => 'leadRu',
            'desc_uk' => 'descUk', 'desc_ru' => 'descRu', 'meta_title_uk' => 'metaTitleUk', 'meta_title_ru' => 'metaTitleRu', 'meta_desc_uk' => 'metaDescUk',
            'meta_desc_ru' => 'metaDescRu', 'template' => 'template', 'noindex' => 'noindex', 'in_sitemap' => 'inSitemap', 'in_footer' => 'inFooter',
            'position' => 'position', 'active' => 'active',
            'slug_en' => 'slugEn', 'title_en' => 'titleEn', 'h1_en' => 'h1En', 'lead_en' => 'leadEn', 'desc_en' => 'descEn', 'meta_title_en' => 'metaTitleEn', 'meta_desc_en' => 'metaDescEn',
            'slug_es' => 'slugEs', 'title_es' => 'titleEs', 'h1_es' => 'h1Es', 'lead_es' => 'leadEs', 'desc_es' => 'descEs', 'meta_title_es' => 'metaTitleEs', 'meta_desc_es' => 'metaDescEs'],
        'reviews' => ['author_uk' => 'authorUk', 'author_ru' => 'authorRu', 'text_uk' => 'textUk', 'text_ru' => 'textRu', 'location' => 'location', 'stars' => 'stars', 'image_alt' => 'imageAlt', 'active' => 'active',
            'author_en' => 'authorEn', 'text_en' => 'textEn',
            'author_es' => 'authorEs', 'text_es' => 'textEs'],
    ];
    private const array ENTITY = [
        'items' => ServiceItem::class, 'categories' => ServiceCategory::class, 'districts' => ServiceDistrict::class, 'posts' => ServicePost::class,
        'prices' => ServicePrice::class, 'item-texts' => ServiceItemCity::class, 'category-texts' => ServiceCategoryCity::class,
        'works' => ServiceWork::class, 'team' => ServiceTeamMember::class, 'reviews' => ServiceReview::class, 'pages' => ServicePage::class,
    ];
    private const array WRITE_SCOPE = ['prices' => 'scope:prices:write'];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ServiceSiteRepository $sites,
        private readonly ServiceCityRepository $cities,
        private readonly ApiTokenContext $context,
        private readonly AuthorizationCheckerInterface $auth,
        private readonly LoggerInterface $logger,
        private readonly ImageInfo $images,
        private readonly ValidatorInterface $validator,
        private readonly RootSlugs $rootSlugs,
        private readonly \App\ServiceSite\RelationManager $relations,
        private readonly ?\App\ServiceSite\PostSections $postSections = null,
    ) {
    }

    /** @return array<string, mixed> користувач, токен, сайти з містами */
    public function me(?\App\Entity\User $user): array
    {
        $token = $this->context->current();
        $sites = [];
        foreach ($this->sites->findAllActive() as $site) {
            $cities = [];
            foreach ($this->cities->findAllActiveBySite($site) as $city) {
                $cities[] = ['id' => $city->getId(), 'slug' => $city->getSlug(), 'host' => $city->getHost(), 'apex_path' => $city->getApexPath(), 'apex_index' => $city->getApexIndexPaths(), 'apex' => $city->isApex(), 'noindex' => $city->isNoindex()];
            }
            $sites[] = ['id' => $site->getId(), 'slug' => $site->getSlug(), 'name' => $site->getName(), 'apex' => $site->getApexDomain(), 'cities' => $cities, 'studio_api_url' => 'https://' . $site->getApexDomain() . '/api/studio'];
        }

        return [
            'user' => $user === null ? null : ['id' => $user->getId(), 'email' => $user->getEmail(), 'name' => $user->getDisplayName(), 'roles' => $user->getRoles()],
            'token' => $token === null ? null : ['id' => $token->getId(), 'name' => $token->getName(), 'prefix' => $token->getPrefix(), 'scopes' => $token->getScopeValues(), 'expires_at' => $token->getExpiresAt()->format(\DATE_ATOM)],
            'sites' => $sites,
        ];
    }

    /**
     * @param array<string, mixed> $filters q, city (slug), category (id), item (id)
     *
     * @return array<string, mixed>
     */
    public function list(string $siteSlug, string $kind, array $filters = []): array
    {
        $this->requireScope('scope:content:read');
        $site = $this->site($siteSlug);
        $kind = $this->kind($kind);
        $rows = [];
        foreach ($this->query($site, $kind, $filters) as $e) {
            $rows[] = $this->summary($kind, $e);
        }

        return ['site' => $site->getSlug(), 'kind' => $kind, 'count' => \count($rows), 'items' => $rows];
    }

    /** @return array<string, mixed> */
    public function get(string $siteSlug, string $kind, int $id): array
    {
        $this->requireScope('scope:content:read');
        $kind = $this->kind($kind);
        $site = $this->site($siteSlug);

        return $this->full($kind, $this->find($site, $kind, $id), $site);
    }

    /**
     * Запис сайту для інших сервісів (ImageService): без перевірки скоупу — її робить викликач.
     *
     * @return array{0: ServiceSite, 1: object}
     */
    public function entity(string $siteSlug, string $kind, int $id): array
    {
        $kind = $this->kind($kind);
        $site = $this->site($siteSlug);

        return [$site, $this->find($site, $kind, $id)];
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed> запис після змін + changed
     */
    public function patch(string $siteSlug, string $kind, int $id, array $data): array
    {
        $this->requireScope('scope:content:write');
        $kind = $this->kind($kind);
        if (isset(self::WRITE_SCOPE[$kind])) {
            $this->requireScope(self::WRITE_SCOPE[$kind]);
        }
        $site = $this->site($siteSlug);
        $e = $this->find($site, $kind, $id);
        // relations: {ключ app.relations: [slug_uk…]} — зв'язки з іншими записами (список замінює попередній)
        $relations = $data['relations'] ?? null;
        unset($data['relations']);
        if ($relations !== null && !\is_array($relations)) {
            throw new ApiProblem('relations — мапа {ключ: [slug_uk…]}', 422);
        }
        $changed = $data === [] && $relations !== null ? [] : $this->apply($kind, $e, $data);
        $this->validate($e, array_values(array_filter(['en', 'es'], static fn (string $l): bool => isset($changed['slug_' . $l]))));
        foreach ((array) $relations as $key => $slugs) {
            try {
                $before = $this->relations->ids($e, (string) $key);
                $this->relations->stageSlugs($e, (string) $key, (array) $slugs);
            } catch (\InvalidArgumentException $ex) {
                throw new ApiProblem($ex->getMessage(), 422);
            }
            $changed['relations.' . $key] = [$before, (array) $slugs];
        }
        $this->em->flush();
        $this->audit('update', $kind, $e, $changed);

        return $this->full($kind, $e, $site) + ['changed' => array_keys($changed)];
    }

    /**
     * Тексти послуги/категорії для міста: upsert за (item|category, city).
     *
     * @param array<string, mixed> $data item_id|category_id, city_id, …поля
     *
     * @return array{0: array<string, mixed>, 1: bool} запис, created
     */
    public function upsertTexts(string $siteSlug, string $kind, array $data): array
    {
        $this->requireScope('scope:content:write');
        if (!\in_array($kind, ['item-texts', 'category-texts'], true)) {
            throw new ApiProblem('upsert лише для item-texts і category-texts', 400);
        }
        $site = $this->site($siteSlug);
        $city = $this->em->getRepository(ServiceCity::class)->findOneBy(['site' => $site, 'id' => (int) ($data['city_id'] ?? 0)]);
        if ($city === null) {
            throw new ApiProblem('city_id: міста нема в цьому сайті', 422);
        }
        if ($kind === 'item-texts') {
            $parent = $this->em->getRepository(ServiceItem::class)->findOneBy(['site' => $site, 'id' => (int) ($data['item_id'] ?? 0)])
                ?? throw new ApiProblem('item_id: послуги нема в цьому сайті', 422);
            $e = $this->em->getRepository(ServiceItemCity::class)->findOneBy(['item' => $parent, 'city' => $city]) ?? (new ServiceItemCity())->setItem($parent)->setCity($city);
        } else {
            $parent = $this->em->getRepository(ServiceCategory::class)->findOneBy(['site' => $site, 'id' => (int) ($data['category_id'] ?? 0)])
                ?? throw new ApiProblem('category_id: категорії нема в цьому сайті', 422);
            $e = $this->em->getRepository(ServiceCategoryCity::class)->findOneBy(['category' => $parent, 'city' => $city]) ?? (new ServiceCategoryCity())->setCategory($parent)->setCity($city);
        }
        unset($data['item_id'], $data['category_id'], $data['city_id']);
        $changed = $this->apply($kind, $e, $data);
        $this->validate($e);
        $created = $e->getId() === null;
        $this->em->persist($e);
        $this->em->flush();
        $this->audit($created ? 'create' : 'update', $kind, $e, $changed);

        return [$this->full($kind, $e, $site) + ['changed' => array_keys($changed)], $created];
    }

    /** @return list<string> */
    public function fieldsOf(string $kind): array
    {
        return array_keys(self::FIELDS[$this->kind($kind)]);
    }

    private function requireScope(string $attribute): void
    {
        if (!$this->auth->isGranted($attribute)) {
            throw new ApiProblem(sprintf('Токену бракує дозволу %s або власнику — ролі для нього', substr($attribute, 6)), 403);
        }
    }

    private function kind(string $kind): string
    {
        if (!isset(self::FIELDS[$kind])) {
            throw new ApiProblem('Невідомий вид запису: ' . $kind . '. Дозволені: ' . str_replace('|', ', ', self::KINDS), 400);
        }

        return $kind;
    }

    private function site(string $slug): ServiceSite
    {
        return $this->sites->findActiveBySlug($slug) ?? throw new ApiProblem('Сайт не знайдено: ' . $slug, 404);
    }

    /**
     * @param array<string, mixed> $f
     *
     * @return list<object>
     */
    private function query(ServiceSite $site, string $kind, array $f): array
    {
        $repo = $this->em->getRepository(self::ENTITY[$kind]);
        $q = trim((string) ($f['q'] ?? ''));
        $citySlug = trim((string) ($f['city'] ?? ''));
        $city = $citySlug !== '' ? $this->em->getRepository(ServiceCity::class)->findOneBy(['site' => $site, 'slug' => $citySlug]) : null;
        $qb = $repo->createQueryBuilder('e');
        switch ($kind) {
            case 'items':
                $qb->where('e.site = :site')->setParameter('site', $site)->orderBy('e.position', 'ASC')->addOrderBy('e.id', 'ASC');
                if (!empty($f['category'])) {
                    $qb->andWhere('e.category = :cat')->setParameter('cat', (int) $f['category']);
                }
                if ($q !== '') {
                    $qb->andWhere('e.titleUk LIKE :q OR e.titleRu LIKE :q OR e.titleEn LIKE :q OR e.slugEn LIKE :q OR e.slugUk LIKE :q')->setParameter('q', '%' . $q . '%');
                }
                break;
            case 'categories':
            case 'posts':
            case 'pages':
                $qb->where('e.site = :site')->setParameter('site', $site)->orderBy('e.id', 'ASC');
                if ($q !== '') {
                    $qb->andWhere('e.titleUk LIKE :q OR e.titleRu LIKE :q OR e.titleEn LIKE :q OR e.slugEn LIKE :q OR e.slugUk LIKE :q')->setParameter('q', '%' . $q . '%');
                }
                break;
            case 'districts':
                $qb->join('e.city', 'c')->where('c.site = :site')->setParameter('site', $site)->orderBy('c.id', 'ASC')->addOrderBy('e.position', 'ASC');
                if ($city !== null) {
                    $qb->andWhere('e.city = :city')->setParameter('city', $city);
                }
                if ($q !== '') {
                    $qb->andWhere('e.nameUk LIKE :q OR e.nameRu LIKE :q OR e.nameEn LIKE :q OR e.slugEn LIKE :q OR e.slugUk LIKE :q')->setParameter('q', '%' . $q . '%');
                }
                break;
            case 'prices':
                $qb->join('e.city', 'c')->where('c.site = :site')->setParameter('site', $site)->orderBy('e.item', 'ASC')->addOrderBy('e.position', 'ASC');
                if ($city !== null) {
                    $qb->andWhere('e.city = :city')->setParameter('city', $city);
                }
                if (!empty($f['item'])) {
                    $qb->andWhere('e.item = :item')->setParameter('item', (int) $f['item']);
                }
                break;
            case 'item-texts':
            case 'category-texts':
                $qb->join('e.city', 'c')->where('c.site = :site')->setParameter('site', $site)->orderBy('e.id', 'ASC');
                if ($city !== null) {
                    $qb->andWhere('e.city = :city')->setParameter('city', $city);
                }
                break;
            case 'works':
                // робота без міста й послуги показується на всіх сайтах інсталяції — у списку кожного
                $qb->leftJoin('e.city', 'c')->leftJoin('e.item', 'i')->where('c.site = :site OR i.site = :site OR (e.city IS NULL AND e.item IS NULL)')
                    ->setParameter('site', $site)->orderBy('e.position', 'ASC')->addOrderBy('e.id', 'ASC');
                if ($city !== null) {
                    $qb->andWhere('e.city = :city OR e.city IS NULL')->setParameter('city', $city);
                }
                if (!empty($f['item'])) {
                    $qb->andWhere('e.item = :item')->setParameter('item', (int) $f['item']);
                }
                if ($q !== '') {
                    $qb->andWhere('e.titleUk LIKE :q OR e.titleRu LIKE :q OR e.titleEn LIKE :q')->setParameter('q', '%' . $q . '%');
                }
                break;
            case 'team':
            case 'reviews':
                $qb->join('e.city', 'c')->where('c.site = :site')->setParameter('site', $site)->orderBy('e.id', 'ASC');
                if ($city !== null) {
                    $qb->andWhere('e.city = :city')->setParameter('city', $city);
                }
                if ($q !== '') {
                    $qb->andWhere($kind === 'team' ? 'e.nameUk LIKE :q OR e.nameRu LIKE :q OR e.nameEn LIKE :q' : 'e.authorUk LIKE :q OR e.authorRu LIKE :q OR e.authorEn LIKE :q')->setParameter('q', '%' . $q . '%');
                }
                break;
        }

        return $qb->getQuery()->getResult();
    }

    private function find(ServiceSite $site, string $kind, int $id): object
    {
        $e = $this->em->getRepository(self::ENTITY[$kind])->find($id);
        $ok = $e !== null && match ($kind) {
            'items', 'categories', 'posts', 'pages' => $e->getSite()?->getId() === $site->getId(),
            'works' => ($e->getCity() === null && $e->getItem() === null)
                || $e->getCity()?->getSite()?->getId() === $site->getId() || $e->getItem()?->getSite()?->getId() === $site->getId(),
            default => $e->getCity()?->getSite()?->getId() === $site->getId(),
        };
        if (!$ok) {
            throw new ApiProblem(sprintf('%s #%d: нема в сайті %s', $kind, $id, $site->getSlug()), 404);
        }

        return $e;
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, array{0: mixed, 1: mixed}> змінені поля: ключ → [було, стало]
     */
    private function apply(string $kind, object $e, array $data): array
    {
        if ($data === []) {
            throw new ApiProblem('Нема полів для зміни', 400);
        }
        $fields = self::FIELDS[$kind];
        $unknown = array_diff(array_keys($data), array_keys($fields));
        if ($unknown !== []) {
            throw new ApiProblem('Невідомі або заборонені поля: ' . implode(', ', $unknown) . '. Дозволені: ' . implode(', ', array_keys($fields)), 422);
        }
        $changed = [];
        foreach ($data as $key => $value) {
            $prop = $fields[$key];
            $before = $e->{$this->getter($e, $prop)}();
            if (\is_array($value) && str_starts_with($key, 'faq')) {
                $value = array_values(array_filter(array_map(static fn ($r) => \is_array($r) ? ['q' => (string) ($r['q'] ?? ''), 'a' => (string) ($r['a'] ?? '')] : null, $value)));
            }
            if (\is_bool($before) || \in_array($key, ['active', 'landing', 'in_calculator', 'noindex', 'in_sitemap', 'in_footer'], true)) {
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN);
            } elseif (\is_int($before) || $key === 'position') {
                $value = (int) $value;
            } elseif ($value !== null && !\is_array($value)) {
                $value = (string) $value;
                if ($value === '' && $before === null) {
                    $value = null;
                }
            }
            if ($kind === 'posts' && $key === 'section' && $value === '') {
                $value = null;
            }
            if ($kind === 'posts' && $key === 'section' && $value !== null) {
                $sections = $this->postSections ?? new \App\ServiceSite\PostSections();
                if (!$sections->isKnown($value)) {
                    throw new ApiProblem($sections->enabled()
                        ? sprintf('section: невідомий розділ «%s»; є: %s (null — типовий)', $value, implode(', ', $sections->keys()))
                        : 'section: розділів статей на сайті нема (app.post_sections) — лише null', 422);
                }
            }
            if ($before === $value) {
                continue;
            }
            $e->{'set' . ucfirst($prop)}($value);
            $changed[$key] = [$before, $value];
        }
        if ($changed === []) {
            throw new ApiProblem('Нічого не змінено: значення збігаються з поточними', 200);
        }

        return $changed;
    }

    /** Ті самі обмеження, що у формі адмінки (Assert сутності: stars 1–5 тощо) — інакше 422 без запису. */
    /** @param list<string> $ownSlugsChanged мови без фолбеку (en, es), чий слаг змінено — перевірка збігів адрес у корені */
    private function validate(object $e, array $ownSlugsChanged = []): void
    {
        $violations = $this->validator->validate($e);
        $messages = [];
        foreach ($violations as $v) {
            $messages[] = ($v->getPropertyPath() !== '' ? $v->getPropertyPath() . ': ' : '') . $v->getMessage();
        }
        if ($e instanceof ServiceItem || $e instanceof ServiceCategory || $e instanceof ServicePage) {
            foreach ($ownSlugsChanged as $l) {
                foreach ($this->rootSlugs->conflictsFor($e, $l) as $message) {
                    $messages[] = 'slug' . ucfirst($l) . ': ' . $message;
                }
            }
        }
        if ($messages === []) {
            return;
        }
        throw new ApiProblem('Значення не проходять перевірку: ' . implode('; ', array_unique($messages)), 422);
    }

    private function getter(object $e, string $prop): string
    {
        foreach (['get', 'is'] as $p) {
            if (method_exists($e, $p . ucfirst($prop))) {
                return $p . ucfirst($prop);
            }
        }
        throw new \LogicException('Нема геттера для ' . $prop);
    }

    /** @return array<string, mixed> */
    private function summary(string $kind, object $e): array
    {
        $row = ['id' => $e->getId()];
        switch ($kind) {
            case 'items':
                $row += ['slug' => $e->getSlugUk(), 'title_uk' => $e->getTitleUk(), 'title_ru' => $e->getTitleRu(), 'category_id' => $e->getCategory()?->getId(), 'active' => $e->isActive()];
                break;
            case 'categories':
                $row += ['slug' => $e->getSlugUk(), 'title_uk' => $e->getTitleUk(), 'title_ru' => $e->getTitleRu(), 'active' => $e->isActive(), 'landing' => $e->isLanding()];
                break;
            case 'districts':
                $row += ['slug' => $e->getSlugUk(), 'city' => $e->getCity()?->getSlug(), 'name_uk' => $e->getNameUk(), 'name_ru' => $e->getNameRu(), 'active' => $e->isActive(), 'primary' => $e->isPrimary()];
                break;
            case 'posts':
                $row += ['slug' => $e->getSlugUk(), 'title_uk' => $e->getTitleUk(), 'title_ru' => $e->getTitleRu(), 'active' => $e->isActive(), 'published_at' => $e->getPublishedAt()?->format(\DATE_ATOM)];
                if ($e->getSlugEn() !== null) {
                    $row += ['slug_en' => $e->getSlugEn(), 'title_en' => $e->getTitleEn()];
                }
                if ($e->getSlugEs() !== null) {
                    $row += ['slug_es' => $e->getSlugEs(), 'title_es' => $e->getTitleEs()];
                }
                break;
            case 'prices':
                $row += ['item_id' => $e->getItem()?->getId(), 'city' => $e->getCity()?->getSlug(), 'name_uk' => $e->getNameUk(), 'price' => $e->getPrice(), 'price_prefix' => $e->getPricePrefix(), 'price_text_uk' => $e->getPriceTextUk(), 'active' => $e->isActive()];
                break;
            case 'item-texts':
                $row += ['item_id' => $e->getItem()?->getId(), 'city' => $e->getCity()?->getSlug(), 'title_uk' => $e->getTitleUk()];
                break;
            case 'category-texts':
                $row += ['category_id' => $e->getCategory()?->getId(), 'city' => $e->getCity()?->getSlug(), 'title_uk' => $e->getTitleUk()];
                break;
            case 'works':
                $row += ['title_uk' => $e->getTitleUk(), 'title_ru' => $e->getTitleRu(), 'city' => $e->getCity()?->getSlug(), 'item_id' => $e->getItem()?->getId(), 'has_image' => $e->getImageName() !== null, 'active' => $e->isActive()];
                break;
            case 'team':
                $row += ['name_uk' => $e->getNameUk(), 'name_ru' => $e->getNameRu(), 'city' => $e->getCity()?->getSlug(), 'has_image' => $e->getImageName() !== null, 'active' => $e->isActive()];
                break;
            case 'pages':
                $row += ['slug' => $e->getSlugUk(), 'path' => '/' . $e->path('uk') . '/', 'title_uk' => $e->getTitleUk(), 'title_ru' => $e->getTitleRu(),
                    'template' => $e->getTemplate(), 'noindex' => $e->isNoindex(), 'active' => $e->isActive()];
                break;
            case 'reviews':
                $row += ['author_uk' => $e->getAuthorUk(), 'city' => $e->getCity()?->getSlug(), 'stars' => $e->getStars(), 'has_image' => $e->getImageName() !== null, 'active' => $e->isActive()];
                break;
        }

        foreach (['En', 'Es'] as $suffix) {
            foreach (['slug', 'title', 'name', 'author'] as $property) {
                $getter = 'get' . ucfirst($property) . $suffix;
                if (method_exists($e, $getter)) {
                    $row[$property . '_' . strtolower($suffix)] = $e->{$getter}();
                }
            }
        }

        return $row;
    }

    /** @return array<string, mixed> */
    private function full(string $kind, object $e, ServiceSite $site): array
    {
        $row = $this->summary($kind, $e);
        foreach (self::FIELDS[$kind] as $key => $prop) {
            $row[$key] = $e->{$this->getter($e, $prop)}();
        }
        if (ImageInfo::hasImage($kind)) {
            $row['image'] = $this->images->describe($kind, $e, $site);
        }
        // зв'язки app.relations (прямі): {ключ: [ід записів]}
        $type = \App\ServiceSite\Relations::typeOf($e);
        if ($type !== null && ($forward = $this->relations->relations()->forward($type, $e instanceof ServicePage ? $e->getParent()?->getSlugUk() : null)) !== []) {
            $row['relations'] = [];
            foreach ($forward as $def) {
                $row['relations'][$def['key']] = $this->relations->ids($e, $def['key']);
            }
        }

        return $row;
    }

    /** @param array<string, array{0: mixed, 1: mixed}> $changed */
    private function audit(string $action, string $kind, object $e, array $changed): void
    {
        $token = $this->context->current();
        $this->logger->info('admin_api.' . $action, [
            'kind' => $kind, 'id' => $e->getId(), 'fields' => array_keys($changed),
            'user_id' => $token?->getUser()->getId(), 'user' => $token?->getUser()->getEmail(),
            'token_id' => $token?->getId(), 'token_prefix' => $token?->getPrefix(),
        ]);
    }
}
