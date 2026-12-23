<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Controller\Admin\ServicePriceCrudController;
use App\Controller\Admin\UserCrudController;
use App\Entity\ServiceApplication;
use App\Entity\ServiceCalcFactor;
use App\Entity\ServiceCalcType;
use App\Entity\ServiceCalcTypeCity;
use App\Entity\ServiceCategory;
use App\Entity\ServiceCategoryCity;
use App\Entity\ServiceItem;
use App\Entity\ServiceItemCity;
use App\Entity\ServiceLead;
use App\Entity\ServicePage;
use App\Entity\ServicePrice;
use App\Entity\ServiceRedirect;
use App\Entity\ServiceReview;
use App\Entity\ServiceTeamMember;
use App\Entity\ServiceWork;
use App\Entity\User;
use App\Tests\Support\ApplicationsKernel;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;

/**
 * Адмінка очима менеджера, усі розділи меню: список → перемикач у списку → форма → збереження → пошук і фільтр.
 * Страж оновлень EasyAdmin (23.12.2026, 5.10.2 → 5.11.2): 5.11.2 приймає перемикач зі списку лише для поля, яке є у формі
 * редагування (інакше 400), а пошук, сортування й фільтри — без полів, закритих від користувача через setPermission().
 */
final class AdminCrudTest extends SeoTestCase
{
    /** Перемикачі у списках: розділ → поля. Новий BooleanField у списку дописувати сюди (тест порівнює повний перелік). */
    private const SWITCHES = [
        'service-application' => ['processed'],
        'service-calc-factor' => ['active', 'isDefault'],
        'service-calc-type' => ['active'],
        'service-category' => ['active', 'landing'],
        'service-city' => ['active', 'isApex', 'noindex'],
        'service-district' => ['active', 'isPrimary'],
        'service-item' => ['active'],
        'service-lead' => ['processed'],
        'service-page' => ['active', 'inFooter', 'noindex'],
        'service-post' => ['active'],
        'service-price' => ['active', 'inCalculator'],
        'service-review' => ['active'],
        'service-site' => ['active'],
        'service-team-member' => ['active'],
        'service-work' => ['active'],
        'user' => ['active'],
    ];

    /** Форми, які відкриваються зі списку: розділ → сторінки. Зникла чи нова дія — падіння тесту. */
    private const ACTIONS = [
        'service-application' => ['detail', 'edit'],
        'service-calc-factor' => ['new', 'edit'],
        'service-calc-type' => ['new', 'edit'],
        'service-calc-type-city' => ['new', 'edit'],
        'service-category' => ['new', 'edit'],
        'service-category-city' => ['new', 'edit'],
        'service-city' => ['new', 'edit'],
        'service-district' => ['new', 'edit'],
        'service-item' => ['new', 'edit'],
        'service-item-city' => ['new', 'edit'],
        'service-lead' => ['detail', 'edit'],
        'service-page' => ['new', 'edit'],
        'service-post' => ['new', 'edit'],
        'service-price' => ['new', 'edit'],
        'service-redirect' => ['new', 'edit'],
        'service-review' => ['new', 'edit'],
        'service-site' => ['new', 'edit'],
        'service-team-member' => ['new', 'edit'],
        'service-work' => ['new', 'edit'],
        'site-setting' => ['edit'],
        'user' => ['new', 'edit'],
    ];

    /** @var list<string> файли, які створив тест */
    private array $files = [];

    protected static function getKernelClass(): string
    {
        return ApplicationsKernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $em = $this->em();
        $site = $this->site();
        $city = $this->city($this->branchCityId);
        $item = $em->find(ServiceItem::class, $this->itemId);
        $page = (new ServicePage())->setSite($site)->setSlugUk('page-' . $this->s)->setTitleUk('Сторінка ' . $this->s);
        $type = (new ServiceCalcType())->setSite($site)->setNameUk('Тип ' . $this->s);
        foreach ([
            (new ServiceApplication())->setCity($city)->setForm('translator')->setName('Анкета ' . $this->s)->setPhone('+380671112233'),
            (new ServiceCalcFactor())->setSite($site)->setNameUk('Чинник ' . $this->s),
            $type,
            (new ServiceCalcTypeCity())->setType($type)->setCity($city)->setPricePerSqm('75'),
            (new ServiceCategoryCity())->setCategory($em->find(ServiceCategory::class, $this->categoryId))->setCity($city)->setTitleUk('Категорія міста ' . $this->s),
            (new ServiceItemCity())->setItem($item)->setCity($city)->setTitleUk('Послуга міста ' . $this->s),
            (new ServiceLead())->setCity($city)->setPhone('+380501234567')->setName('Заявка ' . $this->s),
            (new ServiceLead())->setCity($city)->setPhone('+380501234568')->setName('Друга ' . $this->s),
            $page,
            (new ServicePage())->setSite($site)->setParent($page)->setSlugUk('sub-' . $this->s)->setTitleUk('Дочірня ' . $this->s),
            (new ServicePrice())->setItem($item)->setCity($city)->setNameUk('Ціна ' . $this->s),
            (new ServiceRedirect())->setSite($site)->setSource('/stara-' . $this->s . '/')->setTarget('/services/'),
            (new ServiceReview())->setCity($city)->setAuthorUk('Автор ' . $this->s)->setTextUk('Відгук'),
            (new ServiceTeamMember())->setCity($city)->setNameUk('Людина ' . $this->s),
            (new ServiceWork())->setCity($city)->setItem($item)->setTitleUk('Робота ' . $this->s)->setCaptionUk('Уточнення ' . $this->s),
        ] as $entity) {
            $em->persist($entity);
        }
        $em->flush();
        $em->clear();
    }

    protected function tearDown(): void
    {
        array_map(static fn (string $f): bool => is_file($f) && unlink($f), $this->files);
        parent::tearDown();
    }

    public function testEverySwitchInListsIsSavedToDatabase(): void
    {
        $this->login($this->adminHost, $this->adminEmail, $this->password);
        $found = [];
        foreach ($this->sections() as $section) {
            // найновіший запис — запис фікстури (у списку користувачів — модератор, не той, хто увійшов)
            $list = $this->http('GET', $this->admin($section, ['sort' => ['id' => 'DESC']]));
            self::assertSame(200, $list->getStatusCode(), $section . ': список відкривається');
            foreach ($this->switches((string) $list->getContent()) as $field => $url) {
                $found[$section][] = $field;
                self::assertSame(1, preg_match('~/admin/' . $section . '/(\d+)/edit\?~', $url, $m), $url);
                $before = $this->flag($section, $field, (int) $m[1]);
                foreach ([!$before, $before] as $value) {
                    $response = $this->http('PATCH', $url . '&newValue=' . ($value ? 'true' : 'false'), [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);
                    self::assertSame(200, $response->getStatusCode(), sprintf('%s.%s: перемикач у списку прийнято', $section, $field));
                    self::assertSame($value, $this->flag($section, $field, (int) $m[1]), sprintf('%s.%s: значення в БД змінилось', $section, $field));
                }
            }
            if (isset($found[$section])) {
                sort($found[$section]);
            }
        }
        ksort($found);
        self::assertSame(self::SWITCHES, $found, 'перелік перемикачів у списках');
    }

    public function testSwitchWithForeignTokenIsRejectedAndValueStays(): void
    {
        $this->login($this->adminHost, $this->adminEmail, $this->password);
        $switches = $this->switches((string) $this->http('GET', $this->admin('service-page', ['sort' => ['id' => 'DESC']]))->getContent());
        self::assertSame(1, preg_match('~/(\d+)/edit\?~', $switches['active'], $m));
        // токен перемикача «active» не підходить для іншого поля
        $url = str_replace('fieldName=active', 'fieldName=noindex', $switches['active'], $count);
        self::assertSame(1, $count, $switches['active']);

        $response = $this->http('PATCH', $url . '&newValue=true', [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        // InvalidCsrfTokenException — помилка автентифікації, тому Symfony веде на вхід
        self::assertSame([302, '/login'], [$response->getStatusCode(), parse_url((string) $response->headers->get('Location'), \PHP_URL_PATH)], 'токен відхилено');
        self::assertFalse($this->flag('service-page', 'noindex', (int) $m[1]), 'значення не змінилось');
        // та сама сесія зі своїм токеном поля працює: відхилено саме токен, а не вхід
        self::assertSame(200, $this->http('PATCH', $switches['noindex'] . '&newValue=true', [], ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'])->getStatusCode());
        self::assertTrue($this->flag('service-page', 'noindex', (int) $m[1]));
    }

    public function testEverySectionOpensFormsSearchesAndSavesUnchangedRecord(): void
    {
        $this->login($this->adminHost, $this->adminEmail, $this->password);
        $actions = [];
        foreach ($this->sections() as $section) {
            $html = (string) $this->http('GET', $this->admin($section, ['sort' => ['id' => 'DESC']]))->getContent();
            self::assertSame(200, $this->http('GET', $this->admin($section, ['query' => 'немає-такого-' . $this->s]))->getStatusCode(), $section . ': пошук');
            foreach (['new', 'detail', 'edit'] as $page) {
                $url = $this->actionUrl($html, $page);
                if (null === $url) {
                    continue; // дію в розділі вимкнено: звіряється з ACTIONS нижче
                }
                $actions[$section][] = $page;
                $response = $this->http('GET', $url);
                self::assertSame(200, $response->getStatusCode(), $section . ': ' . $page);
                if ('edit' !== $page) {
                    continue;
                }
                [$name, $params] = $this->submit((string) $response->getContent());
                $result = $this->http('POST', $url, $params);
                self::assertTrue($result->isRedirect(), $section . ': запис зберігається без змін, форма ' . $name . ' → ' . $result->getStatusCode());
                // відхилене збереження теж редіректить, але назад у форму
                self::assertSame('/admin/' . $section, parse_url((string) $result->headers->get('Location'), \PHP_URL_PATH), $section . ': після збереження — список');
            }
        }
        ksort($actions);
        self::assertSame(self::ACTIONS, $actions, 'дії в розділах');
    }

    public function testSearchSortAndCityFilterReturnTheRecord(): void
    {
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $lead = 'Заявка ' . $this->s;

        self::assertStringContainsString($lead, $this->table('service-lead', ['query' => $lead]), 'пошук за імʼям');
        self::assertStringContainsString($lead, $this->table('service-lead', ['query' => '380501234567', 'sort' => ['id' => 'DESC']]), 'пошук за телефоном');
        self::assertStringNotContainsString($lead, $this->table('service-lead', ['query' => 'інша-' . $this->s]));
        foreach (['ASC' => [$lead, 'Друга ' . $this->s], 'DESC' => ['Друга ' . $this->s, $lead]] as $direction => $order) {
            preg_match_all('~(?:Заявка|Друга) ' . $this->s . '~u', $this->table('service-lead', ['query' => $this->s, 'sort' => ['id' => $direction]]), $m);
            self::assertSame($order, array_values(array_unique($m[0])), 'порядок рядків: ' . $direction);
        }
        // поле, якого в списку нема, але воно в setSearchFields()
        self::assertStringContainsString('Робота ' . $this->s, $this->table('service-work', ['query' => 'Уточнення ' . $this->s]), 'пошук за уточненням роботи');

        $filter = static fn (int $city): array => ['filters' => ['city' => ['comparison' => '=', 'value' => (string) $city]]];
        self::assertStringContainsString($lead, $this->table('service-lead', $filter($this->branchCityId)), 'фільтр за містом заявки');
        self::assertStringNotContainsString($lead, $this->table('service-lead', $filter($this->apexCityId)), 'фільтр за іншим містом');
    }

    public function testNewPriceIsCreatedWithAssociationsChosenInForm(): void
    {
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $url = $this->admin('service-price/new');
        $html = (string) $this->http('GET', $url)->getContent();
        self::assertStringContainsString('<option value="' . $this->itemId . '"', $html, 'послуги є в списку вибору');
        self::assertStringContainsString('<option value="' . $this->branchCityId . '"', $html, 'міста є в списку вибору');

        [$name, $params] = $this->submit($html, 'newForm');
        $params[$name] = array_replace($params[$name], ['item' => (string) $this->itemId, 'city' => (string) $this->branchCityId, 'nameUk' => 'Нова позиція ' . $this->s, 'price' => '1250']);
        $response = $this->http('POST', $url, $params);

        self::assertTrue($response->isRedirect(), (string) $response->getStatusCode());
        $row = $this->db()->fetchAssociative('SELECT item_id, city_id, price FROM service_price WHERE name_uk = ?', ['Нова позиція ' . $this->s]);
        self::assertSame([$this->itemId, $this->branchCityId, '1250.00'], [(int) $row['item_id'], (int) $row['city_id'], (string) $row['price']]);
    }

    public function testRecordIsDeletedFromListOnlyWithItsToken(): void
    {
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $id = (int) $this->db()->fetchOne('SELECT id FROM service_price WHERE name_uk = ?', ['Ціна ' . $this->s]);
        $html = (string) $this->http('GET', $this->admin('service-price', ['query' => 'Ціна ' . $this->s]))->getContent();
        self::assertStringContainsString('/admin/service-price/' . $id . '/delete', $html, 'кнопка видалення в рядку');
        self::assertSame(1, preg_match('~name="token" value="([^"]+)"~', $html, $m), 'форма видалення');
        $exists = fn (): bool => false !== $this->db()->fetchOne('SELECT id FROM service_price WHERE id = ?', [$id]);

        $this->http('POST', $this->admin('service-price/' . $id . '/delete'), ['token' => 'не-той']);
        self::assertTrue($exists(), 'з чужим токеном запис лишається');

        $this->http('POST', $this->admin('service-price/' . $id . '/delete'), ['token' => $m[1]]);
        self::assertFalse($exists(), 'запис видалено');
    }

    public function testAutocompleteFindsRecordAndIsClosedForSectionWithoutAccess(): void
    {
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);

        $response = $this->autocomplete('service-item', ServicePriceCrudController::class, 'new', 'item', 'Послуга');
        self::assertSame(200, $response->getStatusCode());
        $ids = array_column(json_decode((string) $response->getContent(), true, 512, \JSON_THROW_ON_ERROR)['results'], 'entityId');
        self::assertContains((string) $this->itemId, array_map(strval(...), $ids), 'послугу фікстури знайдено');

        // «Користувачі» — лише для адміна: модератор не дістає список через автодоповнення
        foreach (['index', 'new', 'edit'] as $page) {
            $users = $this->autocomplete('user', UserCrudController::class, $page, 'email', $this->slug);
            self::assertSame(403, $users->getStatusCode(), $page);
        }
    }

    public function testImageUploadedInFormIsStoredWithSafeNameAndShownInList(): void
    {
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $url = $this->admin('service-category/' . $this->categoryId . '/edit');
        [$name, $params] = $this->submit((string) $this->http('GET', $url)->getContent());

        $response = $this->http('POST', $url, $params, [], [$name => ['imageFile' => ['file' => $this->upload($this->png(), 'photo.php.png')]]]);

        self::assertTrue($response->isRedirect(), 'картинку прийнято: ' . $response->getStatusCode());
        $stored = (string) $this->db()->fetchOne('SELECT image_name FROM service_category WHERE id = ?', [$this->categoryId]);
        self::assertMatchesRegularExpression('/^photo-php-[a-z0-9]+\.png$/', $stored, 'імʼя без другого розширення');
        $path = static::getContainer()->getParameter('kernel.project_dir') . '/public/media/service_category/' . $stored;
        $this->files[] = $path;
        self::assertFileExists($path);
        self::assertStringContainsString('/media/service_category/' . $stored, $this->table('service-category', ['sort' => ['id' => 'DESC']]), 'превʼю в списку');
    }

    public function testScriptInsteadOfImageIsRejectedAndNothingIsStored(): void
    {
        $this->login($this->adminHost, $this->moderatorEmail, $this->password);
        $url = $this->admin('service-category/' . $this->categoryId . '/edit');
        [$name, $params] = $this->submit((string) $this->http('GET', $url)->getContent());

        $response = $this->http('POST', $url, $params, [], [$name => ['imageFile' => ['file' => $this->upload('<?php echo 1;', 'shell.php')]]]);

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Дозволено лише JPG/PNG/WebP.', (string) $response->getContent());
        self::assertNull($this->db()->fetchOne('SELECT image_name FROM service_category WHERE id = ?', [$this->categoryId]) ?: null, 'картинки в записі нема');
    }

    private function autocomplete(string $section, string $controller, string $page, string $property, string $query): Response
    {
        return $this->http('GET', $this->admin($section . '/autocomplete', [
            'query' => $query,
            'page' => '1',
            AssociationField::PARAM_AUTOCOMPLETE_CONTEXT => ['crudControllerFqcn' => $controller, 'originatingPage' => $page, 'propertyName' => $property],
        ]));
    }

    /** Розділи з меню адмінки. @return list<string> */
    private function sections(): array
    {
        $html = (string) $this->http('GET', $this->admin(''))->getContent();
        preg_match_all('~href="(?:https?://[^/"]+)?/admin/([a-z-]+)"~', $html, $m);
        // «Сторінки» є в меню лише з app.pages у паку, а розділ працює завжди
        $sections = array_values(array_unique([...$m[1], 'service-page']));
        self::assertGreaterThan(15, \count($sections), 'меню адмінки: ' . implode(', ', $sections));

        return $sections;
    }

    /** @param array<string, mixed> $query */
    private function admin(string $path, array $query = []): string
    {
        return 'https://' . $this->adminHost . '/admin' . ('' === $path ? '' : '/' . $path) . ([] === $query ? '' : '?' . http_build_query($query));
    }

    /** @param array<string, mixed> $query */
    private function table(string $section, array $query): string
    {
        $response = $this->http('GET', $this->admin($section, $query));
        self::assertSame(200, $response->getStatusCode(), $section);
        self::assertSame(1, preg_match('~<table\b.*?</table>~s', (string) $response->getContent(), $m), $section . ': таблиця списку');

        return html_entity_decode($m[0]);
    }

    /** Кнопка дії. Просто адреса не підходить: вона є і в перемикачах, і в посиланнях на повʼязаний запис. */
    private function actionUrl(string $html, string $action): ?string
    {
        if (1 !== preg_match('~<a\b[^>]*\bdata-action-name="' . $action . '"[^>]*>~', $html, $tag) || 1 !== preg_match('~\bhref="([^"]+)"~', $tag[0], $m)) {
            return null;
        }
        $url = html_entity_decode($m[1]);

        return str_starts_with($url, 'http') ? $url : 'https://' . $this->adminHost . $url;
    }

    /** Перемикачі першого рядка списку: поле → адреса запиту. @return array<string, string> */
    private function switches(string $html): array
    {
        preg_match_all('~data-toggle-url="([^"]+)"~', $html, $m);
        $out = [];
        foreach (array_map(html_entity_decode(...), $m[1]) as $url) {
            parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
            $url = str_starts_with($url, 'http') ? $url : 'https://' . $this->adminHost . $url;
            $out[(string) $query['fieldName']] ??= $url;
        }

        return $out;
    }

    private function flag(string $section, string $field, int $id): bool
    {
        $class = 'user' === $section ? User::class : 'App\\Entity\\' . str_replace('-', '', ucwords($section, '-'));
        $meta = $this->em()->getClassMetadata($class);
        $value = $this->db()->fetchOne(sprintf('SELECT %s FROM %s WHERE id = ?', $meta->getColumnName($field), $this->db()->quoteSingleIdentifier($meta->getTableName())), [$id]);
        self::assertNotFalse($value, sprintf('%s #%d', $section, $id));

        return (bool) $value;
    }

    /**
     * Дані форми так, як їх надіслав би браузер: увімкнені поля, обрані варіанти, без файлів.
     *
     * @return array{string, array<string, mixed>} імʼя форми, параметри POST
     */
    private function submit(string $html, string $button = 'editForm'): array
    {
        $doc = new \DOMDocument();
        @$doc->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new \DOMXPath($doc);
        $form = $xpath->query('//form[@name]')->item(0);
        \assert($form instanceof \DOMElement);
        $pairs = [];
        foreach ($xpath->query('.//input[@name] | .//textarea[@name] | .//select[@name]', $form) ?: [] as $node) {
            \assert($node instanceof \DOMElement);
            $type = strtolower($node->getAttribute('type'));
            if ($node->hasAttribute('disabled') || \in_array($type, ['file', 'submit', 'button'], true)
                || (\in_array($type, ['checkbox', 'radio'], true) && !$node->hasAttribute('checked'))) {
                continue;
            }
            if ('select' === $node->nodeName) {
                foreach ($xpath->query('.//option[@selected]', $node) ?: [] as $option) {
                    \assert($option instanceof \DOMElement);
                    $pairs[] = [$node->getAttribute('name'), $option->getAttribute('value')];
                }
                continue;
            }
            $value = 'textarea' === $node->nodeName ? (string) preg_replace('/\r?\n/', "\r\n", $node->textContent) : ($node->hasAttribute('value') || 'checkbox' !== $type ? $node->getAttribute('value') : 'on');
            $pairs[] = [$node->getAttribute('name'), $value];
        }
        parse_str(implode('&', array_map(static fn (array $p): string => rawurlencode($p[0]) . '=' . rawurlencode($p[1]), $pairs)), $params);
        $params['ea'][$button]['btn'] = 'saveAndReturn';

        return [$form->getAttribute('name'), $params];
    }

    private function upload(string $content, string $name): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'ci-crud-');
        file_put_contents($path, $content);
        $this->files[] = $path;

        return new UploadedFile($path, $name, null, null, true);
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(32, 16);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }
}
