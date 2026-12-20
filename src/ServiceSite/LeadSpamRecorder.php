<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceCity;
use App\Entity\ServiceLead;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Запис заявки, яку LeadSpamGuard визнав спамом: зберігається зі spam_reason (видно в адмінці «Заявки»), листа нема.
 * Версія для stage/satellites (20.12.2026): порт з main без LeadConsent і окремого ліміту спам-записів — замість нього
 * той самий ліміт з IP, що й у заявок (LeadRateLimit), щоб бот з однієї адреси не забивав таблицю.
 */
final class LeadSpamRecorder
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LeadRateLimit $rateLimit,
        private readonly LeadSpamGuard $guard,
        private readonly LeadAttribution $attribution,
    ) {
    }

    public function record(Request $request, ServiceCity $city, string $reason, string $form, string $pageUrl, string $locale): ?ServiceLead
    {
        $stored = $this->rateLimit->isAccepted($request);
        $this->guard->logBlocked($request, $reason, $form, $stored);
        if (!$stored) {
            return null;
        }

        $post = $request->request;
        $email = mb_substr(self::text($post->get('email')), 0, 190);
        $lead = (new ServiceLead())
            ->setCity($city)
            ->setPhone(mb_substr(self::text($post->get('phone')), 0, 32))
            ->setEmail(self::nullable($email))
            ->setName(self::nullable(mb_substr(self::text($post->get('name')), 0, 128)))
            ->setMessage(self::nullable(mb_substr(self::text($post->get('message')), 0, 3000)))
            ->setService(self::nullable(mb_substr(self::text($post->get('service')), 0, 255)))
            ->setContext(self::nullable(mb_substr(self::text($post->get('context')), 0, 255)))
            ->setPageUrl(mb_substr($pageUrl, 0, 512))
            ->setLocale($locale)
            ->setSpamReason(mb_substr($reason, 0, 120));
        $this->attribution->apply($request, $lead);
        $this->em->persist($lead);
        $this->em->flush();

        return $lead;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? trim((string) $value) : '';
    }

    private static function nullable(string $value): ?string
    {
        return $value === '' ? null : $value;
    }
}
