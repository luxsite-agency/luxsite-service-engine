<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Controller\Services;

use App\ServiceSite\ServiceCityAware;
use App\ServiceSite\SitemapSections;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** Індекс і карти розділів (app.sitemap_sections, App\ServiceSite\SitemapSections); вимкнено — працює SitemapController */
final class SitemapSectionsController extends AbstractController
{
    use ServiceCityAware;

    private const NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    private const NS_IMAGE = 'http://www.google.com/schemas/sitemap-image/1.1';

    public function __construct(private readonly SitemapSections $sections)
    {
    }

    #[Route(path: '/sitemap.xml', name: 'sv_sitemap_index', priority: 11, condition: "request.attributes.has('service_city') and service('sitemap_sections').enabled()")]
    public function index(Request $request): Response
    {
        $this->assertOpen($request);
        $xml = $this->start('sitemapindex');
        foreach ($this->sections->names() as $name) {
            $xml->startElement('sitemap');
            $xml->writeElement('loc', $request->getSchemeAndHttpHost() . '/sitemap-' . $name . '.xml');
            $lastmod = $this->sections->isImages($name) ? null : $this->sections->lastmod($name, $this->serviceSite($request), $this->serviceCity($request));
            if ($lastmod !== null) {
                $xml->writeElement('lastmod', $lastmod);
            }
            $xml->endElement();
        }

        return $this->finish($xml);
    }

    #[Route(
        path: '/sitemap-{section}.xml',
        name: 'sv_sitemap_section',
        requirements: ['section' => '[a-z][a-z0-9-]{2,39}'],
        priority: 11,
        condition: "request.attributes.has('service_city') and service('sitemap_sections').enabled()",
    )]
    public function section(Request $request, string $section): Response
    {
        $this->assertOpen($request);
        if (!$this->sections->has($section)) {
            throw $this->createNotFoundException('Такої карти нема.');
        }
        $site = $this->serviceSite($request);
        $city = $this->serviceCity($request);
        $images = $this->sections->isImages($section);
        $xml = $this->start('urlset', $images);
        if ($this->sections->hasHome($section)) {
            $xml->startElement('url');
            $xml->writeElement('loc', $this->generateUrl('sv_home', [], UrlGeneratorInterface::ABSOLUTE_URL));
            if (($date = $city->getUpdatedAt() ?? $city->getCreatedAt()) !== null) {
                $xml->writeElement('lastmod', $date->format('Y-m-d'));
            }
            $xml->endElement();
        }
        // адреса сторінки — лише слаги [A-Za-z0-9-]: основа одна, роутер на кожен із тисяч рядків не потрібен
        $base = $request->getSchemeAndHttpHost() . $request->getBaseUrl() . '/';
        foreach ($this->sections->pages($section, $site, $city) as $p) {
            $xml->startElement('url');
            $xml->writeElement('loc', $base . $p['path'] . '/');
            if ($images) {
                $xml->startElement('image:image');
                $xml->writeElement('image:loc', (string) $p['image']);
                if (($p['caption'] ?? '') !== '') {
                    $xml->writeElement('image:caption', (string) $p['caption']);
                }
                $xml->endElement();
            } elseif ($p['lastmod'] !== null) {
                $xml->writeElement('lastmod', $p['lastmod']);
            }
            $xml->endElement();
        }

        return $this->finish($xml);
    }

    /** Місто в розробці карти не має — як у SitemapController */
    private function assertOpen(Request $request): void
    {
        if ($this->serviceCity($request)->isNoindex()) {
            throw $this->createNotFoundException('Місто закрите від пошуковиків.');
        }
    }

    private function start(string $root, bool $images = false): \XMLWriter
    {
        $xml = new \XMLWriter();
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement($root);
        $xml->writeAttribute('xmlns', self::NS);
        if ($images) {
            $xml->writeAttribute('xmlns:image', self::NS_IMAGE);
        }

        return $xml;
    }

    private function finish(\XMLWriter $xml): Response
    {
        $xml->endElement();
        $xml->endDocument();
        $response = new Response($xml->outputMemory(), 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
        $response->setPublic();
        $response->setMaxAge(3600);

        return $response;
    }
}
