<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Services;

use App\ServiceSite\LeadAttribution;
use App\ServiceSite\LeadConsent;
use App\ServiceSite\LeadExtraFields;
use App\ServiceSite\LeadFields;
use App\Entity\ServiceCalcFactor;
use App\Entity\ServiceCalcOption;
use App\Entity\ServiceCity;
use App\Entity\ServiceLead;
use App\Entity\ServiceSite as ServiceSiteEntity;
use App\Repository\ServiceCalcFactorRepository;
use App\Repository\ServiceDistrictRepository;
use App\Repository\ServiceCalcOptionRepository;
use App\Repository\ServicePriceRepository;
use App\Repository\ServiceItemRepository;
use App\Repository\ServiceLeadRepository;
use App\Repository\ServiceCalcTypeRepository;
use App\ServiceSite\CalcOption;
use App\ServiceSite\CalcPricer;
use App\ServiceSite\CalculatorAvailability;
use App\ServiceSite\CalculatorRoutes;
use App\ServiceSite\PricelistCalc;
use App\ServiceSite\CatalogUrls;
use App\ServiceSite\LeadDispatcher;
use App\ServiceSite\LeadRateLimit;
use App\ServiceSite\LeadSpamGuard;
use App\ServiceSite\LeadSpamRecorder;
use App\ServiceSite\ServiceCityAware;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Калькулятор вартості: сторінка з підрахунком наживо (JS інлайном у шаблоні) і прийом заявки з розрахунком.
 * Два режими (CalculatorAvailability): «за площею» (клінінг: типи прибирання × площа × коефіцієнти + опції, формула
 * CalcPricer) і «за прайсом» (категорія → послуга → позиції прайсу міста з обсягом, PricelistCalc). Маршрути
 * sv_calculator / sv_calc_lead збирає Kernel::configureRoutes через CalculatorRoutes (адреса з паку або типова за режимом).
 * Вартість для заявки рахується ЗАВЖДИ на сервері з БД - ціни з форми не приймаються (захист від підміни в DevTools).
 */
final class CalculatorController extends AbstractController
{
    use ServiceCityAware;

    /** Межі площі: і в HTML-атрибутах, і в бекенд-валідації */
    public const AREA_MIN = 10;
    public const AREA_MAX = 5000;

    public function __construct(
        private readonly ServiceCalcTypeRepository $types,
        private readonly ServiceCalcFactorRepository $factors,
        private readonly ServiceCalcOptionRepository $options,
        private readonly ServicePriceRepository $prices,
        private readonly ServiceItemRepository $items,
        private readonly ServiceDistrictRepository $districts,
        private readonly CalcPricer $pricer,
        private readonly EntityManagerInterface $em,
        private readonly LeadDispatcher $dispatcher,
        private readonly LeadAttribution $attribution,
        private readonly TranslatorInterface $translator,
        private readonly LeadRateLimit $rateLimit,
        private readonly LeadSpamGuard $spamGuard,
        private readonly LeadSpamRecorder $spam,
        private readonly CatalogUrls $catalogUrls,
        private readonly ServiceLeadRepository $leads,
        private readonly CalculatorAvailability $availability,
        private readonly PricelistCalc $pricelist,
        private readonly LeadConsent $consent,
        private readonly LeadFields $leadFields,
        private readonly LeadExtraFields $extraFields,
        /** @var array<string, mixed> app.calculator.area: quote, quantity, min, max, lead_fields */
        #[Autowire('%app.calculator.area%')]
        private readonly array $areaConfig = [],
    ) {
    }

    /**
     * Налаштування режиму «за площею» з паку (app.calculator.area), дефолти — як було до параметра.
     *
     * @return array{quote: bool, quantity: bool, min: int, max: int, lead_fields: bool}
     */
    private function areaSettings(): array
    {
        $c = $this->areaConfig;

        return [
            'quote' => (bool) ($c['quote'] ?? true),
            'quantity' => (bool) ($c['quantity'] ?? true),
            'min' => (int) ($c['min'] ?? self::AREA_MIN),
            'max' => (int) ($c['max'] ?? self::AREA_MAX),
            'lead_fields' => (bool) ($c['lead_fields'] ?? false) && $this->leadFields->enabled(),
        ];
    }

    /**
     * Додаткові послуги для міста. Джерело - прайс; поки він не наповнений,
     * лишається стара таблиця опцій, інакше калькулятор втратив би половину
     * позицій у момент деплою.
     *
     * @return CalcOption[]
     */
    private function optionsFor(ServiceSiteEntity $site, ServiceCity $city): array
    {
        $fromPrices = $this->prices->findCalculatorOptions($city);

        return $fromPrices !== [] ? $fromPrices : $this->options->findActiveBySite($site);
    }

    public function index(Request $request): Response
    {
        $site = $this->serviceSite($request);
        $city = $this->serviceCity($request);
        $mode = $this->availability->modeFor($site, $city);
        if ($mode === null) {
            throw $this->createNotFoundException('Калькулятор ще не наповнено.');
        }
        // типова адреса іншого режиму (/calculator-cleaning/ ↔ /calculator/) → 301 на дійсну, query лишається
        if ($this->isForeignDefaultPath($request, $mode)) {
            $query = $request->getQueryString();

            return $this->redirect($this->generateUrl('sv_calculator', ['_locale' => $request->getLocale()]) . ($query !== null ? '?' . $query : ''), 301);
        }

        if ($mode === CalculatorAvailability::MODE_PRICELIST) {
            return $this->render('services/calculator_pricelist.html.twig', [
                'site' => $site,
                'city' => $city,
                'groups' => $this->pricelist->groups($this->prices->findPricelistCalculator($city)),
                'altUrls' => $this->altUrls('sv_calculator'),
            ]);
        }

        $types = $this->types->findActiveForCity($site, $city);
        $calc = $this->areaSettings();

        return $this->render('services/calculator.html.twig', [
            'site' => $site,
            'city' => $city,
            'types' => $types,
            'factorGroups' => $this->factors->findActiveBySiteGrouped($site),
            'options' => $this->optionsFor($site, $city),
            // передвибір із міні-калькулятора головної (?type=ID&area=N)
            'presetType' => $request->query->getInt('type'),
            'presetArea' => $request->query->getInt('area'),
            'areaMin' => $calc['min'],
            'areaMax' => $calc['max'],
            'calc' => $calc,
            'altUrls' => $this->altUrls('sv_calculator'),
        ]);
    }

    /**
     * Без app.calculator.path маршрут приймає оба типові сегменти ({_calc}); дійсний для режиму підставляє
     * CalculatorRouteSubscriber у RequestContext — звіряємо з ним сегмент запиту.
     */
    private function isForeignDefaultPath(Request $request, string $mode): bool
    {
        $segment = $request->attributes->get(CalculatorRoutes::PLACEHOLDER);
        if (!\is_string($segment)) {
            return false;
        }

        return $segment !== ($mode === CalculatorAvailability::MODE_PRICELIST ? CalculatorRoutes::SEGMENT_PRICELIST : CalculatorRoutes::SEGMENT_AREA);
    }

    /**
     * Заявка з калькулятора (обох режимів). Падає в загальну чергу ServiceLead, у message -
     * перерахований НА СЕРВЕРІ розрахунок (площа: тип, площа, коефіцієнти, опції, сума; прайс: позиції × обсяг, сума).
     */
    public function submit(Request $request): Response
    {
        $site = $this->serviceSite($request);
        $city = $this->serviceCity($request);
        $mode = $this->availability->modeFor($site, $city);
        if ($mode === null) {
            throw $this->createNotFoundException('Калькулятор ще не наповнено.');
        }
        $locales = $this->container->get(\App\ServiceSite\SiteLocales::class);
        $locale = (string) $request->request->get('loc', $locales->default());
        if (!\in_array($locale, $locales->enabled($site), true)) {
            $locale = $locales->default();
        }
        $fromHome = $request->request->get('from') === 'home';
        // калькулятор стоїть і на сторінках послуг: повертаємо людину туди, звідки
        // вона надіслала форму. Слаг звіряємо з БД, щоб не зробити відкритий редирект
        $svc = trim((string) $request->request->get('svc', ''));
        $item = $svc !== '' ? $this->items->findOneActiveBySiteAndSlug($site, $svc, $locale) : null;
        // те саме для району: слаг звіряємо з БД міста, тому підставити чужу адресу не вийде
        $dst = trim((string) $request->request->get('dst', ''));
        $district = $dst !== '' ? $this->districts->findOneActiveBySlug($city, $dst, $locale) : null;

        if ($item !== null) {
            $sourceUrl = $this->generateUrl('sv_service', $this->catalogUrls->itemParams($item, $locale) + ['_locale' => $locale]);
        } elseif ($district !== null) {
            $sourceUrl = $this->generateUrl('sv_district', ['slug' => $dst, '_locale' => $locale]);
        } else {
            $sourceUrl = $this->generateUrl($fromHome ? 'sv_home' : 'sv_calculator', ['_locale' => $locale]);
        }

        $back = $sourceUrl . ($item !== null || $district !== null || $fromHome ? '#calc-mini' : '');

        if (!$this->isCsrfTokenValid('sv_calc_lead', (string) $request->request->get('_token'))) {
            $this->addFlash('lead_error', 'Сесія застаріла, спробуйте ще раз.');

            return $this->redirect($back);
        }

        if (!$this->spamGuard->enabled()) {
            // app.lead_spam вимкнено (типово) — як до захисту: пастка website мовчки веде назад, без запису
            if ((string) $request->request->get('website', '') !== '') {
                return $this->redirect($back);
            }
        } elseif (null !== $reason = $this->spamGuard->blockReason($request, $locale)) {
            // honeypot, мітка часу показу форми, сміття в полях, телефон, Turnstile - див. LeadSpamGuard. Спам зберігається зі
            // spam_reason без розрахунку (LeadSpamRecorder); відповідь — як у LeadController::spamResponse
            $this->spam->record($request, $city, $reason, 'calculator', $sourceUrl, $locale);
            if (LeadSpamGuard::isRetryReason($reason)) {
                $this->addFlash('lead_error', \in_array($locale, \App\ServiceSite\SiteLocales::OWN_CONTENT, true)
                    ? (str_starts_with($reason, 'phone') ? 'Please check your phone number.' : 'Could not send the form. Please try again.')
                    : (str_starts_with($reason, 'phone') ? 'Перевірте номер телефону.' : 'Не вдалося надіслати, спробуйте ще раз.'));

                return $this->redirect($back);
            }

            return $this->redirectToRoute('sv_thanks', ['_locale' => $locale, 'src' => 'ok']);
        }

        if (!$this->rateLimit->isAccepted($request)) {
            $this->addFlash('lead_error', 'Забагато заявок поспіль - спробуйте пізніше або подзвоніть нам.');

            return $this->redirect($back);
        }

        $phone = trim((string) $request->request->get('phone', ''));
        $name = trim((string) $request->request->get('name', ''));
        // мінімум цифр у номері з увімкненим захистом перевіряє LeadSpamGuard (app.lead_spam.phone_min_digits), без нього — тут
        $digits = \strlen(preg_replace('/\D/', '', $phone) ?? '');
        if ($digits > 15 || (!$this->spamGuard->enabled() && $digits < 9) || mb_strlen($name) > 128) {
            $this->addFlash('lead_error', 'Перевірте номер телефону.');

            return $this->redirect($back);
        }

        // згода на обробку персональних даних (app.lead_consent паку); вимкнено — нічого не змінюється
        if (!$this->consent->accepted($request->request->get('consent'))) {
            $this->addFlash('lead_error', \in_array($locale, \App\ServiceSite\SiteLocales::OWN_CONTENT, true) ? 'Please confirm your consent to the processing of personal data.' : ($locale === 'ru'
                ? 'Подтвердите согласие на обработку персональных данных.'
                : 'Підтвердьте згоду на обробку персональних даних.'));

            return $this->redirect($back);
        }

        // подвійне натискання: заявка з цим номером у місті вже є - другу не створюємо
        // (та сама логіка, що в LeadController; src=dup не рахує конверсію вдруге)
        if ($this->leads->findRecentDuplicate($city, $phone, $this->spamGuard->dedupSeconds()) !== null) {
            return $this->redirectToRoute('sv_thanks', ['_locale' => $locale, 'src' => 'dup']);
        }

        if ($mode === CalculatorAvailability::MODE_PRICELIST) {
            // «за прайсом»: з форми лише id позиції → обсяг; позиції й ціни — з прайсу міста
            $quote = $this->pricelist->quote($this->prices->findPricelistCalculator($city), (array) $request->request->all('qty'));
            if ($quote['rows'] === []) {
                $this->addFlash('lead_error', $this->translator->trans('calc.pricelist.empty', [], 'servicesite', $locale));

                return $this->redirect($back);
            }
            $message = $this->pricelist->buildMessage($quote, $locale);

            return $this->storeLead($request, $city, $phone, $name, $message, $sourceUrl, $locale);
        }

        // Валідація розрахунку: всі позиції звіряються з БД по сайту, а ціна
        // типу береться саме міська - інакше заявка порахується за чужим прайсом
        $calc = $this->areaSettings();
        $type = $this->types->findOneActiveForCity($site, $city, $request->request->getInt('type'));
        // без кроку «площа» (quantity: false) площа не потрібна: рахуємо як 1 (або не рахуємо зовсім — quote: false)
        $area = $calc['quantity'] ? $request->request->getInt('area') : 1;
        if ($type === null || ($calc['quantity'] && ($area < $calc['min'] || $area > $calc['max']))) {
            $this->addFlash('lead_error', $calc['quantity'] ? 'Перевірте тип прибирання і площу.' : ($locale === 'ru' ? 'Выберите тип.' : 'Оберіть тип.'));

            return $this->redirect($back);
        }

        // додаткові поля заявки у формі калькулятора (app.calculator.area.lead_fields + app.lead_fields паку)
        $details = [];
        if ($calc['lead_fields']) {
            [$details, $bad] = $this->leadFields->validate($request->request->all()['details'] ?? [], $city);
            if ($bad !== []) {
                $this->addFlash('lead_error', \in_array($locale, \App\ServiceSite\SiteLocales::OWN_CONTENT, true) ? 'Please fill in the required fields.' : ($locale === 'ru' ? 'Заполните обязательные поля формы.' : "Заповніть обов'язкові поля форми."));

                return $this->redirect($back);
            }
        }

        // коефіцієнти: беруться лише активні цього сайту, максимум один на групу
        $factorIds = array_map('intval', (array) $request->request->all('factors'));
        $chosenFactors = [];
        foreach ($this->factors->findActiveBySiteGrouped($site) as $group => $rows) {
            foreach ($rows as $row) {
                if (\in_array($row->getId(), $factorIds, true)) {
                    $chosenFactors[$group] = $row;
                    break;
                }
            }
        }

        // опції: qty з форми, обрізається в межі 0..maxQty
        $qtyByOption = (array) $request->request->all('opt');
        $chosenOptions = [];
        foreach ($this->optionsFor($site, $city) as $option) {
            $qty = (int) ($qtyByOption[$option->getId()] ?? 0);
            $qty = max(0, min($qty, $option->isPerUnit() ? $option->getMaxQty() : 1));
            if ($qty > 0) {
                $chosenOptions[] = ['option' => $option, 'qty' => $qty];
            }
        }

        // quote: false — суми нема (і платних опцій у формі теж), розрахунок робить менеджер
        if (!$calc['quote']) {
            $chosenOptions = [];
        }
        $quote = $calc['quote'] ? $this->pricer->quote($type, $area, array_values($chosenFactors), $chosenOptions) : null;
        $message = $this->buildMessage($locale, $type->loc('name', $locale), $calc['quantity'] ? $area : null, $chosenFactors, $chosenOptions, $quote);
        if ($details !== []) {
            $message .= "\n\n" . $this->leadFields->summary($details);
        }
        if ($item !== null) {
            // менеджеру важливо бачити, з якої саме послуги прийшов розрахунок
            $message = $this->translator->trans('calc.service_label', [], 'servicesite', $locale)
                . ': ' . $item->loc('title', $locale) . "\n" . $message;
        }

        return $this->storeLead($request, $city, $phone, $name, $message, $sourceUrl, $locale, $details);
    }

    /**
     * Запис заявки, сповіщення, CRM і редирект на «дякуємо» — спільне для обох режимів.
     *
     * @param array<string, string> $details додаткові поля заявки (LeadFields::validate)
     */
    private function storeLead(Request $request, ServiceCity $city, string $phone, string $name, string $message, string $sourceUrl, string $locale, array $details = []): Response
    {
        $lead = (new ServiceLead())
            ->setCity($city)
            ->setPhone(mb_substr($phone, 0, 32))
            ->setName($name !== '' ? $name : null)
            ->setMessage($message)
            ->setDetails($details)
            // довільні поля паку (app.lead.extra_fields), як у /lead: без них у паку — нічого
            ->setExtra($this->extraFields->collect($request->request->all()))
            ->setConsentAt($this->consent->enabled() ? new \DateTimeImmutable() : null)
            ->setPageUrl(mb_substr($sourceUrl, 0, 512))
            ->setLocale($locale);
        $this->attribution->apply($request, $lead);
        $this->em->persist($lead);
        $this->em->flush();

        // після відповіді: лист менеджерам міста і CRM сайту (app.crm): best effort, помилку конектор пише в заявку, добере app:crm:sync
        $this->dispatcher->dispatchAfterResponse($lead, 'Заявка з калькулятора', $request->getHost());

        return $this->redirectToRoute('sv_thanks', ['_locale' => $locale, 'src' => 'calc']);
    }

    /**
     * Текст розрахунку для message заявки (видно в адмінці й у мейлі).
     *
     * @param array<string, ServiceCalcFactor> $factors обрані коефіцієнти по групах
     * @param array<array{option: CalcOption, qty: int}> $options
     * @param array{base: int, optionsSum: int, total: int, minApplied: bool}|null $quote null — режим без ціни (quote: false)
     */
    /** «1.50» -> «1.5», «1.00» -> «1», але «10» лишається «10». */
    private static function trimMultiplier(string $multiplier): string
    {
        return str_contains($multiplier, '.')
            ? rtrim(rtrim($multiplier, '0'), '.')
            : $multiplier;
    }

    private function buildMessage(string $locale, string $typeName, ?int $area, array $factors, array $options, ?array $quote): string
    {
        $t = fn (string $key): string => $this->translator->trans($key, [], 'servicesite', $locale);

        $lines = [sprintf('%s: %s', $t('calc.type_label'), $typeName)];
        if ($area !== null) {
            $lines[] = sprintf('%s: %d %s', $t('calc.area_label'), $area, $t('calc.m2'));
        }
        foreach ($factors as $group => $factor) {
            $lines[] = sprintf('%s: %s (x%s)', $t('calc.group.' . $group), $factor->loc('name', $locale), self::trimMultiplier($factor->getMultiplier()));
        }
        if ($options !== []) {
            $lines[] = $t('calc.options_title') . ':';
            foreach ($options as $row) {
                $option = $row['option'];
                $price = (int) ceil((float) $option->getPrice() * ($option->isPerUnit() ? $row['qty'] : 1));
                $qtyText = $option->isPerUnit()
                    ? sprintf(' x %d %s', $row['qty'], $option->loc('unit', $locale) ?? '')
                    : '';
                $lines[] = sprintf('- %s%s: %d %s', $option->loc('name', $locale), rtrim($qtyText), $price, $t('catalog.uah'));
            }
        }
        $lines[] = $quote !== null
            ? sprintf('%s: %s %d %s', $t('calc.total_label'), $t('prices.from'), $quote['total'], $t('catalog.uah'))
            : $t('calc.no_quote_note');

        return implode("\n", $lines);
    }
}
