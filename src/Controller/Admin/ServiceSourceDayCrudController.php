<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Admin;

use App\Entity\ServiceSourceDay;
use App\Repository\ServiceSiteRepository;
use App\ServiceSite\Sources\SourceStats;
use App\Settings\AdminBranding;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Config\Filters;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\AssociationField;
use EasyCorp\Bundle\EasyAdminBundle\Field\ChoiceField;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use EasyCorp\Bundle\EasyAdminBundle\Filter\ChoiceFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\DateTimeFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\EntityFilter;
use EasyCorp\Bundle\EasyAdminBundle\Filter\TextFilter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Облік джерел (app.source_stats): переходи за день, видом, джерелом і сторінкою — перегляд з фільтрами й CSV-експорт
 * (за сайтом і періодом). Лише читання: лічильники пише рушій після відповіді сторінки.
 *
 * @extends AbstractCrudController<ServiceSourceDay>
 */
#[IsGranted('ROLE_MODERATOR')]
final class ServiceSourceDayCrudController extends AbstractCrudController
{
    private const KINDS = ['Перехід (пошук, AI-чат, сайт, utm)' => 'ref', 'AI-асистент читає сторінку' => 'fetch'];

    public function __construct(
        private readonly SourceStats $stats,
        private readonly ServiceSiteRepository $sites,
        private readonly AdminBranding $branding,
    ) {
    }

    public static function getEntityFqcn(): string
    {
        return ServiceSourceDay::class;
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Джерело за день')
            ->setEntityLabelInPlural('Джерела трафіку')
            ->setSearchFields(['source', 'path'])
            ->setDefaultSort(['day' => 'DESC', 'hits' => 'DESC'])
            ->setPaginatorPageSize(100)
            ->setEntityPermission('ROLE_MODERATOR')
            ->setHelp(Crud::PAGE_INDEX, sprintf('Звідки приходять на сторінки сайту, за днями: пошук, AI-чати, інші сайти, utm_source; окремо — AI-асистенти, що читають сторінку за запитом людини. Прямі заходи, внутрішні переходи й боти не рахуються. Без IP і параметрів запиту. Зберігається %d днів. «Експорт CSV» — сайт за період (параметри from і to, РРРР-ММ-ДД).', $this->stats->days()));
    }

    public function configureActions(Actions $actions): Actions
    {
        $export = Action::new('export', 'Експорт CSV', 'fa fa-download')->linkToCrudAction('export')->createAsGlobalAction();

        return $actions
            ->disable(Action::NEW, Action::EDIT, Action::DELETE, Action::BATCH_DELETE)
            ->add(Crud::PAGE_INDEX, $export);
    }

    public function configureFilters(Filters $filters): Filters
    {
        return $filters
            ->add(EntityFilter::new('site', 'Сайт'))
            ->add(DateTimeFilter::new('day', 'День'))
            ->add(ChoiceFilter::new('kind', 'Вид')->setChoices(self::KINDS))
            ->add(TextFilter::new('source', 'Джерело'))
            ->add(TextFilter::new('path', 'Сторінка'));
    }

    public function configureFields(string $pageName): iterable
    {
        $site = AssociationField::new('site', 'Сайт');
        if ($this->branding->singleSite()) {
            $site->hideOnIndex();
        }
        yield $site;
        yield DateField::new('day', 'День')->setFormat('yyyy-MM-dd');
        yield ChoiceField::new('kind', 'Вид')->setChoices(self::KINDS);
        yield TextField::new('source', 'Джерело');
        yield TextField::new('path', 'Сторінка');
        yield IntegerField::new('hits', 'Переходів');
    }

    #[AdminRoute(path: '/export', name: 'export')]
    public function export(Request $request): Response
    {
        $site = $this->sites->find((int) $request->query->get('site', 0)) ?? $this->branding->site() ?? $this->sites->findOneBy([], ['id' => 'ASC'])
            ?? throw $this->createNotFoundException('Сайтів ще нема');
        $from = self::date($request->query->get('from'));
        $to = self::date($request->query->get('to'));
        $response = new StreamedResponse(function () use ($site, $from, $to): void {
            $out = fopen('php://output', 'w');
            if ($out !== false) {
                $this->stats->export($site, $from, $to, $out);
                fclose($out);
            }
        });
        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition(ResponseHeaderBag::DISPOSITION_ATTACHMENT, 'sources-' . $site->getSlug() . '-' . date('Y-m-d') . '.csv'));

        return $response;
    }

    private static function date(mixed $value): ?string
    {
        return \is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
