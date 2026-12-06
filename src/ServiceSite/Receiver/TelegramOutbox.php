<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite\Receiver;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Повідомлення приймача (app.site_receiver) у Telegram: контролер ставить текст у чергу, відправка — після відповіді
 * відвідувачу (kernel.terminate; під PHP-FPM відповідь уже віддано), як ctx.waitUntil у воркері. Збій Telegram
 * на відповідь не впливає: заявка вже в БД, у лог — без токена.
 *
 * Доступи — ті самі, що в конектора TelegramCrm: TELEGRAM_BOT_TOKEN і TELEGRAM_CHAT_ID у .env.local сайту.
 * Порожній будь-який — вимкнено (заявки однаково пишуться в БД).
 */
final class TelegramOutbox
{
    private const API = 'https://api.telegram.org/bot';

    /** Межа Telegram — 4096 символів на повідомлення */
    private const int TEXT_MAX = 4000;

    /** @var list<string> */
    private array $queue = [];

    public function __construct(
        #[Autowire(service: 'app.site_receiver_http_client')]
        private readonly HttpClientInterface $http,
        private readonly LoggerInterface $logger,
        #[Autowire(env: 'TELEGRAM_BOT_TOKEN')]
        private readonly string $token = '',
        #[Autowire(env: 'TELEGRAM_CHAT_ID')]
        private readonly string $chatId = '',
    ) {
    }

    public function isEnabled(): bool
    {
        return trim($this->token) !== '' && trim($this->chatId) !== '';
    }

    public function queue(string $text): void
    {
        if ($this->isEnabled()) {
            $this->queue[] = mb_substr($text, 0, self::TEXT_MAX);
        }
    }

    /**
     * Відправити одразу, до відповіді відвідувачу: коли Telegram — єдиний канал, що може прийняти заявку. Довгий текст —
     * кількома повідомленнями.
     *
     * @return bool Telegram прийняв текст повністю
     */
    public function send(string $text): bool
    {
        if (!$this->isEnabled()) {
            return false;
        }
        foreach (mb_str_split($text, self::TEXT_MAX) as $part) {
            if (!$this->post($part)) {
                return false;
            }
        }

        return true;
    }

    #[AsEventListener(KernelEvents::TERMINATE)]
    public function flush(): void
    {
        $queue = $this->queue;
        $this->queue = [];
        foreach ($queue as $text) {
            $this->post($text);
        }
    }

    private function post(string $text): bool
    {
        try {
            $response = $this->http->request('POST', self::API . trim($this->token) . '/sendMessage', [
                'json' => ['chat_id' => trim($this->chatId), 'text' => $text, 'disable_web_page_preview' => true],
                'timeout' => 10,
                'max_duration' => 15,
            ]);
            $body = $response->toArray(false);
            if (($body['ok'] ?? false) === true) {
                return true;
            }
            $this->logger->warning('site receiver: Telegram sendMessage HTTP {status} {description}', [
                'status' => $response->getStatusCode(),
                'description' => \is_scalar($body['description'] ?? null) ? (string) $body['description'] : '',
            ]);
        } catch (\Throwable $e) {
            $this->logger->warning('site receiver: Telegram sendMessage: {error}', ['error' => $this->redact($e->getMessage())]);
        }

        return false;
    }

    /** Токен бота — у URL запиту, тож з тексту винятку його прибираємо */
    private function redact(string $text): string
    {
        $token = trim($this->token);
        if ($token !== '') {
            $text = str_replace($token, '<TELEGRAM_BOT_TOKEN>', $text);
        }

        return (string) preg_replace('#/bot\d+:[A-Za-z0-9_-]+#', '/bot<token>', $text);
    }
}
