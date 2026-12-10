<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Файли додаткових полів image / file / gallery (app.custom_fields): у extra лежить лише шлях `/media/service_extra/<ім'я>`
 * (або будь-який інший шлях/URL, вписаний вручну); сам файл — у public/media/service_extra, ім'я унікальне.
 * Форма файлів не видаляє (помилка валідації не має губити файл): сироти — app:extra-media:prune. remove() видаляє лише
 * файл із цієї теки, чужі шляхи й URL не чіпаємо.
 */
final class ExtraMediaStorage
{
    public const string PREFIX = '/media/service_extra/';

    /** Безпечні розширення: svg, html, php і подібне, що виконується чи містить скрипти, не приймаємо. */
    public const array IMAGE_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];
    public const array FILE_EXT = ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'txt', 'csv', 'zip', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif'];

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /** Зберігає завантажений файл, повертає шлях для extra. */
    public function store(UploadedFile $file, bool $imageOnly): string
    {
        $allowed = $imageOnly ? self::IMAGE_EXT : self::FILE_EXT;
        $ext = strtolower($file->getClientOriginalExtension() ?: (string) $file->guessExtension());
        if (!\in_array($ext, $allowed, true)) {
            throw new \InvalidArgumentException(sprintf('Тип файлу «%s» не дозволений (дозволені: %s).', $ext, implode(', ', $allowed)));
        }
        $dir = $this->dir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Не вдалося створити теку ' . $dir);
        }
        $base = preg_replace('/[^a-z0-9]+/', '-', strtolower($file->getClientOriginalName() !== '' ? pathinfo($file->getClientOriginalName(), \PATHINFO_FILENAME) : 'file')) ?: 'file';
        $name = substr(trim($base, '-'), 0, 40) . '-' . bin2hex(random_bytes(5)) . '.' . $ext;
        $file->move($dir, $name);

        return self::PREFIX . $name;
    }

    /** Видаляє файл за шляхом, якщо він у теці додаткових полів. */
    public function remove(?string $path): void
    {
        if ($path === null || !str_starts_with($path, self::PREFIX)) {
            return;
        }
        $name = substr($path, \strlen(self::PREFIX));
        if ($name === '' || $name !== basename($name)) {
            return;
        }
        $full = $this->dir() . '/' . $name;
        if (is_file($full)) {
            @unlink($full);
        }
    }

    /** Імена файлів у теці, старші за $minAge секунд. @return list<string> */
    public function files(int $minAge): array
    {
        $out = [];
        if (is_dir($this->dir())) {
            foreach (new \DirectoryIterator($this->dir()) as $e) {
                if ($e->isFile() && $e->getMTime() <= time() - $minAge) {
                    $out[] = $e->getFilename();
                }
            }
        }

        return $out;
    }

    private function dir(): string
    {
        return $this->projectDir . '/public' . rtrim(self::PREFIX, '/');
    }
}
