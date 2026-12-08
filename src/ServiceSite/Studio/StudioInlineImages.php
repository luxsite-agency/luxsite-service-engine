<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite\Studio;

use App\AdminApi\ImageFetcher;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Картинки з адресою content-studio в тексті статті, що прийшла в приймач (/api/studio): на сайті клієнта не може бути
 * хотлінків на панель. Кожен <img>/<source> (src, srcset, data-src, data-srcset) з хоста студії качається в
 * public/media/service_post/studio-<sha1(url)[0:16]>.<розширення за вмістом> (той самий каталог, що й обкладинки
 * приймача) і переписується на /media/service_post/…; файл уже є — повторно не качається. Не скачалось — картинка
 * зникає: разом із <figure> (і підписом) чи <picture>, інакше сам <img> і абзац, що лишився порожнім; невдалий варіант
 * srcset чи <source> у <picture> просто випадає. Качає ImageFetcher (без SSRF, тіло обривається на 15 МБ); тут — ще й
 * умова на кожен хоп: https, порт 443, хост студії. studioUrlIn() — запобіжник: адреса студії, що лишилась у тексті (посилання теж).
 *
 * Хости студії — параметр app.studio_hosts (типово лише публічна адреса студії) плюс STUDIO_HOSTS сайту (хости панелі,
 * через кому): «host» — точний збіг, «*.host» — будь-який піддомен. Хост самого сайту (і його піддомени) студією не
 * вважається, навіть якщо підпадає під шаблон: стенди можуть жити в тій самій зоні, що й панель.
 */
final class StudioInlineImages
{
    public const string DIR = 'service_post';
    private const int MAX_BYTES = 15_000_000;
    private const int TIMEOUT = 30;
    /** обкладинка понад 25 Мп — не обкладинка, а GD на ній з'їв би понад 100 МБ пам'яті при перевірці декодування */
    private const int COVER_MAX_PIXELS = 25_000_000;
    /** IMAGETYPE_* → розширення; SVG і решта не приймаються */
    private const array TYPES = [\IMAGETYPE_JPEG => 'jpg', \IMAGETYPE_PNG => 'png', \IMAGETYPE_WEBP => 'webp', \IMAGETYPE_GIF => 'gif', \IMAGETYPE_AVIF => 'avif'];
    private const string GONE = "\u{E000}studio-img-gone\u{E000}";

    /** @var array<string, ?string> url → локальна адреса (null — не скачалось) у межах одного запиту */
    private array $done = [];

    /** @var list<string>|null */
    private ?array $hosts = null;

    /**
     * @param list<string> $studioHosts параметр app.studio_hosts (рушій: lingualcloud.com; пак може перекрити)
     * @param string       $siteHosts   STUDIO_HOSTS: хости панелі сайту через кому (.env.local сайту)
     */
    public function __construct(
        #[Autowire(service: 'app.studio_image_fetcher')]
        private readonly ImageFetcher $fetcher,
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $projectDir,
        #[Autowire(param: 'app.studio_hosts')]
        private readonly array $studioHosts,
        #[Autowire(env: 'STUDIO_HOSTS')]
        private readonly string $siteHosts = '',
    ) {
    }

    /** @return list<string> шаблони хостів студії; порожні й «*.» без зони відкидаються (інакше студією став би будь-який хост) */
    private function hosts(): array
    {
        if ($this->hosts === null) {
            $all = array_map(static fn ($h): string => rtrim(strtolower(trim((string) $h)), '.'), [...$this->studioHosts, ...explode(',', $this->siteHosts)]);
            $this->hosts = array_values(array_unique(array_filter($all, static fn (string $h): bool => preg_match('/^(?:\*\.)?[a-z0-9-]+(?:\.[a-z0-9-]+)+$/', $h) === 1)));
        }

        return $this->hosts;
    }

    /**
     * @param list<string> $ownHosts хости сайту (запиту, апекс): вони й їхні піддомени — не студія
     */
    public function localize(string $html, array $ownHosts): string
    {
        $this->done = [];
        // контейнери, які зникають цілком, якщо їхня картинка не скачалась: <figure> (з підписом), потім <picture>
        foreach (['figure', 'picture'] as $box) {
            $html = preg_replace_callback('~<' . $box . '\b[^>]*>.*?</' . $box . '>~is', function (array $m) use ($ownHosts): string {
                $out = $this->rewriteTags($m[0], $ownHosts);

                return str_contains($out, self::GONE) ? self::GONE : $out;
            }, $html) ?? $html;
        }
        $html = $this->rewriteTags($html, $ownHosts);
        if (!str_contains($html, self::GONE)) {
            return $html;
        }
        $g = preg_quote(self::GONE, '~');
        // посилання, у якому була лише картинка, і абзац, у якому лишилось порожньо, — теж геть
        $html = preg_replace('~<a\b[^>]*>\s*' . $g . '\s*</a>~is', self::GONE, $html) ?? $html;
        $html = preg_replace('~<p\b[^>]*>(?:\s|&nbsp;|<br\s*/?>)*' . $g . '(?:\s|&nbsp;|<br\s*/?>|' . $g . ')*</p>\s*~is', '', $html) ?? $html;

        return str_replace(self::GONE, '', $html);
    }

    /**
     * Перша адреса студії в тексті (атрибути, посилання, просто текст) або null.
     *
     * @param list<string> $ownHosts
     */
    public function studioUrlIn(string $text, array $ownHosts): ?string
    {
        $text = html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5);
        // хост у будь-якому місці тексту, зі схемою чи без
        preg_match_all('~(?<![a-z0-9.-])((?:[a-z0-9-]+\.)+[a-z]{2,})(?![a-z0-9-])[^\s"\'<>]*~i', $text, $plain, \PREG_SET_ORDER);
        // хост після «//» у записі, який браузер зводить до справжнього (%2E, повноширинні літери)
        preg_match_all('~//(?:[^\s"\'<>/?#@]*@)?([^\s"\'<>/?#:@]+)[^\s"\'<>]*~', $text, $encoded, \PREG_SET_ORDER);
        foreach ([...$plain, ...$encoded] as $hit) {
            if ($this->isStudioHost($hit[1], $ownHosts)) {
                return $hit[0];
            }
        }

        return null;
    }

    /** @param list<string> $ownHosts */
    public function isStudioHost(string $host, array $ownHosts): bool
    {
        $host = self::normalizeHost($host);
        foreach ($ownHosts as $own) {
            $own = preg_replace('/^www\./', '', rtrim(strtolower($own), '.')) ?? $own;
            if ($own !== '' && ($host === $own || str_ends_with($host, '.' . $own))) {
                return false;
            }
        }
        foreach ($this->hosts() as $pattern) {
            if (str_starts_with($pattern, '*.') ? str_ends_with($host, substr($pattern, 1)) : $host === $pattern) {
                return true;
            }
        }

        return false;
    }

    /** Хост так, як його бачить браузер: %XX, повноширинні літери й крапки, регістр, крапка в кінці */
    private static function normalizeHost(string $host): string
    {
        $host = rawurldecode($host);
        if (preg_match('/[^\x00-\x7F]/', $host)) {
            $host = idn_to_ascii($host, \IDNA_NONTRANSITIONAL_TO_ASCII, \INTL_IDNA_VARIANT_UTS46) ?: $host;
        }

        return rtrim(strtolower($host), '.');
    }

    /** <img>/<source> у фрагменті: адреси студії → свої; картинка без жодного робочого джерела → маркер GONE */
    private function rewriteTags(string $html, array $ownHosts): string
    {
        // «>» у лапках тег не закриває; незакрита лапка — запасний варіант до першого «>»
        return preg_replace_callback('~<(?:img|source)\b(?:(?:[^<>"\']++|"[^"<]*+"|\'[^\'<]*+\')*+>|[^>]*>)~i', function (array $m) use ($ownHosts): string {
            $tag = $m[0];
            $lost = $empty = false;
            foreach (['src', 'data-src'] as $attr) {
                $url = self::attr($tag, $attr);
                if ($url === null || !$this->isStudioUrl($url, $ownHosts)) {
                    continue;
                }
                $local = $this->fetch($url, $ownHosts);
                if ($local === null) {
                    $lost = true;
                    continue;
                }
                $tag = self::setAttr($tag, $attr, $local);
            }
            foreach (['srcset', 'data-srcset'] as $attr) {
                $set = self::attr($tag, $attr);
                if ($set === null) {
                    continue;
                }
                $kept = [];
                $changed = false;
                foreach (self::srcset($set) as [$url, $descriptor]) {
                    if ($this->isStudioUrl($url, $ownHosts)) {
                        $changed = true;
                        $url = $this->fetch($url, $ownHosts);
                    }
                    if ($url !== null) {
                        $kept[] = rtrim($url . ' ' . $descriptor);
                    }
                }
                if ($changed) {
                    $tag = $kept === [] ? self::removeAttr($tag, $attr) : self::setAttr($tag, $attr, implode(', ', $kept));
                    // <source> без жодного варіанта нічого не показує і випадає; <img> живе далі, якщо є src
                    $empty = $empty || ($kept === [] && stripos($tag, '<source') === 0);
                }
            }

            if ($empty && !$lost) {
                return '';
            }

            return $lost ? self::GONE : $tag;
        }, $html) ?? $html;
    }

    private function isStudioUrl(string $url, array $ownHosts): bool
    {
        if (!preg_match('~^(?:https?:)?//([^/:?#]+)~i', trim($url), $h)) {
            return false;
        }

        return $this->isStudioHost($h[1], $ownHosts);
    }

    /**
     * Скачати картинку студії до себе; повертає /media/… або null (не https, не 200, не картинка, завелика, редирект
     * поза студію, приватна адреса)
     *
     * @param list<string> $ownHosts
     */
    private function fetch(string $raw, array $ownHosts): ?string
    {
        // панель віддає https; //host і http:// — ті самі файли; хост — у звичайному записі
        $url = preg_replace_callback('~^(?:https?:)?//([^/:?#@\\\\]+)(?=[/:?#]|$)~i', static fn (array $m): string => 'https://' . self::normalizeHost($m[1]), trim($raw)) ?? $raw;
        if (\array_key_exists($url, $this->done)) {
            return $this->done[$url];
        }

        return $this->done[$url] = $this->download($url, $ownHosts);
    }

    /** @param list<string> $ownHosts */
    private function download(string $url, array $ownHosts): ?string
    {
        $dir = $this->projectDir . '/public/media/' . self::DIR;
        $base = 'studio-' . substr(sha1($url), 0, 16);
        foreach (self::TYPES as $ext) {
            if (is_file($dir . '/' . $base . '.' . $ext)) {
                return '/media/' . self::DIR . '/' . $base . '.' . $ext;
            }
        }
        try {
            $file = $this->fetcher->fetch($url, self::MAX_BYTES, fn (string $hop): bool => $this->isFetchable($hop, $ownHosts), self::TIMEOUT);
        } catch (\Throwable) {
            return null;
        }
        try {
            $info = @getimagesize($file);
            $ext = \is_array($info) && $info[0] > 0 ? (self::TYPES[$info[2]] ?? null) : null;
            if ($ext === null || (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir))) {
                return null;
            }
            // копія, а не rename: у тимчасового файлу права 0600, вебсервер його не прочитав би; через крапковий файл —
            // паралельний запит не побачить напівзаписану картинку
            $tmp = $dir . '/.' . $base . '.' . bin2hex(random_bytes(4));
            if (!@copy($file, $tmp) || !@rename($tmp, $dir . '/' . $base . '.' . $ext)) {
                @unlink($tmp);

                return null;
            }
        } finally {
            @unlink($file);
        }

        return '/media/' . self::DIR . '/' . $base . '.' . $ext;
    }

    /**
     * Обкладинка статті (cover_url): той самий захищений шлях, що й картинки в тексті — https, порт 443, хост студії на
     * кожному хопі, без приватних адрес, до 15 МБ. Ім'я — як і до цього шляху, studio-<sha1 адреси>.jpg (розширення
     * не за вмістом): обкладинки, вже збережені на сайтах, повторна публікація не перекачує.
     *
     * @param list<string> $ownHosts хости сайту: вони й їхні піддомени — не студія
     *
     * @return string|null ім'я файлу в public/media/service_post для ServicePost::imageName; null — не скачалось
     */
    public function cover(string $url, ?string $current, array $ownHosts): ?string
    {
        $name = 'studio-' . substr(sha1($url), 0, 16) . '.jpg';
        if ($current === $name) {
            return $name;
        }
        try {
            $file = $this->fetcher->fetch($url, self::MAX_BYTES, fn (string $hop): bool => $this->isFetchable($hop, $ownHosts), self::TIMEOUT);
        } catch (\Throwable) {
            return null;
        }
        $dir = $this->projectDir . '/public/media/' . self::DIR;
        try {
            $info = @getimagesize($file);
            if (!\is_array($info) || $info[0] <= 0 || $info[1] <= 0 || !isset(self::TYPES[$info[2]])
                || $info[0] * $info[1] > self::COVER_MAX_PIXELS || !self::decodes($file)
                || (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir))) {
                return null;
            }
            $tmp = $dir . '/.' . $name . '.' . bin2hex(random_bytes(4));
            if (!@copy($file, $tmp) || !@rename($tmp, $dir . '/' . $name)) {
                @unlink($tmp);

                return null;
            }
        } finally {
            @unlink($file);
        }

        return $name;
    }

    /**
     * Пікселі справді декодуються: обрізаний файл з цілим заголовком getimagesize пропускає, а битою обкладинкою
     * не можна замінити добру (старий шлях відкидав такі через imagecreatefromstring). Розмір перевірено до виклику —
     * COVER_MAX_PIXELS тримає пам'ять GD в межах.
     */
    private static function decodes(string $file): bool
    {
        $bin = @file_get_contents($file);
        $im = \is_string($bin) && $bin !== '' ? @imagecreatefromstring($bin) : false;
        unset($bin);
        if ($im === false) {
            return false;
        }
        unset($im);

        return true;
    }

    /**
     * Чи можна йти по картинку на цю адресу — перша вона чи з редиректу.
     *
     * @param list<string> $ownHosts
     */
    private function isFetchable(string $url, array $ownHosts): bool
    {
        $p = parse_url($url) ?: [];
        $host = (string) ($p['host'] ?? '');

        return strtolower((string) ($p['scheme'] ?? '')) === 'https' && !isset($p['user']) && !isset($p['pass'])
            && ($p['port'] ?? 443) === 443 && preg_match('/^[a-z0-9.-]+$/i', $host) === 1 && $this->isStudioHost($host, $ownHosts);
    }

    /**
     * Варіанти srcset за правилами HTML: адреса — до пробілу (кома всередині — її частина), далі дескриптор до коми.
     *
     * @return list<array{0: string, 1: string}> адреса, дескриптор ('' — нема)
     */
    private static function srcset(string $value): array
    {
        preg_match_all('~[\s,]*+(\S*[^\s,])(?:,+|\s+([^,]*)(?:,|$)|$)~', $value, $m, \PREG_SET_ORDER);

        return array_map(static fn (array $c): array => [$c[1], trim($c[2] ?? '')], $m);
    }

    /** Значення атрибута без HTML-сутностей */
    private static function attr(string $tag, string $name): ?string
    {
        if (!preg_match('~\s' . preg_quote($name, '~') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))~i', $tag, $m)) {
            return null;
        }

        return html_entity_decode(($m[3] ?? '') !== '' ? $m[3] : (($m[2] ?? '') !== '' ? $m[2] : $m[1]), \ENT_QUOTES | \ENT_HTML5);
    }

    private static function setAttr(string $tag, string $name, string $value): string
    {
        $v = htmlspecialchars($value, \ENT_QUOTES);

        return preg_replace_callback('~(\s)' . preg_quote($name, '~') . '\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>"\']+)~i', static fn (array $m): string => $m[1] . $name . '="' . $v . '"', $tag, 1) ?? $tag;
    }

    private static function removeAttr(string $tag, string $name): string
    {
        return preg_replace('~\s' . preg_quote($name, '~') . '\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>"\']+)~i', '', $tag, 1) ?? $tag;
    }
}
