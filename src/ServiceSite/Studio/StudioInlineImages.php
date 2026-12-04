<?php

// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

declare(strict_types=1);

namespace App\ServiceSite\Studio;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Картинки з адресою content-studio в тексті статті, що прийшла в приймач (/api/studio): на сайті клієнта не може бути
 * хотлінків на панель. Кожен <img>/<source> (src, srcset, data-src, data-srcset) з хоста студії качається в
 * public/media/service_post/studio-<sha1(url)[0:16]>.<розширення за вмістом> (той самий каталог, що й обкладинки
 * приймача) і переписується на /media/service_post/…; файл уже є — повторно не качається. Не скачалось — картинка
 * зникає: разом із <figure> (і підписом) чи <picture>, інакше сам <img> і абзац, що лишився порожнім; невдалий варіант
 * srcset просто випадає. studioUrlIn() — запобіжник: адреса студії, що лишилась у тексті (посилання теж).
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
        #[Autowire(service: 'app.studio_http_client')]
        private readonly HttpClientInterface $http,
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
        if ($text === '' || !preg_match_all('~(?<![a-z0-9.-])((?:[a-z0-9-]+\.)+[a-z]{2,})(?![a-z0-9-])[^\s"\'<>]*~i', html_entity_decode($text, \ENT_QUOTES | \ENT_HTML5), $m, \PREG_SET_ORDER)) {
            return null;
        }
        foreach ($m as $hit) {
            if ($this->isStudioHost($hit[1], $ownHosts)) {
                return $hit[0];
            }
        }

        return null;
    }

    /** @param list<string> $ownHosts */
    public function isStudioHost(string $host, array $ownHosts): bool
    {
        $host = rtrim(strtolower($host), '.');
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

    /** <img>/<source> у фрагменті: адреси студії → свої; картинка без жодного робочого джерела → маркер GONE */
    private function rewriteTags(string $html, array $ownHosts): string
    {
        return preg_replace_callback('~<(?:img|source)\b[^>]*>~i', function (array $m) use ($ownHosts): string {
            $tag = $m[0];
            $lost = false;
            foreach (['src', 'data-src'] as $attr) {
                $url = self::attr($tag, $attr);
                if ($url === null || !$this->isStudioUrl($url, $ownHosts)) {
                    continue;
                }
                $local = $this->fetch($url);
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
                foreach (array_filter(array_map('trim', explode(',', $set))) as $candidate) {
                    $parts = preg_split('/\s+/', $candidate, 2) ?: [$candidate];
                    if (!$this->isStudioUrl($parts[0], $ownHosts)) {
                        $kept[] = $candidate;
                        continue;
                    }
                    $changed = true;
                    $local = $this->fetch($parts[0]);
                    if ($local !== null) {
                        $kept[] = $local . (isset($parts[1]) ? ' ' . $parts[1] : '');
                    }
                }
                if ($changed) {
                    $tag = $kept === [] ? self::removeAttr($tag, $attr) : self::setAttr($tag, $attr, implode(', ', $kept));
                    // <source> без жодного варіанта нічого не показує; <img> живе далі, якщо є src
                    $lost = $lost || ($kept === [] && stripos($tag, '<source') === 0);
                }
            }

            return $lost ? self::GONE : $tag;
        }, $html) ?? $html;
    }

    private function isStudioUrl(string $url, array $ownHosts): bool
    {
        $url = trim(html_entity_decode($url, \ENT_QUOTES | \ENT_HTML5));
        if (!preg_match('~^(?:https?:)?//([^/:?#]+)~i', $url, $h)) {
            return false;
        }

        return $this->isStudioHost($h[1], $ownHosts);
    }

    /** Скачати картинку студії до себе; повертає /media/… або null (не https, не 200, не картинка, завелика) */
    private function fetch(string $raw): ?string
    {
        $url = trim(html_entity_decode($raw, \ENT_QUOTES | \ENT_HTML5));
        // панель віддає https; //host і http:// — ті самі файли
        $url = preg_replace('~^(?:https?:)?//~i', 'https://', $url) ?? $url;
        if (\array_key_exists($url, $this->done)) {
            return $this->done[$url];
        }
        $p = parse_url($url) ?: [];
        if (($p['scheme'] ?? '') !== 'https' || isset($p['user']) || isset($p['pass'])) {
            return $this->done[$url] = null;
        }
        $dir = $this->projectDir . '/public/media/' . self::DIR;
        $base = 'studio-' . substr(sha1($url), 0, 16);
        foreach (self::TYPES as $ext) {
            if (is_file($dir . '/' . $base . '.' . $ext)) {
                return $this->done[$url] = '/media/' . self::DIR . '/' . $base . '.' . $ext;
            }
        }
        try {
            $response = $this->http->request('GET', $url, ['timeout' => self::TIMEOUT, 'max_duration' => self::TIMEOUT * 2, 'max_redirects' => 3]);
            if ($response->getStatusCode() !== 200 || (int) ($response->getHeaders(false)['content-length'][0] ?? 0) > self::MAX_BYTES) {
                $response->cancel();

                return $this->done[$url] = null;
            }
            $bin = $response->getContent(false);
        } catch (\Throwable) {
            return $this->done[$url] = null;
        }
        $info = \strlen($bin) <= self::MAX_BYTES ? @getimagesizefromstring($bin) : false;
        $ext = \is_array($info) && ($info[0] ?? 0) > 0 ? (self::TYPES[$info[2]] ?? null) : null;
        if ($ext === null) {
            return $this->done[$url] = null;
        }
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return $this->done[$url] = null;
        }
        // через тимчасовий файл: паралельний запит не побачить напівзаписану картинку
        $tmp = $dir . '/.' . $base . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $bin) !== \strlen($bin) || !@rename($tmp, $dir . '/' . $base . '.' . $ext)) {
            @unlink($tmp);

            return $this->done[$url] = null;
        }

        return $this->done[$url] = '/media/' . self::DIR . '/' . $base . '.' . $ext;
    }

    private static function attr(string $tag, string $name): ?string
    {
        if (!preg_match('~\s' . preg_quote($name, '~') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>"\']+))~i', $tag, $m)) {
            return null;
        }

        return ($m[3] ?? '') !== '' ? $m[3] : (($m[2] ?? '') !== '' ? $m[2] : $m[1]);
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
