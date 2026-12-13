<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Services;

use App\Entity\ServiceLead;
use App\ServiceSite\LeadAttribution;
use App\ServiceSite\LeadConsent;
use App\ServiceSite\LeadNotifier;
use App\ServiceSite\LeadRateLimit;
use App\ServiceSite\LeadSpamGuard;
use App\ServiceSite\Receiver\SiteReceiverMessages;
use App\ServiceSite\Receiver\TelegramOutbox;
use App\ServiceSite\ServiceCityAware;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Приймач форм і подій сайту, що переїхав з воркера зі своєю розміткою форм (app.site_receiver у паку; типово вимкнено — 404).
 *
 * POST /__lead — форма (`<form action="/__lead">`): Origin/Referer лише свого домену (інакше 403), ліміт на IP (429),
 *   honeypot `_honey`; поля без `_` → ServiceLead і повідомлення в Telegram; 303 на `_next` свого домену
 *   (інакше — default_next), а коли заявку не прийняв жоден канал — 503 з телефоном сайту. CSRF-токена нема: розмітку форм пак переносить як є, захист — Origin і ліміт.
 *   З app.lead_consent: згода не вимагається (помилку показати нема де), consent=1/on → consent_at, у extra поле не йде.
 *   З app.lead_spam: лише правила вмісту LeadSpamGuard::contentReason — спам зберігається зі spam_reason (ліміт записів
 *   з IP — app.lead_spam.ip_per_hour), без Telegram і листа, відповідь та сама 303.
 * POST /__visit — JSON від visit.js: звіт про візит або гаряча подія (event: call) → Telegram; інші події, боти, чужий Origin,
 *   порожній маршрут — мовчки 204.
 * Місто відвідувача — із заголовків Cloudflare (cf-ipcity, cf-region, cf-ipcountry), коли сайт за ним; без них — «Unknown location».
 */
final class SiteReceiverController extends AbstractController
{
    use ServiceCityAware;

    private const MAX_VISIT_BODY = 65536;

    /** Межі довжини для БД і листа, у символах: повідомлення — з великим запасом (у textarea форм паку нема maxlength),
     *  решта полів. Коротший ліміт Telegram — у SiteReceiverMessages::hot */
    private const int MESSAGE_MAX = 10000;
    private const int VALUE_MAX = 3000;

    /** Скільки довільних полів (extra) приймається з однієї форми і до скількох символів обрізається їхнє ім'я */
    private const int EXTRA_MAX = 30;
    private const int KEY_MAX = 40;

    /** Довжина колонок ServiceLead::$phone і $name */
    private const int PHONE_COLUMN = 32;
    private const int NAME_COLUMN = 128;

    /** Поля форми, що лягають у колонки заявки; решта — у extra */
    private const COLUMNS = ['name', 'phone', 'email', 'phone_or_email', 'message'];

    private readonly bool $enabled;
    private readonly string $defaultNext;
    private readonly bool $email;
    private readonly bool $store;
    private readonly bool $toTelegram;

    /** @param bool|array{default_next?: string, store?: bool, telegram?: bool, email?: bool} $config */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly TelegramOutbox $telegram,
        private readonly LeadAttribution $attribution,
        private readonly LeadNotifier $notifier,
        private readonly LoggerInterface $logger,
        private readonly LeadConsent $consent,
        private readonly LeadSpamGuard $spamGuard,
        private readonly LeadRateLimit $spamLimit,
        #[Target('site_receiver_lead_ip')]
        private readonly RateLimiterFactoryInterface $leadLimiter,
        #[Target('site_receiver_visit_ip')]
        private readonly RateLimiterFactoryInterface $visitLimiter,
        #[Autowire('%app.site_receiver%')]
        bool|array $config = false,
        #[Autowire(env: 'LEAD_RATE_LIMIT_ALLOWLIST')]
        private readonly string $allowlist = '',
    ) {
        $this->enabled = $config !== false;
        $config = \is_array($config) ? $config : [];
        $next = (string) ($config['default_next'] ?? '/');
        $this->defaultNext = str_starts_with($next, '/') && !str_starts_with($next, '//') ? $next : '/';
        // канали заявки вмикаються окремо: БД (типово так), Telegram (типово так, якщо є доступи), лист (типово ні)
        $this->store = (bool) ($config['store'] ?? true);
        $this->toTelegram = (bool) ($config['telegram'] ?? true);
        $this->email = (bool) ($config['email'] ?? false);
    }

    #[Route(path: '/__lead', name: 'sv_site_lead', priority: 10, condition: "request.attributes.has('service_city')")]
    public function lead(Request $request): Response
    {
        if (($early = $this->guard($request)) !== null) {
            return $early;
        }
        $origin = (string) ($request->headers->get('origin') ?: $request->headers->get('referer') ?: '');
        // браузер на POST шле Origin (старий — Referer); без обох — скрипт
        if (!$this->sameSite($origin, $request)) {
            return new Response(null, Response::HTTP_FORBIDDEN);
        }
        if (!$this->accepted($this->leadLimiter, $request)) {
            return new Response('Too many requests', Response::HTTP_TOO_MANY_REQUESTS, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $next = $this->next($request->request->all()['_next'] ?? null, $request);
        $redirect = new RedirectResponse($request->getSchemeAndHttpHost() . $next, Response::HTTP_SEE_OTHER);
        if ($this->scalar($request->request->all()['_honey'] ?? null) !== '') {
            return $redirect;
        }

        $fields = $this->fields($request->request->all());
        $page = (string) (parse_url($next, \PHP_URL_PATH) ?: '/consultation/');
        $lang = str_contains($next, '/ru/') ? 'ru' : (str_contains($next, '/es/') ? 'es' : 'en');

        // згода (app.lead_consent; вимкнено — consent лишається звичайним полем): не вимагається, галочка → consent_at
        $consentAt = null;
        if ($this->consent->enabled() && \array_key_exists('consent', $fields)) {
            $consentAt = $this->consent->accepted($fields['consent']) ? new \DateTimeImmutable() : null;
            unset($fields['consent']);
        }
        // захист форм (app.lead_spam; вимкнено — як було): лише правила вмісту; спам — запис зі spam_reason, без
        // Telegram і листа, відвідувач бачить ту саму 303
        if ($fields !== [] && $this->spamGuard->enabled() && null !== $reason = $this->spamGuard->contentReason($request, $lang)) {
            $stored = $this->store && $this->spamLimit->acceptsSpamRecord($request);
            $this->spamGuard->logBlocked($request, $reason, 'receiver', $stored);
            if ($stored) {
                $this->store($request, $fields, $page, $lang, $consentAt, $reason);
            }

            return $redirect;
        }

        // «надіслано» — лише коли заявку прийняв хоча б один канал (у порожній формі губити нічого)
        $accepted = $fields === [] || (($this->store || $this->email) && $this->store($request, $fields, $page, $lang, $consentAt));
        if ($this->toTelegram) {
            $event = ['event' => 'form', 'p' => [$page], 'lang' => $lang, 'fields' => $fields];
            $loc = $this->location($request);
            $dev = SiteReceiverMessages::device((string) $request->headers->get('user-agent', ''));
            if ($accepted) {
                $this->telegram->queue(SiteReceiverMessages::hot($event, $loc, $dev));
            } else {
                // Telegram — єдиний канал: повідомлення повністю і до відповіді, щоб знати, чи його прийнято
                $accepted = $this->telegram->send(SiteReceiverMessages::hot($event, $loc, $dev, self::MESSAGE_MAX));
            }
        }
        if ($accepted) {
            return $redirect;
        }
        $this->logger->critical('site receiver: заявку не прийняв жоден канал (БД, лист, Telegram), відвідувачу показано 503');

        return $this->render('services/receiver_failed.html.twig', ['lang' => $lang, 'phone' => $this->serviceCity($request)->getPhone()], new Response(null, Response::HTTP_SERVICE_UNAVAILABLE, ['Cache-Control' => 'no-store']));
    }

    #[Route(path: '/__visit', name: 'sv_site_visit', priority: 10, condition: "request.attributes.has('service_city')")]
    public function visit(Request $request): Response
    {
        if (($early = $this->guard($request)) !== null) {
            return $early;
        }
        $done = new Response(null, Response::HTTP_NO_CONTENT);
        $origin = (string) ($request->headers->get('origin') ?: $request->headers->get('referer') ?: '');
        if ($origin !== '' && !$this->sameSite($origin, $request)) {
            return $done;
        }
        $content = $request->getContent();
        $b = \strlen($content) <= self::MAX_VISIT_BODY ? json_decode($content, true) : null;
        if (!\is_array($b) || !\is_array($b['p'] ?? null) || $b['p'] === [] || !$this->toTelegram || !$this->telegram->isEnabled()) {
            return $done;
        }
        // гаряча подія звідси — лише дзвінок: форма йде через /__lead, інакше повідомлення про неї міг би підробити будь-хто
        $event = $b['event'] ?? null;
        if ($event && $event !== 'call') {
            return $done;
        }
        $ua = (string) $request->headers->get('user-agent', '');
        if (SiteReceiverMessages::isBot($ua, (string) $request->headers->get('cf-ipcity', ''), (string) $request->headers->get('cf-region', ''))) {
            return $done;
        }
        // у воркера ліміту тут не було; щедрий ліміт на IP — щоб чужий скрипт не засипав чат
        if (!$this->accepted($this->visitLimiter, $request)) {
            return $done;
        }
        $loc = $this->location($request);
        $dev = SiteReceiverMessages::device($ua);
        $this->telegram->queue($event ? SiteReceiverMessages::hot($b, $loc, $dev) : SiteReceiverMessages::visit($b, $loc, $dev, SiteReceiverMessages::inApp($ua)));

        return $done;
    }

    /**
     * Поля форми без службових `_…`: поля колонок — завжди, довільних — не більше EXTRA_MAX, щоб один запит не роздув заявку.
     *
     * @param array<array-key, mixed> $post
     *
     * @return array<string, string>
     */
    private function fields(array $post): array
    {
        $fields = [];
        $extra = 0;
        foreach ($post as $k => $v) {
            $v = $this->scalar($v);
            if ($v === '' || !\is_string($k) || $k === '' || $k[0] === '_') {
                continue;
            }
            $k = mb_substr($k, 0, self::KEY_MAX);
            if (!\in_array($k, self::COLUMNS, true) && ++$extra > self::EXTRA_MAX) {
                continue;
            }
            $fields[$k] = mb_substr($v, 0, $k === 'message' ? self::MESSAGE_MAX : self::VALUE_MAX);
        }

        return $fields;
    }

    /** Вимкнений приймач — 404 (адреси на сайті нема); не POST — 405 */
    private function guard(Request $request): ?Response
    {
        if (!$this->enabled) {
            throw $this->createNotFoundException();
        }

        return $request->isMethod('POST') ? null : new Response(null, Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
    }

    /**
     * Запис у БД і лист (які ввімкнено); спам ($spamReason) — лише запис, без листа.
     *
     * @param array<string, string> $fields
     *
     * @return bool заявка є в БД або її прийняв поштовий сервер
     */
    private function store(Request $request, array $fields, string $page, string $lang, ?\DateTimeImmutable $consentAt = null, ?string $spamReason = null): bool
    {
        // колонки заявки: телефон, email, ім'я, повідомлення; phone_or_email — у ту колонку, на яку схоже; решта (і те,
        // що в колонку не лягло) — у extra, щоб нічого з форми не загубилось
        $isEmail = static fn (string $v): bool => $v !== '' && mb_strlen($v) <= 180 && filter_var($v, \FILTER_VALIDATE_EMAIL) !== false;
        $extra = array_diff_key($fields, array_flip(self::COLUMNS));
        $email = $fields['email'] ?? null;
        if ($email !== null && !$isEmail($email)) {
            $extra['email'] = $email;
            $email = null;
        }
        $phone = $fields['phone'] ?? '';
        $phoneKey = 'phone';
        if (isset($fields['phone_or_email'])) {
            $poe = $fields['phone_or_email'];
            if ($isEmail($poe) && $email === null) {
                $email = $poe;
            } elseif (!$isEmail($poe) && $phone === '') {
                $phone = $poe;
                $phoneKey = 'phone_or_email';
            } else {
                $extra['phone_or_email'] = $poe;
            }
        }

        // довше за колонку («917-555-0142 or ann@example.com») — у колонці початок, повне значення в extra
        if (mb_strlen($phone) > self::PHONE_COLUMN) {
            $extra[$phoneKey] = $phone;
        }
        if (mb_strlen($fields['name'] ?? '') > self::NAME_COLUMN) {
            $extra['name'] = $fields['name'];
        }

        $lead = (new ServiceLead())
            ->setCity($this->serviceCity($request))
            ->setPhone(mb_substr($phone, 0, self::PHONE_COLUMN))
            ->setName(isset($fields['name']) ? mb_substr($fields['name'], 0, self::NAME_COLUMN) : null)
            ->setEmail($email)
            ->setMessage($fields['message'] ?? null)
            ->setExtra($extra !== [] ? $extra : null)
            ->setPageUrl(mb_substr($page, 0, 512))
            ->setLocale($lang)
            ->setConsentAt($consentAt)
            ->setSpamReason($spamReason !== null ? mb_substr($spamReason, 0, 120) : null)
            ->setCrmSystem(ServiceLead::CRM_SITE_RECEIVER);
        $this->attribution->apply($request, $lead);
        $accepted = false;
        if ($this->store) {
            try {
                $this->em->persist($lead);
                $this->em->flush();
                $accepted = true;
            } catch (\Throwable $e) {
                // далі — лист і Telegram; не прийме ніхто — відвідувач побачить помилку, а не «надіслано»
                $this->logger->error('site receiver: заявку не збережено: {error}', ['error' => $e->getMessage()]);
            }
        }
        // лист — лише на явно задані адреси міста («Пересилка заявок», lead_emails), без запасного email міста:
        // адресу на сайті може не обслуговувати пошта, а адресата задає власник, не рушій
        if ($spamReason === null && $this->email && trim((string) $lead->getCity()?->getLeadEmails()) !== '') {
            $accepted = $this->notifier->notify($lead, 'Заявка', $request->getHost()) || $accepted;
        }

        return $accepted;
    }

    /** _next: шлях від кореня або адреса свого домену (з www чи без); інакше — default_next */
    private function next(mixed $value, Request $request): string
    {
        $s = $this->scalar($value);
        if ($s === '' || preg_match('/[\x00-\x1f\x7f\\\\]/', $s) === 1) {
            return $this->defaultNext;
        }
        if (str_starts_with($s, '/') && !str_starts_with($s, '//')) {
            return $s;
        }
        $u = parse_url($s);
        if (\is_array($u) && \in_array(strtolower($u['scheme'] ?? ''), ['http', 'https'], true) && $this->sameSite($s, $request)) {
            $path = $u['path'] ?? '/';

            return (str_starts_with($path, '/') && !str_starts_with($path, '//') ? $path : '/') . (isset($u['query']) ? '?' . $u['query'] : '');
        }

        return $this->defaultNext;
    }

    private function sameSite(string $url, Request $request): bool
    {
        $host = parse_url($url, \PHP_URL_HOST);
        $own = static fn (string $h): string => (string) preg_replace('/^www\./', '', strtolower($h));

        return \is_string($host) && $host !== '' && $own($host) === $own($request->getHost());
    }

    private function accepted(RateLimiterFactoryInterface $limiter, Request $request): bool
    {
        $ip = $request->getClientIp();
        $ranges = array_filter(array_map('trim', explode(',', $this->allowlist)));
        if ($ip !== null && $ranges !== [] && IpUtils::checkIp($ip, $ranges)) {
            return true;
        }

        return $limiter->create($ip ?? 'unknown')->consume()->isAccepted();
    }

    private function location(Request $request): string
    {
        return implode(', ', array_filter([
            mb_substr((string) $request->headers->get('cf-ipcity', ''), 0, 80),
            mb_substr((string) $request->headers->get('cf-region', ''), 0, 80),
            mb_substr((string) $request->headers->get('cf-ipcountry', ''), 0, 8),
        ], static fn (string $v): bool => $v !== ''));
    }

    private function scalar(mixed $v): string
    {
        return \is_scalar($v) ? trim((string) $v) : '';
    }
}
