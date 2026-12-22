<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceCity;
use App\Entity\ServiceDistrict;
use App\Entity\ServiceItem;
use App\Entity\ServicePage;
use App\Entity\ServicePost;
use App\Entity\ServiceSite;
use App\Form\RelationsType;
use App\ServiceSite\RelationManager;
use App\Tests\Support\RelationsKernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Form\FormFactoryInterface;
use Twig\Environment;

/**
 * Зв'язки між записами (app.relations): запис із seed, порядок і основний, зворотний бік, фільтри to_parent / to_category,
 * чистка при видаленні, Twig related(), форма вкладки «Зв'язки». Конфіг — tests/Support/RelationsKernel.
 */
final class RelationsTest extends HttpKernelTestCase
{
    private string $s;
    private string $pack;

    protected static function getKernelClass(): string
    {
        return RelationsKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->s = bin2hex(random_bytes(4));
        $this->pack = sys_get_temp_dir() . '/rel-pack-' . $this->s;
        mkdir($this->pack . '/content', 0o777, true);
        self::assertSame(0, $this->seed(<<<YAML
            categories:
              - {slug: svc, title_uk: Послуги}
              - {slug: other, title_uk: Інше}
            items:
              - {slug: a, category: svc, title_uk: Послуга A}
              - {slug: b, category: svc, title_uk: Послуга B}
              - {slug: c, category: other, title_uk: Послуга C}
            districts:
              - {city: main, slug: st-kilda, name_uk: St Kilda, name_en: St Kilda, title_es: Título, relations: {district_items: [a]}}
              - {city: main, slug: southbank, name_uk: Southbank, name_es: Southbank, title_en: Title}
            posts:
              - {slug: p1, title_uk: Пост 1, relations: {post_items: [b, a], author: [ann]}}
              - {slug: p2, title_uk: Пост 2, relations: {post_items: [a]}}
            pages:
              - {slug: team, title_uk: Команда}
              - {slug: ann, parent: team, title_uk: Анна}
              - {slug: bob, parent: team, title_uk: Богдан}
              - {slug: cases, title_uk: Кейси}
              - {slug: case1, parent: cases, title_uk: Кейс 1, relations: {case_items: [a], case_districts: [st-kilda]}}
              - {slug: loose, title_uk: Окрема}
            YAML, $out), $out);
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $db = $em->getConnection();
        foreach (['', '-o'] as $suffix) {
            $siteId = $db->fetchOne('SELECT id FROM service_site WHERE slug = ?', ["rel-{$this->s}$suffix"]);
            if ($siteId === false) {
                continue;
            }
            // зв'язки поліморфні (без FK): при видаленні сайту каскадом БД їхні рядки лишаються — прибираємо
            foreach (['item' => 'service_item', 'post' => 'service_post', 'page' => 'service_page'] as $type => $table) {
                $db->executeStatement("DELETE FROM service_relation WHERE from_type = ? AND from_id IN (SELECT id FROM $table WHERE site_id = ?)", [$type, $siteId]);
            }
            $db->executeStatement("DELETE FROM service_relation WHERE from_type = 'district' AND from_id IN (SELECT d.id FROM service_district d JOIN service_city c ON c.id = d.city_id WHERE c.site_id = ?)", [$siteId]);
            $db->executeStatement('DELETE FROM service_site WHERE id = ?', [$siteId]);
        }
        (new \Symfony\Component\Filesystem\Filesystem())->remove($this->pack);
        parent::tearDown();
    }

    public function testSeedWritesOrderedRelationsAndReverseSide(): void
    {
        $m = $this->manager();
        $p1 = $this->post('p1');

        self::assertSame([$this->item('b')->getId(), $this->item('a')->getId()], $m->ids($p1, 'post_items'), 'порядок з файлу: перший — основний');
        self::assertSame($this->item('b')->getId(), $m->primary($p1, 'post_items')?->getId());
        self::assertSame([$this->page('ann')->getId()], $m->ids($p1, 'author'));
        self::assertSame(1, (int) $this->em()->getConnection()->fetchOne("SELECT COUNT(*) FROM service_relation WHERE from_type = 'post' AND from_id = ? AND rel_key = 'post_items' AND is_primary = 1", [$p1->getId()]), 'основний позначено');

        // зворотний бік читається тією ж функцією за reverse.key
        $a = $this->item('a');
        self::assertEqualsCanonicalizing([$p1->getId(), $this->post('p2')->getId()], array_map(static fn (object $r) => $r->getId(), $m->related($a, 'item_posts')));
        self::assertSame([$p1->getId()], array_map(static fn (object $r) => $r->getId(), $m->related($this->page('ann'), 'author_posts')));
    }

    public function testReseedReplacesListedKeysAndKeepsOthers(): void
    {
        $m = $this->manager();
        self::assertSame(0, $this->seed("posts:\n  - {slug: p1, title_uk: Пост 1, relations: {post_items: [a]}}", $out), $out);

        $p1 = $this->post('p1');
        self::assertSame([$this->item('a')->getId()], $m->ids($p1, 'post_items'), 'список у файлі замінює попередній');
        self::assertSame([$this->page('ann')->getId()], $m->ids($p1, 'author'), 'ключа, якого нема у файлі, seed не чіпає');
    }

    public function testFiltersAndDirectionAreEnforced(): void
    {
        $m = $this->manager();
        $p1 = $this->post('p1');
        // to_parent: автор — лише сторінка з батьком team
        $this->expectFailure(fn () => $m->set($p1, 'author', [$this->page('loose')->getId()]), 'to_parent');
        // to_category: лише послуги розділу svc
        $this->expectFailure(fn () => $m->set($this->page('case1'), 'case_items', [$this->item('c')->getId()]), 'to_category');
        // зворотний ключ лише читається, невідомий — помилка
        $this->expectFailure(fn () => $m->set($this->item('a'), 'item_posts', [$p1->getId()]), 'зворотний');
        $this->expectFailure(fn () => $m->set($p1, 'nope', []), 'не описано');
        // неіснуюча ціль і зв'язок не від того типу
        $this->expectFailure(fn () => $m->set($p1, 'post_items', [999999999]), 'не існує');
        $this->expectFailure(fn () => $m->set($this->item('a'), 'post_items', []), 'іде від');
        // from_parent: сторінка поза cases зв'язку case_items не має
        self::assertSame([], $m->relations()->forward('page', 'team'));
    }

    public function testRelationsStayInsideOneSite(): void
    {
        self::assertSame(0, $this->seed("categories:\n  - {slug: svc, title_uk: Послуги}\nitems:\n  - {slug: zz, category: svc, title_uk: Чужа послуга}", $out, '-o'), $out);
        $foreign = (int) $this->em()->getConnection()->fetchOne('SELECT i.id FROM service_item i JOIN service_site s ON s.id = i.site_id WHERE s.slug = ? AND i.slug_uk = ?', ["rel-{$this->s}-o", 'zz']);
        self::assertGreaterThan(0, $foreign);
        $m = $this->manager();
        $p1 = $this->post('p1');

        $this->expectFailure(fn () => $m->set($p1, 'post_items', [$foreign]), 'з іншого сайту');
        $this->expectFailure(fn () => $m->stageSlugs($p1, 'post_items', ['zz']), 'не знайдено');
        self::assertNotContains('Чужа послуга', array_keys($m->choices($m->relations()->get('post_items'), $p1)), 'у виборі адмінки чужих послуг нема');
    }

    public function testRecordCannotRelateToItself(): void
    {
        $m = $this->manager();
        $p1 = $this->post('p1');
        $p2 = $this->post('p2');

        $this->expectFailure(fn () => $m->set($p1, 'see_also', [$p1->getId()]), 'сам на себе');
        $m->set($p1, 'see_also', [$p2->getId()]);
        self::assertSame([$p2->getId()], $m->ids($p1, 'see_also'));
        self::assertNotContains('Пост 1', array_keys($m->choices($m->relations()->get('see_also'), $p1)), 'себе в списку вибору нема');
    }

    public function testRelatedHidesRecordsWithoutTextInPageLocale(): void
    {
        $m = $this->manager();
        $db = $this->em()->getConnection();
        $db->executeStatement('UPDATE service_item SET title_en = ? WHERE id = ?', ['Service A', $this->item('a')->getId()]);
        $this->em()->clear();
        $p1 = $this->post('p1');

        self::assertCount(2, $m->related($p1, 'post_items', 'uk'));
        self::assertSame(['Service A'], array_map(static fn (object $r) => $r->getTitleEn(), $m->related($p1, 'post_items', 'en')), 'на /en/ лише записи з англійським текстом');
    }

    public function testSingleRelationKeepsOneAndDuplicatesCollapse(): void
    {
        $m = $this->manager();
        $p1 = $this->post('p1');
        $m->set($p1, 'author', [$this->page('bob')->getId(), $this->page('ann')->getId()]);
        self::assertSame([$this->page('bob')->getId()], $m->ids($p1, 'author'));

        $a = $this->item('a')->getId();
        $m->set($p1, 'post_items', [$a, (string) $a, $a]);
        self::assertSame([$a], $m->ids($p1, 'post_items'), 'дублі зводяться до одного');
        $m->set($p1, 'post_items', []);
        self::assertSame([], $m->ids($p1, 'post_items'), 'порожній список прибирає зв\'язок');
    }

    public function testRelatedSkipsInactiveAndMissingRecords(): void
    {
        $m = $this->manager();
        $p1 = $this->post('p1');
        $b = $this->item('b');
        $this->em()->getConnection()->executeStatement('UPDATE service_item SET active = 0 WHERE id = ?', [$b->getId()]);
        $this->em()->clear();

        self::assertSame([$this->item('a')->getId()], array_map(static fn (object $r) => $r->getId(), $m->related($this->post('p1'), 'post_items')), 'вимкнений запис не показується');
        self::assertSame([], $m->related($p1, 'author_posts'), 'у запису без зворотних посилань порожньо');
    }

    public function testRemovingRecordsCleansRelationsOnBothSides(): void
    {
        $db = $this->em()->getConnection();
        $p1 = $this->post('p1');
        $p1Id = $p1->getId();
        $aId = $this->item('a')->getId();

        $this->em()->remove($p1);
        $this->em()->flush();
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM service_relation WHERE (from_type = 'post' AND from_id = ?)", [$p1Id]), 'зв\'язки видаленої статті');

        // p2 → a лишився; видаляємо ціль a: рядок зі зворотного боку зникає теж
        self::assertSame(3, (int) $db->fetchOne("SELECT COUNT(*) FROM service_relation WHERE to_type = 'item' AND to_id = ?", [$aId]), 'передумова: на a вказують p2, case1 і район st-kilda');
        $this->em()->remove($this->item('a'));
        $this->em()->flush();
        self::assertSame(0, (int) $db->fetchOne("SELECT COUNT(*) FROM service_relation WHERE to_type = 'item' AND to_id = ?", [$aId]), 'зв\'язки, що вели на видалену послугу');
    }

    public function testTwigRelated(): void
    {
        $twig = static::getContainer()->get(Environment::class);
        $tpl = $twig->createTemplate("{% for i in related(post, 'post_items') %}{{ i.titleUk }};{% endfor %}|{{ related_primary(post, 'post_items').titleUk }}|{{ related(item, 'item_posts')|length }}|{{ related(post, 'unknown')|length }}");

        self::assertSame('Послуга B;Послуга A;|Послуга B|2|0', $tpl->render(['post' => $this->post('p1'), 'item' => $this->item('a')]));
    }

    public function testFormStagesSelectionAndListenerWritesAfterFlush(): void
    {
        $p2 = $this->post('p2');
        $form = static::getContainer()->get(FormFactoryInterface::class)->create(RelationsType::class, null, ['record' => $p2, 'csrf_protection' => false]);
        self::assertTrue($form->has('post_items') && $form->has('author'), 'прямі зв\'язки статті');
        self::assertFalse($form->has('item_posts'), 'зворотних для статті нема');

        $b = $this->item('b')->getId();
        $a = $this->item('a')->getId();
        $form->submit(['post_items' => [(string) $b, (string) $a], 'author' => (string) $this->page('bob')->getId()]);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        $this->em()->flush();

        $m = $this->manager();
        self::assertSame([$b, $a], $m->ids($p2, 'post_items'));
        self::assertSame([$this->page('bob')->getId()], $m->ids($p2, 'author'));

        // порядок вибору не губиться під час повторного відкриття форми: обрані йдуть першими, у своєму порядку
        $again = static::getContainer()->get(FormFactoryInterface::class)->create(RelationsType::class, null, ['record' => $p2, 'csrf_protection' => false])->createView();
        self::assertSame([(string) $b, (string) $a], array_slice(array_values(array_map(static fn ($c): string => $c->value, $again['post_items']->vars['choices'])), 0, 2));

        // зворотних списків у формі нема: зв'язок обирають з одного боку
        $ann = static::getContainer()->get(FormFactoryInterface::class)->create(RelationsType::class, null, ['record' => $this->page('ann'), 'csrf_protection' => false]);
        self::assertFalse($ann->has('author_posts'));
        self::assertFalse($ann->has('author'), 'author — зв\'язок статей, у сторінки його нема');
    }

    public function testEditableReverseSideKeepsSourceOrder(): void
    {
        $m = $this->manager();
        $p1 = $this->post('p1');
        $ann = $this->page('ann');
        $bob = $this->page('bob');
        $m->set($p1, 'post_authors', [$bob->getId()]);
        $form = fn () => static::getContainer()->get(FormFactoryInterface::class)
            ->create(RelationsType::class, null, ['record' => $ann, 'csrf_protection' => false]);
        $save = function (array $posts) use ($form): void {
            $f = $form();
            $f->submit(['author_articles' => array_map('strval', $posts)]);
            self::assertTrue($f->isValid(), (string) $f->getErrors(true));
            $this->em()->flush();
        };

        $save([$p1->getId()]);
        self::assertSame([$bob->getId(), $ann->getId()], $m->ids($p1, 'post_authors'), 'доданий з картки автора — в кінець');

        $m->set($p1, 'post_authors', [$ann->getId(), $bob->getId()]);
        $save([$p1->getId()]);
        self::assertSame([$ann->getId(), $bob->getId()], $m->ids($p1, 'post_authors'), 'повторне збереження порядок не чіпає');

        $save([]);
        self::assertSame([$bob->getId()], $m->ids($p1, 'post_authors'));
        self::assertFalse(static::getContainer()->get(FormFactoryInterface::class)
            ->create(RelationsType::class, null, ['record' => $this->page('loose'), 'csrf_protection' => false])
            ->has('author_articles'), 'сторінка не з team автором бути не може');
    }

    public function testFormRejectsTargetOutsideFilter(): void
    {
        $form = static::getContainer()->get(FormFactoryInterface::class)->create(RelationsType::class, null, ['record' => $this->post('p2'), 'csrf_protection' => false]);
        $form->submit(['author' => (string) $this->page('loose')->getId()]);

        self::assertFalse($form->isValid());
    }

    public function testTwigReadsDistrictsInSelectedOrderAndFiltersThem(): void
    {
        $m = $this->manager();
        $page = $this->page('case1');
        $stKilda = $this->district('st-kilda');
        $southbank = $this->district('southbank');
        $m->set($page, 'case_districts', [$southbank->getId(), $stKilda->getId()]);

        $twig = static::getContainer()->get(Environment::class);
        $tpl = $twig->createTemplate("{% for d in related(page, 'case_districts') %}{{ d.nameUk }};{% endfor %}|{{ related(district, 'district_cases')[0].titleUk }}");
        $context = ['page' => $page, 'district' => $stKilda];
        self::assertSame('Southbank;St Kilda;|Кейс 1', $tpl->render($context));
        $localized = $twig->createTemplate("{% for d in related(page, 'case_districts', locale) %}{{ d.slugUk }};{% endfor %}");
        self::assertSame('st-kilda;', $localized->render(['page' => $page, 'locale' => 'en']));
        self::assertSame('southbank;', $localized->render(['page' => $page, 'locale' => 'es']));

        $southbank->setActive(false);
        $this->em()->flush();
        self::assertSame('St Kilda;|Кейс 1', $tpl->render($context));
    }

    public function testSeedDistrictRelationsAndCityFilter(): void
    {
        $m = $this->manager();
        $mainId = $this->district('st-kilda')->getId();
        $pages = "pages:\n  - {slug: case1, parent: cases, title_uk: Кейс 1, relations: {case_districts: [st-kilda]}}";
        self::assertSame([$mainId], $m->ids($this->page('case1'), 'case_districts'));
        self::assertSame([$this->item('a')->getId()], $m->ids($this->district('st-kilda'), 'district_items'));
        self::assertSame(0, $this->seed($pages, $out), $out);
        self::assertSame([$mainId], $m->ids($this->page('case1'), 'case_districts'));

        self::assertNotSame(0, $this->seed(str_replace('st-kilda', 'missing', $pages), $out));
        self::assertStringContainsString('pages case1', $out);
        self::assertStringContainsString('missing', $out);
        $branch = "districts:\n  - {city: branch, slug: st-kilda, name_uk: St Kilda}\n";
        self::assertSame(0, $this->seed($branch, $out), $out);
        self::assertNotSame(0, $this->seed($pages, $out));
        self::assertStringContainsString('неоднозначний', $out);
        self::assertStringContainsString('branch', $out);
        self::assertStringContainsString('main', $out);

        self::assertSame(0, $this->seed(str_replace('case_districts', 'case_main_districts', $pages), $out), $out);
        $page = $this->page('case1');
        self::assertSame([$mainId], $m->ids($page, 'case_main_districts'));
        $branchId = $this->district('st-kilda', 'branch')->getId();
        $this->expectFailure(fn () => $m->set($page, 'case_main_districts', [$branchId]), 'to_city');
        $choices = $m->choices($m->relations()->get('case_districts'), $page);
        self::assertSame($mainId, $choices['St Kilda (Головне)']);
        self::assertSame($branchId, $choices['St Kilda (Філія)']);
        self::assertNotContains($branchId, $m->choices($m->relations()->get('case_main_districts'), $page));
    }

    public function testDistrictRelationsStayInsideOneSite(): void
    {
        self::assertSame(0, $this->seed("districts:\n  - {city: main, slug: foreign, name_uk: Чужий район}", $out, '-o'), $out);
        $foreign = $this->district('foreign', 'main', '-o')->getId();
        $page = $this->page('case1');
        $m = $this->manager();

        $this->expectFailure(fn () => $m->set($page, 'case_districts', [$foreign]), 'з іншого сайту');
        $this->expectFailure(fn () => $m->stageSlugs($page, 'case_districts', ['foreign']), 'не знайдено');
        self::assertNotContains($foreign, $m->choices($m->relations()->get('case_districts'), $page));

        self::assertNotSame(0, $this->seed("pages:\n  - {slug: case1, parent: cases, title_uk: Кейс 1, relations: {case_districts: [foreign]}}", $out));
        self::assertStringContainsString('не знайдено', $out);

        $form = static::getContainer()->get(FormFactoryInterface::class)->create(RelationsType::class, null, ['record' => $this->page('case1'), 'csrf_protection' => false]);
        $form->submit(['case_districts' => [(string) $foreign]]);
        self::assertFalse($form->isValid());
    }

    private function district(string $slug, string $city = 'main', string $suffix = ''): ServiceDistrict
    {
        $site = $this->em()->getRepository(ServiceSite::class)->findOneBy(['slug' => "rel-{$this->s}$suffix"]);
        $city = $this->em()->getRepository(ServiceCity::class)->findOneBy(['site' => $site, 'slug' => $city]);

        return $this->em()->getRepository(ServiceDistrict::class)->findOneBy(['city' => $city, 'slugUk' => $slug]) ?? throw new \LogicException($slug);
    }

    private function manager(): RelationManager
    {
        return static::getContainer()->get(RelationManager::class);
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }

    private function siteEntity(): ServiceSite
    {
        $site = $this->em()->getRepository(ServiceSite::class)->findOneBy(['slug' => "rel-{$this->s}"]);
        self::assertNotNull($site);

        return $site;
    }

    private function post(string $slug): ServicePost
    {
        return $this->em()->getRepository(ServicePost::class)->findOneBy(['site' => $this->siteEntity(), 'slugUk' => $slug]) ?? throw new \LogicException($slug);
    }

    private function page(string $slug): ServicePage
    {
        return $this->em()->getRepository(ServicePage::class)->findOneBy(['site' => $this->siteEntity(), 'slugUk' => $slug]) ?? throw new \LogicException($slug);
    }

    private function item(string $slug): ServiceItem
    {
        return $this->em()->getRepository(ServiceItem::class)->findOneBy(['site' => $this->siteEntity(), 'slugUk' => $slug]) ?? throw new \LogicException($slug);
    }

    private function expectFailure(callable $call, string $fragment): void
    {
        try {
            $call();
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString($fragment, $e->getMessage());

            return;
        }
        self::fail('очікувалась InvalidArgumentException («' . $fragment . '»)');
    }

    private function seed(string $body, ?string &$out, string $suffix = ''): int
    {
        $host = "rel-{$this->s}$suffix.example";
        $file = $this->pack . '/content/seed.yaml';
        file_put_contents($file, "site: {slug: rel-{$this->s}$suffix, name: 'Rel', apex: $host}\n"
            . "cities:\n  - {slug: main, host: $host, apex: true, name_nom_uk: 'Головне'}\n  - {slug: branch, host: branch.$host, name_nom_uk: 'Філія'}\n" . $body . "\n");
        $app = new Application(static::$kernel);
        $app->setAutoExit(false);
        $app->setCatchExceptions(true);
        $code = $app->run(new ArrayInput(['command' => 'app:site:seed', 'file' => $file]), $buffer = new BufferedOutput());
        $out = $buffer->fetch();
        $this->em()->clear();

        return $code;
    }
}
