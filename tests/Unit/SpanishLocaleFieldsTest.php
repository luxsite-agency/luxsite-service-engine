<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\ServiceCity;
use App\Entity\ServiceDistrict;
use App\Entity\ServiceItem;
use App\Entity\ServicePage;
use App\Entity\ServicePost;
use App\ServiceSite\LocalizedRoutes;
use App\ServiceSite\SiteLocales;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/** es (02.12.2026): власні колонки без фолбеку на uk, як en; [uk, ru] і en поводяться як раніше */
final class SpanishLocaleFieldsTest extends TestCase
{
    public function testEverySetterWithEnglishVariantHasSpanishOne(): void
    {
        foreach (glob(\dirname(__DIR__, 2) . '/src/Entity/*.php') ?: [] as $file) {
            $class = 'App\\Entity\\' . basename($file, '.php');
            if (!class_exists($class)) {
                continue;
            }
            foreach ((new \ReflectionClass($class))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if (preg_match('/^(set|get)(\w+)En$/', $method->getName(), $m)) {
                    self::assertTrue(method_exists($class, $m[1] . $m[2] . 'Es'), $class . '::' . $m[1] . $m[2] . 'Es is missing');
                }
            }
        }
    }

    public function testSpanishFieldsHaveNoUkrainianFallback(): void
    {
        $page = (new ServicePage())->setSlugUk('tech-slug')->setTitleUk('Український')->setDescUk('<p>uk</p>');
        self::assertNull($page->loc('title', 'es'));
        self::assertNull($page->loc('desc', 'es'));
        self::assertFalse($page->translatedIn('es'));
        self::assertSame('tech-slug', $page->loc('slug', 'es'), 'порожній slug_es = адреса з uk-слага');
        $page->setTitleEs('Español')->setH1Es('H1 español')->setSlugEs('pagina');
        self::assertTrue($page->translatedIn('es'));
        self::assertSame('Español', $page->loc('title', 'es'));
        self::assertSame('pagina', $page->loc('slug', 'es'));
        self::assertSame('H1 español', $page->h1('es'));
        $page->setH1Es(null);
        self::assertSame('Español', $page->h1('es'), 'H1 es порожній = заголовок es, не uk');
        // ru — як і раніше, з фолбеком на uk
        self::assertSame('Український', $page->loc('title', 'ru'));
        self::assertTrue($page->translatedIn('ru'));
    }

    public function testCityAndDistrictSpanish(): void
    {
        $city = (new ServiceCity())->setAddressUk('вул. Хрещатик, 1');
        self::assertNull($city->loc('address', 'es'));
        $city->setAddressEs('Calle 1');
        self::assertSame('Calle 1', $city->loc('address', 'es'));
        $d = (new ServiceDistrict())->setNameUk('Район')->setGroupUk('Група');
        self::assertNull($d->loc('name', 'es'));
        $d->setNameEs('Distrito')->setGroupEs('Grupo');
        self::assertSame('Distrito', $d->loc('name', 'es'));
        self::assertSame('Grupo', $d->locRaw('group', 'es'));
    }

    public function testSpanishPostNeedsOwnSlugAndTitle(): void
    {
        $post = (new ServicePost())->setSlugUk('stattia')->setTitleUk('Стаття');
        self::assertFalse($post->existsIn('es'));
        $post->setTitleEs('Artículo');
        self::assertFalse($post->existsIn('es'), 'без slug_es стаття іспанською не існує');
        $post->setSlugEs('articulo');
        self::assertTrue($post->existsIn('es'));
        $post->setImageAlt('alt uk');
        self::assertNull($post->imageAlt('es'));
    }

    public function testExtraValuesSpanishWithoutFallback(): void
    {
        $item = (new ServiceItem())->setExtra(['price' => ['uk' => '100 грн', 'es' => '100 USD']]);
        self::assertSame('100 USD', $item->extraValue('price', 'es'));
        $item->setExtra(['price' => ['uk' => '100 грн']]);
        self::assertNull($item->extraValue('price', 'es'));
    }

    public function testSiteLocalesSpanishNeedsOwnContent(): void
    {
        $l = new SiteLocales(new RequestStack(), ['en', 'es', 'ru']);
        self::assertFalse($l->needsOwnContent('en'), 'основна мова');
        self::assertTrue($l->needsOwnContent('es'));
        self::assertFalse($l->needsOwnContent('ru'), 'ru падає на uk, як і раніше');
        self::assertSame('es', $l->ofPath('/es/x/'));
        self::assertSame('en', $l->ofPath('/x/'));
        $uk = new SiteLocales(new RequestStack(), ['uk', 'ru', 'es']);
        self::assertTrue($uk->needsOwnContent('es'));
        self::assertFalse($uk->needsOwnContent('ru'));
    }

    public function testRoutesForEnEsRu(): void
    {
        $routes = new RouteCollection();
        foreach (['uk' => '/x/', 'ru' => '/ru/x/'] as $l => $path) {
            $routes->add('sv_x.' . $l, new Route($path, ['_locale' => $l, '_canonical_route' => 'sv_x'], ['_locale' => $l]));
        }
        $out = LocalizedRoutes::apply($routes, ['en', 'es', 'ru']);
        self::assertSame(['sv_x.en', 'sv_x.es', 'sv_x.ru'], array_keys($out->all()));
        self::assertSame('/x/', $out->get('sv_x.en')?->getPath());
        self::assertSame('/es/x/', $out->get('sv_x.es')?->getPath());
        self::assertSame('es', $out->get('sv_x.es')?->getDefault('_locale'));
    }
}
