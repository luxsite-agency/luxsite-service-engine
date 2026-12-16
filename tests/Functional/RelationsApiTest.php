<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\AdminApi\AdminApiTokens;
use App\AdminApi\ApiScope;
use App\Entity\ServiceCity;
use App\Entity\ServiceDistrict;
use App\Entity\ServiceSite;
use App\Entity\User;
use App\Tests\Support\RelationsKernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/** PATCH /api/admin/v1/<сайт>/posts/<id> з `relations: {ключ: [slug_uk…]}` (app.relations): запис, відповідь, помилки 422 */
final class RelationsApiTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return RelationsKernel::class;
    }

    protected function tearDown(): void
    {
        $this->db()->executeStatement("DELETE FROM service_relation WHERE from_type = 'post' AND from_id = ?", [$this->postId]);
        $this->db()->executeStatement("DELETE FROM service_relation WHERE from_type = 'district' AND from_id = ?", [$this->districtId]);
        $this->db()->executeStatement('DELETE FROM service_site WHERE slug = ?', [$this->slug . '-other']);
        parent::tearDown();
    }

    public function testPatchWritesRelationsAndAnswersWithIds(): void
    {
        $token = $this->token();
        $r = $this->patch($token, ['relations' => ['post_items' => ['item-' . $this->s]]]);

        self::assertSame(200, $r->getStatusCode(), mb_substr((string) $r->getContent(), 0, 400));
        $body = json_decode((string) $r->getContent(), true);
        self::assertSame([$this->itemId], $body['relations']['post_items'] ?? null, 'відповідь віддає ід цілей');
        self::assertContains('relations.post_items', $body['changed'] ?? []);
        self::assertSame([$this->itemId], array_map('intval', $this->db()->fetchFirstColumn("SELECT to_id FROM service_relation WHERE from_type = 'post' AND from_id = ? AND rel_key = 'post_items'", [$this->postId])));

        // разом зі звичайними полями; порожній список прибирає зв'язок
        $r = $this->patch($token, ['title_uk' => 'Новий заголовок', 'relations' => ['post_items' => []]]);
        self::assertSame(200, $r->getStatusCode(), mb_substr((string) $r->getContent(), 0, 400));
        self::assertSame([], json_decode((string) $r->getContent(), true)['relations']['post_items'] ?? null);
    }

    public function testPatchAndGetDistrictRelations(): void
    {
        $token = $this->token();
        $path = 'districts/' . $this->districtId;
        $response = $this->patch($token, ['relations' => ['district_items' => ['item-' . $this->s]]], $path);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([$this->itemId], json_decode((string) $response->getContent(), true)['relations']['district_items'] ?? null);

        $request = Request::create('https://' . $this->adminHost . '/api/admin/v1/' . $this->slug . '/' . $path, 'GET', server: [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ]);
        $response = static::$kernel->handle($request);
        static::$kernel->terminate($request, $response);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame([$this->itemId], json_decode((string) $response->getContent(), true)['relations']['district_items'] ?? null);
    }

    public function testPatchRejectsDistrictFromAnotherSite(): void
    {
        $slug = $this->slug . '-other';
        $site = (new ServiceSite())->setSlug($slug)->setName('Інший сайт')->setApexDomain($slug . '.example');
        $city = (new ServiceCity())->setSite($site)->setSlug('main')->setHost($slug . '.example')->setNameNomUk('Інше місто');
        $district = (new ServiceDistrict())->setCity($city)->setSlugUk('foreign')->setNameUk('Чужий район');
        $em = $this->em();
        $em->persist($site);
        $em->persist($city);
        $em->persist($district);
        $em->flush();

        $response = $this->patch($this->token(), ['relations' => ['post_districts' => ['foreign']]]);
        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        self::assertStringContainsString('не знайдено', json_decode((string) $response->getContent(), true)['error'] ?? '');
    }

    public function testPatchRejectsUnknownKeyUnknownSlugAndReverseKey(): void
    {
        $token = $this->token();
        foreach ([
            ['relations' => ['nope' => ['x']], 'не описано'],
            ['relations' => ['post_items' => ['no-such-item']], 'не знайдено'],
            ['relations' => ['item_posts' => ['x']], 'зворотний'],
        ] as $case) {
            $message = array_pop($case);
            $r = $this->patch($token, $case);
            self::assertSame(422, $r->getStatusCode(), $message . ': ' . mb_substr((string) $r->getContent(), 0, 300));
            self::assertStringContainsString($message, (string) (json_decode((string) $r->getContent(), true)['error'] ?? ''));
        }
        self::assertSame(422, $this->patch($token, ['relations' => 'post_items'])->getStatusCode(), 'relations — лише мапа');
    }

    private function token(): string
    {
        $user = $this->em()->getRepository(User::class)->findOneBy(['email' => $this->moderatorEmail]);

        return static::getContainer()->get(AdminApiTokens::class)->issue($user, 'ci relations', [ApiScope::ContentRead, ApiScope::ContentWrite], 1, $user)->plain;
    }

    /** @param array<string, mixed> $body */
    private function patch(string $token, array $body, ?string $path = null): Response
    {
        $kernel = static::$kernel ?? throw new \LogicException('bootKernel() спершу');
        $request = Request::create('https://' . $this->adminHost . '/api/admin/v1/' . $this->slug . '/' . ($path ?? 'posts/' . $this->postId), 'PATCH', [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
            'CONTENT_TYPE' => 'application/json',
        ], (string) json_encode($body));
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        $this->em()->clear();

        return $response;
    }
}
