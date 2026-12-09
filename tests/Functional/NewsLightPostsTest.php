<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AdminApi\AdminApiTokens;
use App\AdminApi\ApiScope;
use App\Entity\ServiceCity;
use App\Entity\ServicePost;
use App\Entity\ServicePostCategory;
use App\Entity\ServiceSite;
use App\Entity\User;
use App\Repository\ServicePostRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Можливості для тем типу NewsLight (09.12.2026): кілька рубрик у статті, лічильник переглядів і «Popular», попередня й
 * наступна стаття.
 */
final class NewsLightPostsTest extends HttpKernelTestCase
{
    private const SLUG = 'ci-newslight';
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120.0 Safari/537.36';

    private string $admin;
    private string $host;
    private string $email;
    private int $siteId = 0;
    private int $otherSiteId = 0;
    /** Випадкова підмережа IP на прогін: стан лімітера лежить у кеші поза БД і пережив би повторний прогін */
    private string $net = '';
    /** @var array<string, string> */
    private array $auth = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->admin = (string) ($_SERVER['ADMIN_HOST'] ?? getenv('ADMIN_HOST') ?: 'admin.ci.local');
        $em = $this->em();
        $em->getConnection()->executeStatement('DELETE FROM service_site WHERE slug = ?', [self::SLUG]);
        $suffix = bin2hex(random_bytes(3));
        $this->net = random_int(1, 254) . '.' . random_int(1, 254) . '.' . random_int(1, 254);
        $this->host = self::SLUG . '-' . $suffix . '.example';
        $site = (new ServiceSite())->setSlug(self::SLUG)->setName('CI newslight')->setApexDomain($this->host)->setMode(ServiceSite::MODE_CONTENT)->setBlogPrefix('novyny');
        $em->persist($site);
        $em->persist((new ServiceCity())->setSite($site)->setHost($this->host)->setSlug('main')->setIsApex(true)->setNameNomUk('Київ'));
        $em->persist((new ServicePostCategory())->setSite($site)->setSlugUk('news')->setTitleUk('Новини')->setPosition(1));
        $em->persist((new ServicePostCategory())->setSite($site)->setSlugUk('sport')->setTitleUk('Спорт')->setPosition(2));
        $em->persist((new ServicePostCategory())->setSite($site)->setSlugUk('culture')->setTitleUk('Культура')->setPosition(3));
        $this->email = 'ci-newslight-' . $suffix . '@example.com';
        $user = (new User())->setEmail($this->email)->setRoles(['ROLE_MODERATOR'])->setPassword('x')->setSites([self::SLUG]);
        $em->persist($user);
        $em->flush();
        $this->siteId = (int) $site->getId();

        /** @var AdminApiTokens $tokens */
        $tokens = self::getContainer()->get(AdminApiTokens::class);
        $issued = $tokens->issue($user, 'студія', [ApiScope::StudioWrite], 7, $user, [self::SLUG]);
        $this->auth = ['HTTP_AUTHORIZATION' => 'Bearer ' . $issued->plain, 'CONTENT_TYPE' => 'application/json'];
    }

    protected function tearDown(): void
    {
        $conn = $this->em()->getConnection();
        $conn->executeStatement('DELETE t FROM admin_api_token t JOIN `user` u ON u.id = t.user_id WHERE u.email = ?', [$this->email]);
        $conn->executeStatement('DELETE FROM `user` WHERE email = ?', [$this->email]);
        $conn->executeStatement('DELETE FROM service_site WHERE id IN (?, ?)', [$this->siteId, $this->otherSiteId]);
        parent::tearDown();
    }

    public function testExtraCategoriesListCountAndRender(): void
    {
        [$news, $sport, $culture] = $this->categories();
        $post = $this->post('match', 'Матч', '-2 days', $news);
        $post->addExtraCategory($sport)->addExtraCategory($news); // основна в додаткових — дубль
        $this->post('solo', 'Окрема', '-1 day', $culture);
        $this->em()->flush();
        $this->em()->clear();

        $site = $this->site();
        /** @var ServicePostRepository $repo */
        $repo = $this->em()->getRepository(ServicePost::class);
        $sportCat = $this->category('sport');
        self::assertSame(['match'], array_map(static fn (ServicePost $p): string => $p->slug('uk'), $repo->findPublishedFiltered($site, 'uk', $sportCat, null, 1, 10)), 'стаття в списку додаткової рубрики');
        self::assertSame(1, $repo->countPublishedFiltered($site, 'uk', $sportCat, null));
        $counts = $repo->countPublishedByCategory($site, 'uk');
        ksort($counts);
        self::assertSame([$this->category('news')->getId() => 1, $sportCat->getId() => 1, $this->category('culture')->getId() => 1], $counts, 'додаткова рубрика рахується, збіг з основною — ні');

        $match = $repo->findOneBy(['site' => $site, 'slugUk' => 'match']) ?? self::fail('стаття є');
        self::assertSame(['news', 'sport'], array_map(static fn (ServicePostCategory $c): string => $c->slug('uk'), $match->categoriesIn('uk')), 'основна першою, без повторів');

        $html = (string) $this->get('/novyny/match/')->getContent();
        self::assertStringContainsString('/novyny/category/sport/', $html, 'у статті є посилання на додаткову рубрику');
        $list = $this->get('/novyny/category/sport/');
        self::assertSame(200, $list->getStatusCode());
        self::assertStringContainsString('/novyny/match/', (string) $list->getContent());
    }

    public function testStudioSetsExtraCategories(): void
    {
        $put = fn (array $extra): array => $this->json($this->put('s1', ['category_slug' => 'news'] + $extra));
        $r = $put(['extra_category_slugs' => ['sport', 'news']]);
        self::assertSame('news', $r['category'] ?? null);
        self::assertSame(['sport'], $r['extra_categories'] ?? null, 'основна в додаткових не зберігається');

        self::assertSame(['sport'], $put([])['extra_categories'] ?? null, 'нема поля — набір не чіпаємо');
        self::assertSame([], $put(['extra_category_slugs' => []])['extra_categories'] ?? null, '[] — без додаткових');

        $bad = $this->put('s1', ['category_slug' => 'news', 'extra_category_slugs' => ['nema-takoi']]);
        self::assertSame(422, $bad->getStatusCode());
        self::assertArrayHasKey('extra_category_slugs', $this->json($bad)['fields'] ?? []);
    }

    public function testAdjacentPosts(): void
    {
        [$news] = $this->categories();
        $this->post('old', 'Стара', '-3 days', $news);
        $this->post('mid', 'Середня', '-2 days', $news);
        $this->post('new', 'Свіжа', '-1 day', $news);
        $draft = $this->post('draft', 'Чернетка', '-12 hours', $news);
        $draft->setActive(false);
        $this->em()->flush();
        $this->em()->clear();

        $repo = $this->em()->getRepository(ServicePost::class);
        $site = $this->site();
        $mid = $repo->findOneBy(['site' => $site, 'slugUk' => 'mid']) ?? self::fail();
        $adj = $repo->findAdjacent($site, $mid, 'uk');
        self::assertSame('old', $adj['prev']?->slug('uk'));
        self::assertSame('new', $adj['next']?->slug('uk'));
        $first = $repo->findOneBy(['site' => $site, 'slugUk' => 'old']) ?? self::fail();
        self::assertNull($repo->findAdjacent($site, $first, 'uk')['prev']);
        $last = $repo->findOneBy(['site' => $site, 'slugUk' => 'new']) ?? self::fail();
        self::assertNull($repo->findAdjacent($site, $last, 'uk')['next'], 'неактивна стаття сусідом не буває');

        $html = (string) $this->get('/novyny/mid/')->getContent();
        self::assertStringContainsString('rel="prev" href="/novyny/old/"', $html);
        self::assertStringContainsString('rel="next" href="/novyny/new/"', $html);
    }

    public function testCategoryLineIsBuiltFromExtrasNotFromPosition(): void
    {
        [$news, $sport] = $this->categories();
        $post = $this->post('only-extra', 'Лише додаткова', '-1 day', $news);
        $post->addExtraCategory($sport);
        $news->setActive(false); // основна неактивна: першою в categoriesIn() стає додаткова
        $this->post('plain', 'Без додаткових', '-2 days', $sport);
        $this->em()->flush();
        $this->em()->clear();

        $repo = $this->em()->getRepository(ServicePost::class);
        $only = $repo->findOneBy(['site' => $this->site(), 'slugUk' => 'only-extra']) ?? self::fail();
        self::assertSame(['sport'], array_map(static fn (ServicePostCategory $c): string => $c->slug('uk'), $only->categoriesIn('uk')), 'неактивна основна випадає зі списку');
        self::assertSame(['sport'], array_map(static fn (ServicePostCategory $c): string => $c->slug('uk'), $only->extraCategoriesIn('uk')), 'додаткова лишається додатковою');
        self::assertStringContainsString('class="c-cats"', (string) $this->get('/novyny/only-extra/')->getContent(), 'рядок рубрик є й з однією додатковою');
        self::assertStringNotContainsString('class="c-cats"', (string) $this->get('/novyny/plain/')->getContent(), 'без додаткових рядка нема');
    }

    public function testCategoryWithoutTranslationIsSkipped(): void
    {
        $main = (new ServicePostCategory())->setSlugUk('a')->setTitleUk('А');
        $extra = (new ServicePostCategory())->setSlugUk('b')->setTitleUk('Б');
        $post = (new ServicePost())->setCategory($main)->addExtraCategory($extra)->addExtraCategory($main);
        self::assertSame([$main, $extra], $post->categoriesIn('uk'));
        self::assertSame([$extra], $post->extraCategoriesIn('uk'), 'основна в додаткових не дублюється');
        self::assertSame([], $post->categoriesIn('en'), 'рубрик без en-перекладу в en-статті нема');
        self::assertSame([], $post->extraCategoriesIn('en'));
    }

    public function testExtraCategoryOfAnotherBrandIsInvalid(): void
    {
        $other = (new ServiceSite())->setSlug(self::SLUG . '-o')->setName('CI other')->setApexDomain(self::SLUG . '-o.example')->setMode(ServiceSite::MODE_CONTENT);
        $this->em()->persist($other);
        $foreign = (new ServicePostCategory())->setSite($other)->setSlugUk('chuzha')->setTitleUk('Чужа');
        $this->em()->persist($foreign);
        $this->em()->flush();
        $this->otherSiteId = (int) $other->getId();

        $post = $this->post('own', 'Своя', '-1 day', $this->category('news'));
        $post->addExtraCategory($foreign);
        $violations = self::getContainer()->get('validator')->validate($post);
        $paths = array_map(static fn ($v): string => $v->getPropertyPath(), iterator_to_array($violations));
        self::assertContains('extraCategories', $paths, 'рубрика іншого бренду відхиляється');
        $post->removeExtraCategory($foreign);
        self::assertNotContains('extraCategories', array_map(static fn ($v): string => $v->getPropertyPath(), iterator_to_array(self::getContainer()->get('validator')->validate($post))));
    }

    public function testAdjacentEdgeCases(): void
    {
        [$news] = $this->categories();
        $same = new \DateTimeImmutable('-2 days');
        $a = $this->post('t1', 'Перша', '-2 days', $news)->setPublishedAt($same);
        $b = $this->post('t2', 'Друга', '-2 days', $news)->setPublishedAt($same);
        $nodate = $this->post('nodate', 'Без дати', '-1 day', $news)->setPublishedAt(null);
        $this->post('future', 'У майбутньому', '+2 days', $news);
        $this->em()->flush();
        $this->em()->clear();

        $repo = $this->em()->getRepository(ServicePost::class);
        $site = $this->site();
        $one = $repo->findOneBy(['site' => $site, 'slugUk' => 't1']) ?? self::fail();
        $two = $repo->findOneBy(['site' => $site, 'slugUk' => 't2']) ?? self::fail();
        self::assertSame('t2', $repo->findAdjacent($site, $one, 'uk')['next']?->slug('uk'), 'за однакової дати порядок за id');
        self::assertSame('t1', $repo->findAdjacent($site, $two, 'uk')['prev']?->slug('uk'));
        self::assertNull($repo->findAdjacent($site, $two, 'uk')['next'], 'стаття з майбутньою датою сусідом не буває');
        $none = $repo->findOneBy(['site' => $site, 'slugUk' => 'nodate']) ?? self::fail();
        self::assertSame(['prev' => null, 'next' => null], $repo->findAdjacent($site, $none, 'uk'), 'без дати публікації сусідів нема');
    }

    public function testViewBeaconAndPopular(): void
    {
        [$news] = $this->categories();
        $a = $this->post('aaa', 'Перша', '-3 days', $news);
        $b = $this->post('bbb', 'Друга', '-2 days', $news);
        $this->post('ccc', 'Без переглядів', '-1 day', $news);
        $draft = $this->post('ddd', 'Чернетка', '-1 day', $news);
        $draft->setActive(false);
        $this->em()->flush();
        $ids = [$a->getId(), $b->getId(), $draft->getId()];
        $this->em()->clear();

        self::assertStringContainsString('/_/pv/' . $ids[0] . '?l=uk', (string) $this->get('/novyny/aaa/')->getContent(), 'на сторінці статті є маяк з мовою');

        self::assertSame(204, $this->pv($ids[0])->getStatusCode());
        $this->pv($ids[1], 'uk', self::UA, '203.0.113.2');
        $this->pv($ids[1], 'uk', self::UA, '203.0.113.3');
        $this->pv($ids[1], 'uk', self::UA, '203.0.113.4');
        // той самий відвідувач (IP) удруге й утретє тією ж мовою не рахується
        $this->pv($ids[1], 'uk', self::UA, '203.0.113.2');
        $this->pv($ids[1], 'uk', self::UA, '203.0.113.2');
        $this->pv($ids[2]); // неактивна — не рахується
        $this->pv($ids[0], 'uk', 'Googlebot/2.1 (+http://www.google.com/bot.html)'); // бот — не рахується
        $this->pv($ids[0], 'uk', '');
        $this->pv($ids[0], 'xx', self::UA, '203.0.113.9'); // мови нема в бренду — не рахується
        $this->pv($ids[0], 'en', self::UA, '203.0.113.9'); // en не увімкнена в бренду й статті англійською нема

        $conn = $this->em()->getConnection();
        $views = static fn (int $id): array => $conn->fetchAssociative('SELECT views_uk, views_ru, views_en FROM service_post WHERE id = ?', [$id]) ?: [];
        self::assertSame(['views_uk' => 1, 'views_ru' => 0, 'views_en' => 0], array_map('intval', $views($ids[0])), 'бот, порожній UA і чужа мова не рахуються');
        self::assertSame(3, (int) $views($ids[1])['views_uk'], 'повтори того ж відвідувача не накручують');
        self::assertSame(0, (int) $views($ids[2])['views_uk'], 'неактивна не рахується');

        $repo = $this->em()->getRepository(ServicePost::class);
        self::assertSame(['bbb', 'aaa'], array_map(static fn (ServicePost $p): string => $p->slug('uk'), $repo->findPopular($this->site(), 'uk', 5)), 'за переглядами, без нульових і неактивних');
        self::assertSame(['bbb'], array_map(static fn (ServicePost $p): string => $p->slug('uk'), $repo->findPopular($this->site(), 'uk', 1)));

        // мови рахуються окремо: ru-перегляд тієї ж статті (ru у бренду нема, тож hit на рівні репозиторію) не змішується з uk
        self::assertTrue($repo->hit($ids[0], 'ru'));
        self::assertFalse($repo->hit($ids[0], 'xx'));
        $this->em()->clear();
        $first = $this->em()->getRepository(ServicePost::class)->find($ids[0]) ?? self::fail();
        self::assertSame([1, 1, 0], [$first->views('uk'), $first->views('ru'), $first->views('en')]);
    }

    private function pv(?int $id, string $locale = 'uk', string $ua = self::UA, string $ip = '203.0.113.1'): Response
    {
        $ip = str_replace('203.0.113.', $this->net . '.', $ip);
        return $this->send('POST', 'https://' . $this->host . '/_/pv/' . $id . '?l=' . $locale, '', ['HTTP_USER_AGENT' => $ua, 'REMOTE_ADDR' => $ip]);
    }

    private function get(string $path): Response
    {
        return $this->send('GET', 'https://' . $this->host . $path, '', ['HTTP_USER_AGENT' => self::UA]);
    }

    /** @param array<string, mixed> $extra */
    private function put(string $externalId, array $extra): Response
    {
        $body = (string) json_encode($extra + ['lang' => 'uk', 'group_id' => '00000000-0000-4000-8000-0000000000d1', 'title' => 'Новина', 'slug' => 'novyna-' . $externalId, 'body_html' => '<p>Текст.</p>']);

        return $this->send('PUT', 'https://' . $this->admin . '/api/studio/' . self::SLUG . '/articles/' . $externalId, $body, $this->auth);
    }

    private function post(string $slug, string $title, string $when, ?ServicePostCategory $category): ServicePost
    {
        $post = (new ServicePost())->setSite($this->site())->setSlugUk($slug)->setTitleUk($title)->setDescUk('<p>Текст</p>')
            ->setPublishedAt(new \DateTimeImmutable($when))->setActive(true)->setCategory($category);
        $this->em()->persist($post);
        $this->em()->flush();

        return $post;
    }

    /** @return array{ServicePostCategory, ServicePostCategory, ServicePostCategory} */
    private function categories(): array
    {
        return [$this->category('news'), $this->category('sport'), $this->category('culture')];
    }

    private function category(string $slug): ServicePostCategory
    {
        return $this->em()->getRepository(ServicePostCategory::class)->findOneBy(['site' => $this->site(), 'slugUk' => $slug]) ?? self::fail('рубрика ' . $slug);
    }

    private function site(): ServiceSite
    {
        return $this->em()->find(ServiceSite::class, $this->siteId) ?? self::fail('бренд є');
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $data = json_decode((string) $response->getContent(), true);

        return \is_array($data) ? $data : [];
    }

    /** @param array<string, string> $server */
    private function send(string $method, string $url, string $body, array $server): Response
    {
        $kernel = static::$kernel ?? throw new \LogicException('bootKernel() спершу');
        $request = Request::create($url, $method, [], [], [], $server, $body);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        return $em;
    }
}
