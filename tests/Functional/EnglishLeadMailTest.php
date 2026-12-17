<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\EnglishLeadMailKernel;
use Symfony\Component\Mime\Email;

final class EnglishLeadMailTest extends SeoTestCase
{
    protected static function getKernelClass(): string
    {
        return EnglishLeadMailKernel::class;
    }

    public function testLeadMailUsesPackLocale(): void
    {
        $this->db()->executeStatement('UPDATE service_city SET name_nom_en = ? WHERE id = ?', ['New York', $this->apexCityId]);
        $this->db()->executeStatement('UPDATE service_city SET lead_emails = ? WHERE id = ?', ['sales@example.test', $this->apexCityId]);
        $page = (string) $this->http('GET', 'https://' . $this->apex . '/contacts/')->getContent();
        self::assertSame(1, preg_match('/name="_token" value="([^"]+)"/', $page, $m));
        $response = $this->http('POST', 'https://' . $this->apex . '/lead', [
            '_token' => html_entity_decode($m[1]),
            'phone' => '+380 67 123 45 67',
            'name' => 'Ann',
            'message' => 'Test request',
        ], ['HTTP_REFERER' => 'https://' . $this->apex . '/contacts/']);
        self::assertSame('/thank-you/?src=form', $response->headers->get('Location'));

        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);
        self::assertStringStartsWith('New request from ' . $this->apex . ': ', $mail->getSubject());
        self::assertStringEndsWith(' (New York)', $mail->getSubject());
        foreach (['Phone: ', 'Name: Ann', "Message:\nTest request", 'Source: direct visit', 'Page: https://' . $this->apex . '/contacts/', 'City: New York'] as $line) {
            self::assertEmailTextBodyContains($mail, $line);
        }
        self::assertDoesNotMatchRegularExpression('/^[^:\r\n]*\p{Cyrillic}[^:\r\n]*:/mu', (string) $mail->getTextBody());
    }
}
