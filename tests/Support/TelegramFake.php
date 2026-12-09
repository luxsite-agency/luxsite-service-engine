<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Фейковий Telegram Bot API для приймача заявок і візитів (app.site_receiver_http_client у when@test): тести не ходять
 * в інтернет, а бачать кожне повідомлення (адреса запиту, chat_id, текст).
 */
final class TelegramFake
{
    /** @var list<array{url: string, json: array<string, mixed>}> */
    public array $sent = [];

    /** Telegram відмовляє: 403, ok: false */
    public bool $fail = false;

    /** @param array<string, mixed> $options */
    public function __invoke(string $method, string $url, array $options): MockResponse
    {
        $this->sent[] = ['url' => $url, 'json' => json_decode((string) ($options['body'] ?? ''), true) ?: []];

        if ($this->fail) {
            return new MockResponse((string) json_encode(['ok' => false, 'description' => 'Forbidden: bot was blocked']), ['http_code' => 403]);
        }

        return new MockResponse((string) json_encode(['ok' => true, 'result' => ['message_id' => \count($this->sent)]]));
    }

    /** @return list<string> */
    public function texts(): array
    {
        return array_map(static fn (array $m): string => (string) ($m['json']['text'] ?? ''), $this->sent);
    }
}
