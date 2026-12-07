<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServicePage;
use App\Tests\Support\PageDepthKernel;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Сторінки app.pages глибиною до трьох сегментів: /<a>/<b>/<c>/; однаковий слаг під різними батьками; великі літери в
 * сегменті (адреса чутлива до регістру); seed сторінок окремими файлами JSONL (десятки тисяч сторінок).
 */
final class PageDepthTest extends HttpKernelTestCase
{
    private string $s;
    private string $host;
    private string $pack;

    protected static function getKernelClass(): string
    {
        return PageDepthKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->s = bin2hex(random_bytes(4));
        $this->host = "depth-{$this->s}.example";
        $this->pack = sys_get_temp_dir() . '/depth-' . $this->s;
        mkdir($this->pack . '/content', 0o777, true);
    }

    protected function tearDown(): void
    {
        (new Filesystem())->remove($this->pack);
        $this->em()->getConnection()->executeStatement('DELETE FROM service_site WHERE slug = ?', ["depth-{$this->s}"]);
        parent::tearDown();
    }

    public function testThreeSegmentsSameSlugAndUppercase(): void
    {
        $this->seedTree();

        foreach (['/rules/' => 'Rules', '/rules/AK/' => 'Alaska rules', '/goods/dealers/AK/' => 'Alaska dealers', '/goods/models/k-134/' => 'Model K-134'] as $path => $h1) {
            $r = $this->get($path);
            self::assertSame(200, $r->getStatusCode(), $path);
            self::assertStringContainsString($h1, (string) $r->getContent(), $path);
            self::assertStringContainsString('<link rel="canonical" href="https://' . $this->host . $path . '">', (string) $r->getContent(), $path);
        }
        foreach (['/rules/ak/', '/goods/dealers/ak/', '/dealers/AK/', '/models/k-134/', '/goods/k-134/', '/goods/models/none/', '/goods/models/k-134/more/', '/AK/'] as $path) {
            self::assertSame(404, $this->get($path)->getStatusCode(), $path);
        }
        $r = $this->get('/goods/models/k-134');
        self::assertSame([301, 'https://' . $this->host . '/goods/models/k-134/'], [$r->getStatusCode(), $r->headers->get('Location')]);
        // сторінка в нижньому регістрі, запит у верхньому — 301, як і в решти адрес рушія
        self::assertSame('https://' . $this->host . '/rules/', $this->get('/RULES/')->headers->get('Location'));
        // крихти: усі предки
        $html = (string) $this->get('/goods/models/k-134/')->getContent();
        self::assertStringContainsString('href="/goods/"', $html);
        self::assertStringContainsString('href="/goods/models/"', $html);
    }

    /** template: folder — сегмент адреси без сторінки: сам 404 і поза картами, дочірні живуть */
    public function testFolderGivesPathButNoPage(): void
    {
        self::assertSame(0, $this->seed(<<<'YAML'
            pages:
              - {slug: goods, title_en: Goods}
              - {slug: models, parent: goods, title_en: Models, template: folder, footer: true}
              - {slug: k-134, parent: goods/models, title_en: Model K-134}
              - {slug: map, title_en: Site map, template: sitemap}
            YAML, $out), $out);

        self::assertSame(404, $this->get('/goods/models/')->getStatusCode());
        $r = $this->get('/goods/models/k-134/');
        self::assertSame(200, $r->getStatusCode());
        $html = (string) $r->getContent();
        self::assertStringContainsString('href="/goods/"', $html);
        self::assertStringNotContainsString('/goods/models/"', $html, 'ні крихти, ні футер, ні JSON-LD не ведуть на розділ без сторінки');
        self::assertStringNotContainsString('/goods/models/"', (string) $this->get('/goods/')->getContent(), 'список дочірніх');

        $xml = (string) $this->get('/sitemap.xml')->getContent();
        self::assertStringContainsString('/goods/models/k-134/</loc>', $xml);
        self::assertStringNotContainsString('/goods/models/</loc>', $xml);

        $map = (string) $this->get('/map/')->getContent();
        self::assertStringContainsString('href="/goods/models/k-134/"', $map, 'гілка розділу лишається в HTML-карті');
        self::assertStringNotContainsString('href="/goods/models/"', $map);
    }

    /**
     * InnoDB бере для ключа site_id будь-який індекс, що починається з site_id (який саме — може змінитися після рестарту
     * MySQL). Якщо в ньому є parent_id, каскад «сайт → сторінки → parent_id = NULL» падає з 1452 і сайт не видаляється.
     */
    public function testNoSiteIndexContainsParent(): void
    {
        $columns = [];
        foreach ($this->em()->getConnection()->fetchAllAssociative('SELECT INDEX_NAME AS i, COLUMN_NAME AS c FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', ['service_page']) as $r) {
            $columns[$r['i']][] = $r['c'];
        }
        self::assertSame(['parent_id', 'site_id', 'slug_uk'], $columns['uniq_svc_page_parent_slug_uk']);
        self::assertSame([], array_keys(array_filter($columns, static fn (array $c): bool => $c[0] === 'site_id' && \in_array('parent_id', $c, true))));
    }

    public function testDeletingSiteRemovesPageTree(): void
    {
        $this->seedTree();
        $db = $this->em()->getConnection();
        $id = (int) $db->fetchOne('SELECT id FROM service_site WHERE slug = ?', ["depth-{$this->s}"]);
        self::assertSame(7, (int) $db->fetchOne('SELECT COUNT(*) FROM service_page WHERE site_id = ?', [$id]));
        $db->executeStatement('DELETE FROM service_site WHERE id = ?', [$id]);
        self::assertSame(0, (int) $db->fetchOne('SELECT COUNT(*) FROM service_page WHERE site_id = ?', [$id]));
    }

    public function testIndexHtmlRedirectsToPage(): void
    {
        $this->seedTree();
        foreach (['/rules/index.html' => '/rules/', '/goods/models/k-134/index.html' => '/goods/models/k-134/', '/index.html' => '/'] as $from => $to) {
            $r = $this->get($from);
            self::assertSame([301, 'https://' . $this->host . $to], [$r->getStatusCode(), $r->headers->get('Location')], $from);
        }
    }

    public function testStateOfAnyAncestorApplies(): void
    {
        $this->seedTree();
        $map = (string) $this->get('/sitemap.xml')->getContent();
        self::assertStringContainsString('https://' . $this->host . '/goods/models/k-134/<', $map);
        self::assertStringContainsString('https://' . $this->host . '/goods/dealers/AK/<', $map);

        $db = $this->em()->getConnection();
        $goods = (int) $db->fetchOne('SELECT p.id FROM service_page p JOIN service_site s ON s.id = p.site_id WHERE s.slug = ? AND p.slug_uk = ?', ["depth-{$this->s}", 'goods']);
        $db->executeStatement('UPDATE service_page SET noindex = 1 WHERE id = ?', [$goods]);
        $this->em()->clear();
        self::assertSame('noindex, follow', $this->get('/goods/models/k-134/')->headers->get('X-Robots-Tag'));
        self::assertStringNotContainsString('/goods/', (string) $this->get('/sitemap.xml')->getContent());

        $db->executeStatement('UPDATE service_page SET noindex = 0, active = 0 WHERE id = ?', [$goods]);
        $this->em()->clear();
        self::assertSame(404, $this->get('/goods/models/k-134/')->getStatusCode());

        $db->executeStatement('UPDATE service_page SET active = 1 WHERE id = ?', [$goods]);
        $db->executeStatement('INSERT INTO service_page_hidden_city (service_page_id, service_city_id) SELECT ?, c.id FROM service_city c WHERE c.host = ?', [$goods, $this->host]);
        $this->em()->clear();
        self::assertSame(404, $this->get('/goods/models/k-134/')->getStatusCode());
        self::assertStringNotContainsString('/goods/', (string) $this->get('/sitemap.xml')->getContent());
    }

    public function testReseedKeepsRowsAndMovesSinglePage(): void
    {
        $this->seedTree();
        $before = $this->ids();
        $this->seedTree();
        self::assertSame($before, $this->ids(), 'повторний seed: ті самі рядки на тих самих адресах');

        // слаг у файлі й у БД один — інший parent переносить сторінку, а не створює другу (як і раніше)
        self::assertSame(0, $this->seed("pages:\n  - {slug: k-134, parent: rules, title_en: Model K-134}\n", $out), $out);
        $after = $this->ids();
        self::assertSame($before['goods/models/k-134'], $after['rules/k-134'] ?? null);
        self::assertArrayNotHasKey('goods/models/k-134', $after);

        // слаг AK має кілька сторінок — без точного шляху нічого не переносимо
        self::assertSame(0, $this->seed("pages:\n  - {slug: AK, parent: goods/models, title_en: Third}\n", $out), $out);
        self::assertSame([$before['rules/AK'], $before['goods/dealers/AK']], [$this->ids()['rules/AK'], $this->ids()['goods/dealers/AK']]);
    }

    public function testSeedRefusesFourthLevelAndUnknownParent(): void
    {
        $this->seedTree();
        self::assertNotSame(0, $this->seed("pages:\n  - {slug: deep, parent: goods/models/k-134, title_en: Deep}\n", $out));
        self::assertStringContainsString('goods/models/k-134', $out);
        self::assertNotSame(0, $this->seed("pages:\n  - {slug: deep, parent: goods/none, title_en: Deep}\n", $out));
        self::assertStringContainsString('goods/none', $out);
        self::assertArrayNotHasKey('deep', $this->ids());
    }

    public function testValidatorLimitsDepthAndDuplicates(): void
    {
        $this->seedTree();
        $pages = [];
        foreach ($this->em()->createQuery('SELECT p FROM ' . ServicePage::class . ' p JOIN p.site s WHERE s.slug = :s')->setParameter('s', "depth-{$this->s}")->getResult() as $p) {
            $pages[$p->path('en')] = $p;
        }
        self::assertSame('Goods → Models → Model K-134', (string) $pages['goods/models/k-134'], 'підпис в адмінці сайту без української');
        $validator = static::getContainer()->get(ValidatorInterface::class);
        $new = fn (string $slug, ?ServicePage $parent): ServicePage => (new ServicePage())->setSite($pages['goods']->getSite())->setSlugUk($slug)->setTitleUk('T')->setTitleEn('T')->setParent($parent);
        $errors = static fn (ServicePage $p): array => array_map(static fn ($v): string => $v->getPropertyPath(), iterator_to_array($validator->validate($p)));

        self::assertSame([], $errors($new('TX', $pages['goods/dealers'])));
        self::assertSame([], $errors($new('k-134', $pages['rules'])), 'той самий слаг під іншим батьком');
        self::assertContains('slugUk', $errors($new('k-134', $pages['goods/models'])), 'той самий слаг під тим самим батьком');
        self::assertContains('slugUk', $errors($new('rules', null)), 'той самий слаг у корені');
        self::assertContains('parent', $errors($new('deep', $pages['goods/models/k-134'])), 'четвертий рівень');
        // goods має онуків: під іншою сторінкою вийшло б чотири рівні
        self::assertContains('parent', $errors($pages['goods']->setParent($pages['rules'])));
        // цикл
        self::assertContains('parent', $errors($pages['goods']->setParent($pages['goods/models'])));
    }

    public function testSlugChangeOfRootRedirectsGrandchildren(): void
    {
        $this->seedTree();
        $goods = $this->em()->getRepository(ServicePage::class)->find($this->ids()['goods']);
        $goods->setSlugUk('equipment');
        $this->em()->flush();
        foreach (['/goods/' => '/equipment/', '/goods/models/' => '/equipment/models/', '/goods/models/k-134/' => '/equipment/models/k-134/', '/goods/dealers/AK/' => '/equipment/dealers/AK/'] as $from => $to) {
            $r = $this->get($from);
            self::assertSame(301, $r->getStatusCode(), $from);
            self::assertSame($to, parse_url((string) $r->headers->get('Location'), \PHP_URL_PATH), $from);
        }
    }

    public function testSeedFromJsonlFiles(): void
    {
        $rows = [['slug' => 'goods', 'title_en' => 'Goods'], ['slug' => 'models', 'parent' => 'goods', 'title_en' => 'Models']];
        for ($i = 0; $i < 450; ++$i) {
            $rows[] = ['slug' => 'm-' . $i, 'parent' => 'goods/models', 'title_en' => 'Model ' . $i, 'desc_en' => '<p>Body ' . $i . '</p>'];
        }
        $lines = array_map(static fn (array $r): string => json_encode($r, \JSON_THROW_ON_ERROR), $rows);
        file_put_contents($this->pack . '/content/a.jsonl', implode("\n", \array_slice($lines, 0, 100)) . "\n");
        file_put_contents($this->pack . '/content/b.jsonl.gz', gzencode(implode("\n", \array_slice($lines, 100))));
        $yaml = "pages_files: [a.jsonl, b.jsonl.gz]\n";
        self::assertSame(0, $this->seed($yaml, $out), $out);
        self::assertCount(452, $before = $this->ids());
        self::assertStringContainsString('Body 449', (string) $this->get('/goods/models/m-449/')->getContent());

        self::assertSame(0, $this->seed($yaml, $out), $out);
        self::assertSame($before, $this->ids());

        // зайвий рядок у файлі — зрозуміла помилка з номером рядка
        file_put_contents($this->pack . '/content/a.jsonl', "{\"slug\": \"goods\", \"title_en\": \"Goods\"}\n{oops\n");
        self::assertNotSame(0, $this->seed("pages_files: [a.jsonl]\n", $out));
        self::assertStringContainsString('a.jsonl:2', $out);
        self::assertNotSame(0, $this->seed("pages_files: [../../outside.jsonl]\n", $out));
    }

    /** Одна сторінка не тягне решту: запити й пам'ять не залежать від кількості сторінок */
    public function testPageDoesNotLoadOtherPages(): void
    {
        $this->seedTree();
        $this->em()->clear();
        self::assertSame(200, $this->get('/goods/models/k-134/')->getStatusCode());
        $loaded = $this->em()->getUnitOfWork()->getIdentityMap()[ServicePage::class] ?? [];
        self::assertSame(['goods', 'goods/models', 'goods/models/k-134'], $this->sorted(array_map(static fn (ServicePage $p): string => $p->path('en'), array_values($loaded))));
    }

    private function seedTree(): void
    {
        self::assertSame(0, $this->seed(<<<'YAML'
            pages:
              - {slug: rules, title_en: Rules}
              - {slug: AK, parent: rules, title_en: Alaska rules}
              - {slug: k-134, parent: goods/models, title_en: Model K-134}
              - {slug: models, parent: goods, title_en: Models}
              - {slug: dealers, parent: goods, title_en: Dealers}
              - {slug: AK, parent: goods/dealers, title_en: Alaska dealers}
              - {slug: goods, title_en: Goods}
            YAML, $out), $out);
    }

    /** @return array<string, int> шлях → id */
    private function ids(): array
    {
        $this->em()->clear();
        $out = [];
        foreach ($this->em()->createQuery('SELECT p FROM ' . ServicePage::class . ' p JOIN p.site s WHERE s.slug = :s')->setParameter('s', "depth-{$this->s}")->getResult() as $p) {
            $out[$p->path('en')] = (int) $p->getId();
        }
        ksort($out);

        return $out;
    }

    private function seed(string $pages, ?string &$out = null): int
    {
        file_put_contents($this->pack . '/content/seed.yaml', <<<YAML
            site: {slug: depth-{$this->s}, name: Depth, apex: {$this->host}}
            cities:
              - {slug: main, host: {$this->host}, apex: true, name_nom_uk: Main, name_nom_en: Main}

            YAML . $pages);
        $app = new Application(static::$kernel);
        $app->setAutoExit(false);
        $buffer = new BufferedOutput();
        $code = $app->run(new ArrayInput(['command' => 'app:site:seed', 'file' => $this->pack . '/content/seed.yaml']), $buffer);
        $out = $buffer->fetch();
        $this->em()->clear();

        return $code;
    }

    private function get(string $path): \Symfony\Component\HttpFoundation\Response
    {
        return $this->http('GET', 'https://' . $this->host . $path);
    }

    /** @param list<string> $v @return list<string> */
    private function sorted(array $v): array
    {
        sort($v);

        return $v;
    }

    private function em(): EntityManagerInterface
    {
        return static::getContainer()->get(EntityManagerInterface::class);
    }
}
