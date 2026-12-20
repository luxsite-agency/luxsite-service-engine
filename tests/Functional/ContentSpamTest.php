<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\ServiceAuthor;
use App\Entity\ServiceCity;
use App\Entity\ServiceLead;
use App\Entity\ServicePost;
use App\Entity\ServicePostCategory;
use App\Entity\ServiceSite;
use App\Tests\Support\LeadSpamKernel;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Захист форми зв'язку контентного сайту (app.lead_spam на stage/satellites, 20.12.2026): без мітки _ft, надто швидко,
 * стоп-слово — спам зі spam_reason без конверсії; людина з міткою 20 с тому проходить як раніше.
 */
final class ContentSpamTest extends HttpKernelTestCase
{
    private string $host;
    private string $servicesHost;
    /** @var list<int> */
    private array $siteIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $em = $this->em();
        $slug = 'ci-content-' . bin2hex(random_bytes(3));
        $this->host = $slug . '.example';
        $this->servicesHost = 'svc-' . $this->host;

        $site = (new ServiceSite())->setSlug($slug)->setName('CI Journal')->setApexDomain($this->host)->setMode(ServiceSite::MODE_CONTENT)
            ->setAboutUk('<p>Про журнал.</p>');
        $em->persist($site);
        $em->persist((new ServiceCity())->setSite($site)->setHost($this->host)->setSlug('main')->setIsApex(true)->setNameNomUk('Київ')
            ->setPhone('+380 44 000 00 00')->setEmail('public@example.com')->setLeadEmails('inbox@example.com')->setIntroTitleUk('Журнал про ремонт'));
        $cat = (new ServicePostCategory())->setSite($site)->setSlugUk('poradi')->setTitleUk('Поради');
        $author = (new ServiceAuthor())->setSite($site)->setSlug('redakcia')->setName('Редакція CI')->setRoleUk('Редактор');
        $em->persist($cat);
        $em->persist($author);
        $em->persist((new ServicePost())->setSite($site)->setSlugUk('persha')->setTitleUk('Перша стаття')->setLeadUk('Лід')
            ->setDescUk('<p>Текст</p>')->setCategory($cat)->setAuthor($author)->setPublishedAt(new \DateTimeImmutable('-1 day')));

        $svc = (new ServiceSite())->setSlug('svc-' . $slug)->setName('CI Services')->setApexDomain($this->servicesHost);
        $em->persist($svc);
        $em->persist((new ServiceCity())->setSite($svc)->setHost($this->servicesHost)->setSlug('main')->setIsApex(true)->setNameNomUk('Київ'));
        $em->flush();
        $this->siteIds = [(int) $site->getId(), (int) $svc->getId()];
        $em->clear();
    }

    protected function tearDown(): void
    {
        $em = $this->em();
        $em->clear();
        $conn = $em->getConnection();
        foreach ($this->siteIds as $id) {
            // заявки міст сайту (FK без CASCADE), далі сайт — міста, статті, рубрики, автори йдуть ON DELETE CASCADE
            $conn->executeStatement('DELETE l FROM service_lead l JOIN service_city c ON c.id = l.city_id WHERE c.site_id = ?', [$id]);
            $conn->executeStatement('DELETE FROM service_site WHERE id = ?', [$id]);
        }
        $em->flush();
        parent::tearDown();
    }

    protected static function getKernelClass(): string
    {
        return LeadSpamKernel::class;
    }

    /** @return array{0: string, 1: string} CSRF-токен і мітка часу _ft зі сторінки «Контакти» */
    private function form(): array
    {
        $page = (string) $this->http('GET', 'https://' . $this->host . '/contacts/')->getContent();
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $page, $t), 'форма з CSRF');
        self::assertSame(1, preg_match('/name="_ft" value="([^"]+)"/', $page, $f), 'форма з міткою часу _ft');

        return [html_entity_decode($t[1]), html_entity_decode($f[1])];
    }

    /** @param array<string, string> $post */
    private function post(array $post): \Symfony\Component\HttpFoundation\Response
    {
        $base = 'https://' . $this->host;

        return $this->http('POST', $base . '/lead', $post, ['HTTP_REFERER' => $base . '/contacts/', 'REMOTE_ADDR' => sprintf('198.51.100.%d', random_int(1, 254))]);
    }

    private function lastLead(): ?ServiceLead
    {
        $em = $this->em();
        $em->clear();
        $city = $em->getRepository(ServiceCity::class)->findOneBy(['host' => $this->host]);

        return $em->getRepository(ServiceLead::class)->findOneBy(['city' => $city], ['id' => 'DESC']);
    }

    /** Бот без мітки _ft: подяка src=ok (без конверсії), запис зі spam_reason time-missing. */
    public function testPostWithoutTimeTokenIsStoredAsSpam(): void
    {
        [$token] = $this->form();
        $r = $this->post(['_token' => $token, 'email' => 'bot@example.com', 'message' => 'Price?']);
        self::assertStringContainsString('src=ok', (string) $r->headers->get('Location'));
        self::assertSame('time-missing', $this->lastLead()?->getSpamReason());
        $thanks = (string) $this->http('GET', 'https://' . $this->host . '/thank-you/?src=ok')->getContent();
        self::assertStringNotContainsString('generate_lead', $thanks, 'спам без події конверсії');
    }

    /** Відправка одразу після показу форми: назад на форму («спробуйте ще раз»), запис too-fast. */
    public function testInstantSubmitGoesBackToForm(): void
    {
        [$token, $ft] = $this->form();
        $r = $this->post(['_token' => $token, '_ft' => $ft, 'email' => 'fast@example.com', 'message' => 'Hi']);
        self::assertStringContainsString('/contacts/', (string) $r->headers->get('Location'));
        self::assertStringStartsWith('too-fast', (string) $this->lastLead()?->getSpamReason());
    }

    /** Стоп-слово з app.lead_spam.block_words: подяка src=ok, запис words:message. */
    public function testBlockWordIsSpam(): void
    {
        [$token] = $this->form();
        $ft = self::getContainer()->get(\App\ServiceSite\LeadSpamGuard::class)->formToken(time() - 20);
        $r = $this->post(['_token' => $token, '_ft' => $ft, 'email' => 'seo@example.com', 'message' => 'I just filled in your contact form']);
        self::assertStringContainsString('src=ok', (string) $r->headers->get('Location'));
        self::assertSame('words:message', $this->lastLead()?->getSpamReason());
    }

    /** Людина: мітка 20 с тому, звичайний текст — подяка src=contact, заявка без spam_reason. */
    public function testHumanMessagePasses(): void
    {
        [$token] = $this->form();
        $ft = self::getContainer()->get(\App\ServiceSite\LeadSpamGuard::class)->formToken(time() - 20);
        $r = $this->post(['_token' => $token, '_ft' => $ft, 'name' => 'Ім’я', 'email' => 'reader@example.com', 'message' => 'Питання про статтю']);
        self::assertStringContainsString('src=contact', (string) $r->headers->get('Location'));
        $lead = $this->lastLead();
        self::assertSame('reader@example.com', $lead?->getEmail());
        self::assertNull($lead?->getSpamReason());
    }

    /** Спам-запис не робить дублем наступну справжню відправку з тією ж адресою (codex P1, 20.12.2026). */
    public function testRetryAfterTooFastIsNotDuplicate(): void
    {
        [$token, $ft] = $this->form();
        $this->post(['_token' => $token, '_ft' => $ft, 'email' => 'same@example.com', 'message' => 'Питання']);
        self::assertStringStartsWith('too-fast', (string) $this->lastLead()?->getSpamReason());
        $ft = self::getContainer()->get(\App\ServiceSite\LeadSpamGuard::class)->formToken(time() - 20);
        $r = $this->post(['_token' => $token, '_ft' => $ft, 'email' => 'same@example.com', 'message' => 'Питання']);
        self::assertStringContainsString('src=contact', (string) $r->headers->get('Location'), 'не dup');
        self::assertNull($this->lastLead()?->getSpamReason());
    }

    private function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = self::getContainer()->get(EntityManagerInterface::class);

        return $em;
    }
}
