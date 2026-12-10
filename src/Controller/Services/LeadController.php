<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Services;

use App\Controller\Api\Admin\ImageApiController;
use App\ServiceSite\LeadAttribution;
use App\ServiceSite\LeadConsent;
use App\ServiceSite\LeadExtraFields;
use App\ServiceSite\LeadFields;
use App\ServiceSite\LeadFiles;
use App\Entity\ServiceLead;
use App\Repository\ServiceLeadRepository;
use App\ServiceSite\LeadNotifier;
use App\ServiceSite\Crm\LeadCrmConnector;
use App\ServiceSite\LeadRateLimit;
use App\ServiceSite\ServiceCityAware;
use App\ServiceSite\SiteLocales;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Заявка з форми (телефон + ім'я + повідомлення; необов'язково — email, послуга service, контекст context, файли files[] з
 * app.lead_files, форма multipart/form-data, і довільні поля з app.lead.extra_fields паку). Виправляє типовий борг
 * Joomla-сайтів: персистенція в БД, маршрутизація на email МІСТА (не хардкод),
 * rate limit + honeypot + CSRF. Мейл шле LeadNotifier (best effort: заявка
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
        private readonly LeadFiles $files,
        private readonly LeadExtraFields $extraFields,
        private readonly LeadFields $fields,
        private readonly LeadConsent $consent,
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

        // тіло понад post_max_size PHP мовчки викидає разом із $_POST (і токеном) — кажемо про розмір, а не «сесія застаріла»
        $max = ImageApiController::iniBytes((string) ini_get('post_max_size'));
        if ($request->request->count() === 0 && $max > 0 && (int) $request->server->get('CONTENT_LENGTH', 0) > $max) {
            $this->addFlash('lead_error', \in_array($locale, \App\ServiceSite\SiteLocales::OWN_CONTENT, true) ? 'Files are too large. Reduce their size or submit without them.' : ($locale === 'ru' ? 'Файлы слишком большие, уменьшите их или отправьте без них.' : 'Файли завеликі, зменште їх або надішліть без них.'));

            return $this->redirect($back);
        }

        if (!$this->isCsrfTokenValid('sv_lead', (string) $request->request->get('_token'))) {
            $this->addFlash('lead_error', \in_array($locale, \App\ServiceSite\SiteLocales::OWN_CONTENT, true) ? 'Your session has expired. Please try again.' : 'Сесія застаріла, спробуйте ще раз.');

            return $this->redirect($back);
        }

        // honeypot: приховане поле, яке заповнюють лише боти
        if ((string) $request->request->get('website', '') !== '') {
            return $this->redirect($back);
        }

        $phone = trim((string) $request->request->get('phone', ''));
        $name = trim((string) $request->request->get('name', ''));
        $message = trim((string) $request->request->get('message', ''));
        // послуга з кнопки «Замовити» і контекст форми — короткі рядки без розмітки
        $service = self::line($request->request->get('service', ''));
        $context = self::line($request->request->get('context', ''));

        $phoneDigits = preg_replace('/\D/', '', $phone) ?? '';
        if (\strlen($phoneDigits) < 9 || \strlen($phoneDigits) > 15
            || mb_strlen($name) > 128 || mb_strlen($message) > 3000) {
            $this->addFlash('lead_error', \in_array($locale, \App\ServiceSite\SiteLocales::OWN_CONTENT, true) ? 'Please check your phone number.' : 'Перевірте номер телефону.');

            return $this->redirect($back);
        }

        // email необов'язковий; заповнений і невалідний — помилка форми, а не заявка з обрізаним чи чужим значенням
        $emailRaw = $request->request->all()['email'] ?? '';
        $email = \is_scalar($emailRaw) ? trim((string) $emailRaw) : '';
        if ($email !== '' && (mb_strlen($email) > 180 || preg_match('/[\r\n]/', $email) === 1 || filter_var($email, \FILTER_VALIDATE_EMAIL) === false)) {
            $this->addFlash('lead_error', \in_array($locale, \App\ServiceSite\SiteLocales::OWN_CONTENT, true) ? 'Please check your email address.' : ($locale === 'ru' ? 'Проверьте адрес email.' : 'Перевірте адресу email.'));

            return $this->redirect($back);
        }

        // файли: лише з app.lead_files.enabled; без нього поле ігнорується, як до файлів
        $uploads = $this->files->enabled() ? LeadFiles::fromRequest($request->files->get('files')) : [];
        if (($fileError = $this->files->validate($uploads, $locale)) !== null) {
            $this->addFlash('lead_error', $fileError);

            return $this->redirect($back);
        }

        // згода на обробку персональних даних (app.lead_consent паку); вимкнено — нічого не змінюється
        if (!$this->consent->accepted($request->request->get('consent'))) {
            $this->addFlash('lead_error', $locale === 'ru'
                ? 'Подтвердите согласие на обработку персональных данных.'
                : 'Підтвердьте згоду на обробку персональних даних.');

            return $this->redirect($back);
        }

        // додаткові поля форми (app.lead_fields паку: запис на прийом, запит на розрахунок); без них — нічого не змінюється.
        // Коротка форма без полів (лише телефон — «передзвоніть мені») details[…] не шле: поля паку їй не потрібні, інакше
        // обов'язкові поля відхиляли б кожну таку заявку. Форма з полями шле details і перевіряється повністю.
        $details = [];
        if ($this->fields->enabled() && $request->request->has('details')) {
            [$details, $bad] = $this->fields->validate($request->request->all()['details'] ?? [], $city);
            if ($bad !== []) {
                $this->addFlash('lead_error', $locale === 'ru' ? 'Заполните обязательные поля формы.' : "Заповніть обов'язкові поля форми.");

                return $this->redirect($back);
            }
            $summary = $this->fields->summary($details);
            if ($summary !== '') {
                $message = trim($message . "\n\n" . $summary);
            }
        }

        // Подвійне натискання / повторна відправка: та сама людина вже лишила заявку
        // в цьому місті щойно. Другу не створюємо, лист і CRM не дублюємо, людину ведемо
        // на подяку (src=dup - без повторної конверсії в GA4). Перевірка ДО rate limit,
        // щоб дубль не з'їдав ліміт (перенесено з першого сайту на рушії).
        if ($this->leads->findRecentDuplicate($city, $phone, self::DUPLICATE_WINDOW) !== null) {
            return $this->redirectToRoute('sv_thanks', ['_locale' => $locale, 'src' => 'dup']);
        }

        if (!$this->rateLimit->isAccepted($request)) {
            $this->addFlash('lead_error', \in_array($locale, \App\ServiceSite\SiteLocales::OWN_CONTENT, true) ? 'Too many requests. Please try again later or call us.' : 'Забагато заявок поспіль - спробуйте пізніше або подзвоніть нам.');

            return $this->redirect($back);
        }

        $lead = (new ServiceLead())
            ->setCity($city)
            ->setPhone(mb_substr($phone, 0, 32))
            ->setName($name !== '' ? $name : null)
            ->setEmail($email)
            ->setMessage($message !== '' ? mb_substr($message, 0, 4000) : null)
            ->setExtra($this->extraFields->collect($request->request->all()))
            ->setDetails($details)
            ->setConsentAt($this->consent->enabled() ? new \DateTimeImmutable() : null)
            ->setService($service)
            ->setContext($context)
            ->setPageUrl(mb_substr($back, 0, 512))
            ->setLocale($locale);
        $this->attribution->apply($request, $lead);
        try {
            $stored = $this->files->store($uploads);
        } catch (\Throwable $e) {
            $this->addFlash('lead_error', \in_array($locale, \App\ServiceSite\SiteLocales::OWN_CONTENT, true) ? 'Could not save the files. Please try again or submit without them.' : ($locale === 'ru' ? 'Не удалось сохранить файлы, попробуйте ещё раз или отправьте без них.' : 'Не вдалося зберегти файли, спробуйте ще раз або надішліть без них.'));

            return $this->redirect($back);
        }
        foreach ($stored as $file) {
            $lead->addFile($file);
        }
        $this->em->persist($lead);
        try {
            $this->em->flush();
        } catch (\Throwable $e) {
            $this->files->discard($stored);
            throw $e;
        }

        $this->notifier->notify($lead, 'Заявка', $request->getHost());
        // CRM сайту (app.crm): best effort, помилку конектор пише в заявку, добере app:crm:sync
        $this->crm->push($lead);

        // успіх веде на сенкю-сторінку (ціль конверсії), помилки лишаються флешами на формі;
        // src = тип форми (form | magnet — лід-магніт головної) → lead_type у dataLayer, щоб GA4 бачив, звідки заявка
        $type = (string) $request->request->get('lead_type', 'form');
        // послуга й контекст — у dataLayer сторінки подяки (без телефону й імені: персональні дані туди не йдуть)
        if ($service !== null || $context !== null) {
            $this->addFlash('lead_meta', ['service' => $service, 'context' => $context]);
        }

        return $this->redirectToRoute('sv_thanks', ['_locale' => $locale, 'src' => \in_array($type, ['form', 'magnet'], true) ? $type : 'form']);
    }

    /** Короткий рядок з форми: без тегів і переносів, до 255; порожній — null */
    private static function line(mixed $value): ?string
    {
        $value = trim((string) preg_replace('/\s+/u', ' ', strip_tags(\is_scalar($value) ? (string) $value : '')));

        return $value !== '' ? mb_substr($value, 0, 255) : null;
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
