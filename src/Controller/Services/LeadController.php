<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Services;

use App\ServiceSite\LeadAttribution;
use App\Entity\ServiceLead;
use App\Repository\ServiceLeadRepository;
use App\ServiceSite\LeadNotifier;
use App\ServiceSite\Crm\LeadCrmConnector;
use App\ServiceSite\LeadRateLimit;
use App\ServiceSite\LeadSpamGuard;
use App\ServiceSite\LeadSpamRecorder;
use App\ServiceSite\ServiceCityAware;
use App\ServiceSite\SiteLocales;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Заявка з форми (телефон + ім'я + повідомлення). Виправляє типовий борг
 * Joomla-сайтів: персистенція в БД, маршрутизація на email МІСТА (не хардкод),
 * rate limit + CSRF + LeadSpamGuard (honeypot, мітка часу _ft, сміття й стоп-слова; правила — app.lead_spam, спам
 * зберігається зі spam_reason без листа й CRM). Мейл шле LeadNotifier (best effort: заявка
 * вже в БД, падіння SMTP її не втрачає).
 */
final class LeadController extends AbstractController
{
    use ServiceCityAware;

    /** Вікно, у якому заявка з тим самим номером у місті вважається дублем, с. */
    public const DUPLICATE_WINDOW = 600;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ServiceLeadRepository $leads,
        private readonly LeadNotifier $notifier,
        private readonly LeadAttribution $attribution,
        private readonly LeadCrmConnector $crm,
        private readonly LeadRateLimit $rateLimit,
        private readonly TranslatorInterface $translator,
        private readonly LeadSpamGuard $spamGuard,
        private readonly LeadSpamRecorder $spam,
    ) {
    }

    #[Route(
        path: '/lead',
        name: 'sv_lead',
        methods: ['POST'],
        priority: 10,
        condition: "request.attributes.has('service_city')",
    )]
    public function submit(Request $request): Response
    {
        $city = $this->serviceCity($request);
        $back = $this->backUrl($request);
        // /lead нелокалізований, тож локаль беремо зі сторінки-джерела, не з request
        $locale = $this->container->get(SiteLocales::class)->ofPath((string) parse_url($back, PHP_URL_PATH));

        if (!$this->isCsrfTokenValid('sv_lead', (string) $request->request->get('_token'))) {
            $this->addFlash('lead_error', 'Сесія застаріла, спробуйте ще раз.');

            return $this->redirect($back);
        }

        $content = $this->serviceSite($request)->isContent();
        if (!$this->spamGuard->enabled()) {
            // app.lead_spam вимкнено (типово) — як до захисту: пастка website мовчки веде назад на форму, без запису
            if ((string) $request->request->get('website', '') !== '') {
                return $this->redirect($back);
            }
        } elseif (null !== $reason = $this->spamGuard->blockReason($request, $locale, ['name'], ['message'], null, !$content)) {
            // форма зв'язку контентного сайту без телефону — правила телефону не діють (checkPhone = false)
            $this->spam->record($request, $city, $reason, $content ? 'contact' : 'lead', $back, $locale);

            return $this->spamResponse($reason, $back, $locale);
        }

        if ($content) {
            return $this->contact($request, $back, $locale);
        }

        $phone = trim((string) $request->request->get('phone', ''));
        $name = trim((string) $request->request->get('name', ''));
        $message = trim((string) $request->request->get('message', ''));

        $phoneDigits = preg_replace('/\D/', '', $phone) ?? '';
        if (\strlen($phoneDigits) < 9 || \strlen($phoneDigits) > 15
            || mb_strlen($name) > 128 || mb_strlen($message) > 3000) {
            $this->addFlash('lead_error', 'Перевірте номер телефону.');

            return $this->redirect($back);
        }

        // Подвійне натискання / повторна відправка: та сама людина вже лишила заявку
        // в цьому місті щойно. Другу не створюємо, лист і CRM не дублюємо, людину ведемо
        // на подяку (src=dup - без повторної конверсії в GA4). Перевірка ДО rate limit,
        // щоб дубль не з'їдав ліміт (перенесено з першого сайту на рушії).
        if ($this->leads->findRecentDuplicate($city, $phone, self::DUPLICATE_WINDOW) !== null) {
            return $this->redirectToRoute('sv_thanks', ['_locale' => $locale, 'src' => 'dup']);
        }

        if (!$this->rateLimit->isAccepted($request)) {
            $this->addFlash('lead_error', 'Забагато заявок поспіль - спробуйте пізніше або подзвоніть нам.');

            return $this->redirect($back);
        }

        $lead = (new ServiceLead())
            ->setCity($city)
            ->setPhone(mb_substr($phone, 0, 32))
            ->setName($name !== '' ? $name : null)
            ->setMessage($message !== '' ? $message : null)
            ->setPageUrl(mb_substr($back, 0, 512))
            ->setLocale($locale);
        $this->attribution->apply($request, $lead);
        $this->em->persist($lead);
        $this->em->flush();

        $this->notifier->notify($lead, 'Заявка', $request->getHost());
        // CRM сайту (app.crm): best effort, помилку конектор пише в заявку, добере app:crm:sync
        $this->crm->push($lead);

        // успіх веде на сенкю-сторінку (ціль конверсії), помилки лишаються флешами на формі;
        // src = тип форми (form | magnet — лід-магніт головної) → lead_type у dataLayer, щоб GA4 бачив, звідки заявка
        $type = (string) $request->request->get('lead_type', 'form');

        return $this->redirectToRoute('sv_thanks', ['_locale' => $locale, 'src' => \in_array($type, ['form', 'magnet'], true) ? $type : 'form']);
    }

    /**
     * Форма зв'язку контентного сайту (22.10.2026): ім'я, email, повідомлення — без телефону. Заявка лягає в ту саму
     * чергу (ServiceLead з email), лист — на lead_emails міста з Reply-To відвідувача; у CRM не йде. Дубль (той самий
     * email у цьому місті щойно) і ліміт — як у заявок.
     */
    private function contact(Request $request, string $back, string $locale): Response
    {
        $city = $this->serviceCity($request);
        $email = trim((string) $request->request->get('email', ''));
        $name = trim((string) $request->request->get('name', ''));
        $message = trim((string) $request->request->get('message', ''));
        // лідген: повідомлення необов'язкове; додаткові поля короткі, без тегів і переносів рядка
        $service = self::line($request->request->get('service', ''));
        $townZip = self::line($request->request->get('town_zip', ''), 64);
        $timeline = self::line($request->request->get('timeline', ''), 64);
        $context = self::line($request->request->get('context', ''));
        $owner = self::flag($request->request->get('owner_occupied'));
        $consent = self::flag($request->request->get('consent')) === true;
        if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190 || mb_strlen($name) > 128
            || mb_strlen($message) > 3000) {
            $this->addFlash('lead_error', $this->translator->trans('contact.invalid', [], 'servicesite'));

            return $this->redirect($back);
        }
        if ($this->leads->findRecentDuplicateEmail($city, $email, self::DUPLICATE_WINDOW) !== null) {
            return $this->redirectToRoute('sv_thanks', ['_locale' => $locale, 'src' => 'dup']);
        }
        if (!$this->rateLimit->isAccepted($request)) {
            $this->addFlash('lead_error', $this->translator->trans('contact.too_many', [], 'servicesite'));

            return $this->redirect($back);
        }

        $lead = (new ServiceLead())
            ->setCity($city)
            ->setEmail($email)
            ->setName($name !== '' ? $name : null)
            ->setMessage($message !== '' ? $message : null)
            ->setService($service)
            ->setTownZip($townZip)
            ->setTimeline($timeline)
            ->setContext($context)
            ->setOwnerOccupied($owner)
            ->setConsent($consent)
            ->setPageUrl(mb_substr($back, 0, 512))
            ->setLocale($locale);
        $this->attribution->apply($request, $lead);
        $this->em->persist($lead);
        $this->em->flush();
        $this->notifier->notify($lead, 'Повідомлення', $request->getHost());

        // service і context — у адресу подяки: GA4 на /thank-you/ бере їх із query
        return $this->redirectToRoute('sv_thanks', array_filter(
            ['_locale' => $locale, 'src' => 'contact', 'service' => $service, 'context' => $context],
            static fn ($v) => $v !== null,
        ));
    }

    /**
     * Відповідь на спам: «спробуйте ще раз» лише для причин, після яких повтор проходить (надто швидко, застаріла вкладка,
     * короткий номер); решта — звичайна подяка без події конверсії (src=ok), щоб бот не підбирав обхід.
     */
    private function spamResponse(string $reason, string $back, string $locale): Response
    {
        if (LeadSpamGuard::isRetryReason($reason)) {
            $cyr = \in_array($locale, ['uk', 'ru'], true);
            $this->addFlash('lead_error', str_starts_with($reason, 'phone')
                ? ($cyr ? 'Перевірте номер телефону.' : 'Please check your phone number.')
                : ($cyr ? 'Не вдалося надіслати, спробуйте ще раз.' : 'Could not send the form. Please try again.'));

            return $this->redirect($back);
        }

        return $this->redirectToRoute('sv_thanks', ['_locale' => $locale, 'src' => 'ok']);
    }

    /** Однорядкове значення поля форми: без тегів і керівних символів, обрізане; порожнє → null */
    private static function line(mixed $v, int $max = 255): ?string
    {
        $v = trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strip_tags(\is_scalar($v) ? (string) $v : '')));

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    /** Чекбокс/радіо: так → true, ні → false, нема або інше → null */
    private static function flag(mixed $v): ?bool
    {
        return match (strtolower(trim(\is_scalar($v) ? (string) $v : ''))) {
            '1', 'on', 'yes', 'true', 'y' => true,
            '0', 'off', 'no', 'false', 'n' => false,
            default => null,
        };
    }

    /**
     * Повертаємо на сторінку форми. Від referer беремо ТІЛЬКИ path+query і лише
     * при збігу хоста (open redirect / підміна схеми виключені). Без referer
     * (Referrer-Policy: no-referrer) — на головну; sv_home локалізований, тож
     * _locale обов'язковий, інакше RouteNotFoundException.
     */
    private function backUrl(Request $request): string
    {
        $referer = (string) $request->headers->get('referer', '');
        $host = parse_url($referer, PHP_URL_HOST);

        if ($host !== null && strtolower((string) $host) === strtolower($request->getHost())) {
            $path = (string) (parse_url($referer, PHP_URL_PATH) ?: '/');
            $query = parse_url($referer, PHP_URL_QUERY);

            return $path . ($query ? '?' . $query : '');
        }

        return $this->generateUrl('sv_home', ['_locale' => $this->container->get(SiteLocales::class)->default()]);
    }
}
