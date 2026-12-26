<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use App\Entity\ServiceLead;
use App\ServiceSite\Crm\LeadCrmConnector;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Що відбувається зі збереженою заявкою далі: лист менеджерам міста (LeadNotifier) і CRM сайту (LeadCrmConnector,
 * best effort — помилку конектор пише в заявку, добере app:crm:sync). Один шлях для /lead, /calculator/lead і дії
 * «Не спам» в адмінці, щоб повернута з спаму заявка йшла так само, як звичайна. Спам (spam_reason) сюди не потрапляє.
 *
 * Форми сайту кличуть dispatchAfterResponse(): поштовий сервер відповідає і 15 с, а заявка вже в БД, тож людина бачить
 * подяку одразу, а лист і CRM ідуть після відповіді (kernel.terminate; під PHP-FPM з'єднання вже закрите), як TelegramOutbox.
 */
final class LeadDispatcher
{
    /** @var list<array{ServiceLead, string, string}> */
    private array $queue = [];

    public function __construct(
        private readonly LeadNotifier $notifier,
        private readonly LeadCrmConnector $crm,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** Те саме, що dispatch(), але після відповіді відвідувачу; заявка має бути вже збережена (flush). */
    public function dispatchAfterResponse(ServiceLead $lead, string $subjectPrefix, string $host): void
    {
        $this->queue[] = [$lead, $subjectPrefix, $host];
    }

    #[AsEventListener(KernelEvents::TERMINATE)]
    public function flush(): void
    {
        $queue = $this->queue;
        $this->queue = [];
        foreach ($queue as [$lead, $subjectPrefix, $host]) {
            try {
                $this->dispatch($lead, $subjectPrefix, $host);
            } catch (\Throwable $e) {
                // відповідь уже віддано: збій однієї заявки не має зупинити решту, сама вона лишається в адмінці
                $this->logger->error('Заявка після відповіді: ' . $e->getMessage(), ['lead_id' => $lead->getId()]);
            }
        }
    }

    /**
     * @param string $subjectPrefix «Заявка» або «Заявка з калькулятора»
     * @param string $host          хост сайту для адреси відправника, коли в бренду нема апекс-домену
     *
     * @return bool заявка пішла в CRM (crm_external_id заповнено)
     */
    public function dispatch(ServiceLead $lead, string $subjectPrefix, string $host): bool
    {
        if ($lead->isSpam()) {
            return false;
        }
        $this->notifier->notify($lead, $subjectPrefix, $host);

        return $this->crm->push($lead);
    }
}
