<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Form\ExtraFieldsType;
use App\Form\ExtraMediaType;
use App\Form\ExtraNodeType;
use App\Form\ExtraRowType;
use App\ServiceSite\CustomFields;
use App\ServiceSite\ExtraMediaStorage;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use Symfony\Component\Form\Extension\HttpFoundation\HttpFoundationExtension;
use Symfony\Component\Form\PreloadedExtension;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Форма адмінки для вкладених list/group та файлів додаткових полів. */
#[AllowMockObjectsWithoutExpectations]
final class ExtraFieldsNestedFormTest extends TypeTestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/extra-media-test-' . bin2hex(random_bytes(4));
        mkdir($this->root, 0775, true);
        parent::setUp();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->root)) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
                $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($this->root);
        }
    }

    protected function getExtensions(): array
    {
        $fields = new CustomFields(['page' => [
            ['key' => 'kind', 'type' => 'select', 'label' => ['uk' => 'Тип'], 'options' => ['seo' => 'SEO', 'smm' => 'SMM']],
            ['key' => 'on', 'type' => 'checkbox'],
            ['key' => 'cover', 'type' => 'image'],
            ['key' => 'doc', 'type' => 'file'],
            ['key' => 'shots', 'type' => 'gallery'],
            ['key' => 'cta', 'type' => 'link'],
            ['key' => 'lead', 'type' => 'html', 'localized' => true],
            ['key' => 'faq', 'type' => 'list', 'label' => ['uk' => 'FAQ'], 'fields' => [
                ['key' => 'question', 'type' => 'text', 'localized' => true],
                ['key' => 'items', 'type' => 'list', 'fields' => [
                    ['key' => 'name', 'type' => 'text'],
                    ['key' => 'sub', 'type' => 'group', 'fields' => [['key' => 'deep', 'type' => 'list', 'fields' => [['key' => 'v', 'type' => 'text', 'localized' => true]]]]],
                ]],
            ]],
        ]]);

        // HttpFoundation-обробник запиту, як у застосунку: лише він приймає UploadedFile в submit()
        return [new HttpFoundationExtension(), new PreloadedExtension([
            new ExtraFieldsType($fields),
            new ExtraNodeType(),
            new ExtraRowType(),
            new ExtraMediaType(new ExtraMediaStorage($this->root)),
        ], [])];
    }

    public function testFiveLevelNestingRoundTripsAndCleansEmpties(): void
    {
        $deep = ['data' => [['uk' => 'x']]];
        $stored = ['faq' => ['data' => [
            ['question' => ['uk' => 'Q1', 'ru' => 'В1'], 'items' => ['data' => [['name' => ['uk' => 'a'], 'sub' => ['data' => ['deep' => ['data' => [['v' => ['uk' => 'д1', 'ru' => 'г1']]]]]]]]]],
        ]]];
        $form = $this->factory->create(ExtraFieldsType::class, $stored, ['record_type' => 'page']);
        self::assertSame(['kind', 'on', 'cover', 'doc', 'shots', 'cta', 'lead__uk', 'lead__ru', 'faq'], array_keys($form->all()));
        // вкладена форма читає збережене на найглибшому рівні
        $leaf = $form->get('faq')->get('data')->get('0')->get('items')->get('data')->get('0')->get('sub')->get('data')->get('deep')->get('data')->get('0')->get('v');
        self::assertSame('г1', $leaf->get('ru')->getData());
        unset($deep);

        $form->submit(['faq' => ['data' => [
            ['question' => ['uk' => ' Q1 ', 'ru' => ''], 'items' => ['data' => [
                ['name' => ['uk' => 'a'], 'sub' => ['data' => ['deep' => ['data' => [['v' => ['uk' => 'д1', 'ru' => 'г2']], ['v' => ['uk' => '', 'ru' => '']]]]]]],
                ['name' => ['uk' => ''], 'sub' => ['data' => ['deep' => ['data' => []]]]],
            ]]],
            ['question' => ['uk' => '', 'ru' => ''], 'items' => ['data' => []]],
        ]]]);
        self::assertTrue($form->isSynchronized());
        self::assertSame(['faq' => ['data' => [
            ['question' => ['uk' => 'Q1'], 'items' => ['data' => [['name' => ['uk' => 'a'], 'sub' => ['data' => ['deep' => ['data' => [['v' => ['uk' => 'д1', 'ru' => 'г2']]]]]]]]]],
        ]]], $form->getData());
    }

    public function testScalarTypesAndLink(): void
    {
        $form = $this->factory->create(ExtraFieldsType::class, ['kind' => ['data' => 'seo']], ['record_type' => 'page']);
        self::assertSame('seo', $form->get('kind')->get('data')->getData());
        $form->submit([
            'kind' => ['data' => 'smm'],
            'on' => ['data' => '1'],
            'cta' => ['data' => ['url' => ['data' => '/kontakty/'], 'title' => ['uk' => 'Зв\'язатись', 'ru' => ''], 'target' => ['data' => '_blank']]],
            'lead__uk' => '<p>Привіт</p>',
        ]);
        self::assertTrue($form->isSynchronized());
        $data = $form->getData();
        self::assertSame(['data' => 'smm'], $data['kind']);
        self::assertSame(['data' => '1'], $data['on']);
        self::assertSame(['data' => ['url' => ['data' => '/kontakty/'], 'title' => ['uk' => 'Зв\'язатись'], 'target' => ['data' => '_blank']]], $data['cta']);
        self::assertSame(['uk' => '<p>Привіт</p>'], $data['lead']);
    }

    public function testUploadStoresFileAndRemoveKeepsItForPrune(): void
    {
        $src = $this->root . '/src.png';
        file_put_contents($src, 'png-bytes');
        $upload = new UploadedFile($src, 'Мій Логотип.png', 'image/png', null, true);

        $form = $this->factory->create(ExtraFieldsType::class, null, ['record_type' => 'page']);
        $form->submit(['cover' => ['data' => ['path' => '', 'file' => $upload, 'remove' => false]]]);
        self::assertTrue($form->isSynchronized());
        $path = $form->getData()['cover']['data'];
        self::assertMatchesRegularExpression('#^/media/service_extra/[a-z0-9-]+\.png$#', $path);
        self::assertFileExists($this->root . '/public' . $path);

        $form2 = $this->factory->create(ExtraFieldsType::class, ['cover' => ['data' => $path]], ['record_type' => 'page']);
        $form2->submit(['cover' => ['data' => ['path' => $path, 'file' => null, 'remove' => true]]]);
        self::assertNull($form2->getData());
        self::assertFileExists($this->root . '/public' . $path, 'форма файлів не видаляє: сироти — app:extra-media:prune');
    }

    public function testUploadRejectsDangerousExtension(): void
    {
        $src = $this->root . '/evil.php';
        file_put_contents($src, '<?php echo 1;');
        $form = $this->factory->create(ExtraFieldsType::class, null, ['record_type' => 'page']);
        $form->submit(['cover' => ['data' => ['path' => '', 'file' => new UploadedFile($src, 'evil.php', 'image/png', null, true), 'remove' => false]]]);
        self::assertFalse($form->isValid(), 'помилка трансформації вузла показується в формі');
        self::assertDirectoryDoesNotExist($this->root . '/public/media/service_extra');
    }

    public function testGalleryKeepsOrderAndPaths(): void
    {
        $form = $this->factory->create(ExtraFieldsType::class, ['shots' => ['data' => ['/media/a.jpg', '/media/b.jpg']]], ['record_type' => 'page']);
        self::assertSame('/media/b.jpg', $form->get('shots')->get('data')->get('1')->get('path')->getData());
        $form->submit(['shots' => ['data' => [
            ['path' => '/media/b.jpg', 'file' => null, 'remove' => false],
            ['path' => '/media/a.jpg', 'file' => null, 'remove' => false],
            ['path' => '', 'file' => null, 'remove' => false],
        ]]]);
        self::assertSame(['shots' => ['data' => ['/media/b.jpg', '/media/a.jpg']]], $form->getData());
    }
}
