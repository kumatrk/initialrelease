<?php

declare(strict_types=1);

namespace SimpleKuma\Enrichment;

use Jaybizzle\CrawlerDetect\CrawlerDetect;

/**
 * Write-path bot / crawler classification.
 *
 * Designed for the redirect hot path: reuses Matomo bot flags from DeviceDetector
 * (already parsed), then optionally runs Crawler-Detect once if still needed.
 * Fail-open: missing libraries never break redirects.
 */
class BotDetector
{
    public const CLASS_HUMAN = 'human';
    public const CLASS_KNOWN_BOT = 'known_bot';
    public const CLASS_SUSPECTED_BOT = 'suspected_bot';

    /** @var CrawlerDetect|null|false false = unavailable */
    private static $crawlerDetect = null;

    /** @var array<string, array<string, mixed>> */
    private static array $uaCache = [];

    /**
     * @param array{
     *   enabled?: bool,
     *   exclude_known?: bool,
     *   exclude_suspected?: bool,
     *   check_headers?: bool,
     *   check_chrome_fingerprint?: bool,
     *   headers_available?: bool,
     *   request_headers?: array<string, string>
     * } $options
     * @param array<string, mixed>|null $deviceData Result from DeviceDetector::getAll() when already available
     * @return array{
     *   classification: string,
     *   name: ?string,
     *   category: ?string,
     *   reasons: list<string>,
     *   exclude_from_stats: bool
     * }
     */
    public static function detect(?string $ua, ?array $deviceData = null, array $options = []): array
    {
        $enabled = $options['enabled'] ?? true;
        $excludeKnown = $options['exclude_known'] ?? true;
        $excludeSuspected = $options['exclude_suspected'] ?? false;
        // Off by default: missing Accept headers are common on real XHR/mobile WebViews
        $checkHeaders = $options['check_headers'] ?? false;
        // On by default for origin clicks: Chrome UA with no Client Hints / Sec-Fetch.
        // Edge ingest must pass headers_available=false (server-to-server POST is not the browser).
        $checkChromeFp = $options['check_chrome_fingerprint'] ?? true;
        $headersAvailable = $options['headers_available'] ?? true;

        $human = [
            'classification' => self::CLASS_HUMAN,
            'name' => null,
            'category' => null,
            'reasons' => [],
            'exclude_from_stats' => false,
        ];

        if (!$enabled) {
            return $human;
        }

        $headerBag = self::resolveRequestHeaders($options);
        $uaKey = md5(
            ($ua ?? '') . '|'
            . ($excludeKnown ? '1' : '0') . '|'
            . ($excludeSuspected ? '1' : '0') . '|'
            . ($checkHeaders ? '1' : '0') . '|'
            . ($checkChromeFp ? '1' : '0') . '|'
            . ($headersAvailable ? '1' : '0') . '|'
            . md5(json_encode($headerBag) ?: '')
        );
        if (isset(self::$uaCache[$uaKey])) {
            return self::$uaCache[$uaKey];
        }

        $reasons = [];
        $name = null;
        $category = null;
        $classification = self::CLASS_HUMAN;

        $uaTrimmed = trim((string) $ua);
        if ($uaTrimmed === '') {
            $classification = self::CLASS_KNOWN_BOT;
            $name = 'Empty User-Agent';
            $category = 'Unknown Automation';
            $reasons[] = 'empty_ua';
        }

        // Meta preview / ads crawlers (existing product rule; cheap stripos)
        if ($classification === self::CLASS_HUMAN && \SimpleKuma\Stats\CampaignStatsExpressions::isFacebookCrawlerUa($uaTrimmed)) {
            $classification = self::CLASS_KNOWN_BOT;
            $name = 'Meta Crawler';
            $category = 'Social Preview';
            $reasons[] = 'meta_crawler_ua';
        }

        // Reuse Matomo parse result when provided (zero extra parse cost)
        if ($classification === self::CLASS_HUMAN && is_array($deviceData) && !empty($deviceData['is_bot'])) {
            $classification = self::CLASS_KNOWN_BOT;
            $name = isset($deviceData['bot_name']) && $deviceData['bot_name'] !== ''
                ? (string) $deviceData['bot_name']
                : 'Bot';
            $category = self::normalizeCategory(
                isset($deviceData['bot_category']) ? (string) $deviceData['bot_category'] : null
            );
            $reasons[] = 'matomo_is_bot';
        }

        // Crawler-Detect only if still not classified (one preg against crawler list)
        if ($classification === self::CLASS_HUMAN && $uaTrimmed !== '') {
            $cd = self::crawlerDetect();
            if ($cd !== null) {
                try {
                    if ($cd->isCrawler($uaTrimmed)) {
                        $classification = self::CLASS_KNOWN_BOT;
                        $match = $cd->getMatches();
                        $name = is_string($match) && $match !== '' ? $match : 'Crawler';
                        $category = self::guessCategoryFromName($name);
                        $reasons[] = 'crawler_detect';
                    }
                } catch (\Throwable $e) {
                    // Fail-open: never break redirects
                }
            }
        }

        // Chrome header fingerprint (origin browser requests only).
        // High-confidence → known_bot (still only excludes from stats when exclude_known is on).
        // Soft signals → suspected_bot (default: do not exclude / do not BotRoute-block).
        // Skip when there is no HTTP request context (CLI / Edge ingest / unit tests without headers).
        if (
            $classification === self::CLASS_HUMAN
            && $checkChromeFp
            && $headersAvailable
            && self::hasHttpRequestContext($headerBag)
        ) {
            $fp = self::evaluateChromeFingerprint($uaTrimmed, $headerBag);
            if ($fp['level'] === 'bot') {
                $classification = self::CLASS_KNOWN_BOT;
                $name = $name ?? 'Chrome Header Mismatch';
                $category = $category ?? 'Browser Automation';
                foreach ($fp['reasons'] as $r) {
                    $reasons[] = $r;
                }
            } elseif ($fp['level'] === 'suspicious') {
                $classification = self::CLASS_SUSPECTED_BOT;
                $name = $name ?? 'Suspicious Browser';
                $category = $category ?? 'Unknown Automation';
                foreach ($fp['reasons'] as $r) {
                    $reasons[] = $r;
                }
            }
        }

        // Cheap header heuristics → suspected only (never default-exclude)
        if ($classification === self::CLASS_HUMAN && $checkHeaders && $headersAvailable) {
            $method = strtoupper((string) ($headerBag['REQUEST_METHOD'] ?? $_SERVER['REQUEST_METHOD'] ?? 'GET'));
            if ($method === 'HEAD') {
                $classification = self::CLASS_SUSPECTED_BOT;
                $name = $name ?? 'HEAD Request';
                $category = $category ?? 'Unknown Automation';
                $reasons[] = 'head_request';
            }
            $accept = $headerBag['HTTP_ACCEPT'] ?? ($_SERVER['HTTP_ACCEPT'] ?? null);
            if ($accept === null || trim((string) $accept) === '') {
                if ($classification === self::CLASS_HUMAN) {
                    $classification = self::CLASS_SUSPECTED_BOT;
                    $name = $name ?? 'Missing Accept';
                    $category = $category ?? 'Unknown Automation';
                }
                $reasons[] = 'missing_accept';
            }
            $acceptLang = $headerBag['HTTP_ACCEPT_LANGUAGE'] ?? ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null);
            if ($acceptLang === null || trim((string) $acceptLang) === '') {
                if ($classification === self::CLASS_HUMAN) {
                    $classification = self::CLASS_SUSPECTED_BOT;
                    $name = $name ?? 'Missing Accept-Language';
                    $category = $category ?? 'Unknown Automation';
                }
                $reasons[] = 'missing_accept_language';
            }
        }

        $exclude = false;
        if ($classification === self::CLASS_KNOWN_BOT && $excludeKnown) {
            $exclude = true;
        } elseif ($classification === self::CLASS_SUSPECTED_BOT && $excludeSuspected) {
            $exclude = true;
        }

        $result = [
            'classification' => $classification,
            'name' => $name,
            'category' => $category,
            'reasons' => $reasons,
            'exclude_from_stats' => $exclude,
        ];

        self::$uaCache[$uaKey] = $result;

        return $result;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, string>
     */
    private static function resolveRequestHeaders(array $options): array
    {
        if (isset($options['request_headers']) && is_array($options['request_headers'])) {
            $out = [];
            foreach ($options['request_headers'] as $k => $v) {
                if (is_string($k) && (is_string($v) || is_numeric($v))) {
                    $out[$k] = (string) $v;
                }
            }

            return $out;
        }

        $keys = [
            'REQUEST_METHOD',
            'SERVER_PROTOCOL',
            'HTTP_ACCEPT',
            'HTTP_ACCEPT_LANGUAGE',
            'HTTP_SEC_CH_UA',
            'HTTP_SEC_CH_UA_MOBILE',
            'HTTP_SEC_CH_UA_PLATFORM',
            'HTTP_SEC_FETCH_SITE',
            'HTTP_SEC_FETCH_MODE',
            'HTTP_SEC_FETCH_DEST',
            'HTTP_SEC_FETCH_USER',
        ];
        $out = [];
        foreach ($keys as $key) {
            if (isset($_SERVER[$key]) && is_scalar($_SERVER[$key])) {
                $out[$key] = (string) $_SERVER[$key];
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $headers
     */
    private static function hasHttpRequestContext(array $headers): bool
    {
        if (isset($headers['REQUEST_METHOD']) || isset($headers['SERVER_PROTOCOL'])) {
            return true;
        }
        foreach ($headers as $key => $_) {
            if (str_starts_with((string) $key, 'HTTP_')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Chrome-like UA without modern Client Hints / Sec-Fetch → high-confidence bot.
     * Soft signals (HTTP/1.1, very old Chrome) → suspicious only.
     *
     * @param array<string, string> $headers
     * @return array{level: 'none'|'bot'|'suspicious', reasons: list<string>}
     */
    public static function evaluateChromeFingerprint(string $ua, array $headers): array
    {
        $reasons = [];
        if ($ua === '' || !self::looksLikeChromeUa($ua)) {
            return ['level' => 'none', 'reasons' => []];
        }

        $secChUa = trim($headers['HTTP_SEC_CH_UA'] ?? '');
        $secFetchSite = trim($headers['HTTP_SEC_FETCH_SITE'] ?? '');
        $secFetchMode = trim($headers['HTTP_SEC_FETCH_MODE'] ?? '');
        $secFetchDest = strtolower(trim($headers['HTTP_SEC_FETCH_DEST'] ?? ''));

        if ($secFetchDest === 'iframe') {
            $reasons[] = 'sec_fetch_dest_iframe';
        }
        if ($secChUa === '' && $secFetchSite === '' && $secFetchMode === '') {
            $reasons[] = 'chrome_missing_client_hints';
            $reasons[] = 'chrome_missing_sec_fetch';
        } elseif ($secChUa === '') {
            $reasons[] = 'chrome_missing_client_hints';
        } elseif ($secFetchSite === '' && $secFetchMode === '') {
            $reasons[] = 'chrome_missing_sec_fetch';
        }

        if ($reasons !== []) {
            // High-confidence set from the bot-lab writeup (near-zero human FP).
            $botReasons = array_values(array_filter(
                $reasons,
                static fn (string $r): bool => in_array($r, [
                    'chrome_missing_client_hints',
                    'chrome_missing_sec_fetch',
                    'sec_fetch_dest_iframe',
                ], true)
            ));
            // Require the strong combo (both missing) or iframe — not CH-only alone.
            $strong = in_array('sec_fetch_dest_iframe', $botReasons, true)
                || (
                    in_array('chrome_missing_client_hints', $botReasons, true)
                    && in_array('chrome_missing_sec_fetch', $botReasons, true)
                );
            if ($strong) {
                return ['level' => 'bot', 'reasons' => $botReasons];
            }
        }

        $soft = [];
        $protocol = strtoupper(trim($headers['SERVER_PROTOCOL'] ?? ''));
        if ($protocol === 'HTTP/1.0' || $protocol === 'HTTP/1.1') {
            $soft[] = 'http_1_x';
        }
        if (preg_match('/(?:Chrome|CriOS)\/(\d+)/i', $ua, $m) === 1) {
            $major = (int) $m[1];
            if ($major > 0 && $major < 140) {
                $soft[] = 'chrome_major_below_140';
            }
        }
        if ($soft !== []) {
            return ['level' => 'suspicious', 'reasons' => $soft];
        }

        return ['level' => 'none', 'reasons' => []];
    }

    private static function looksLikeChromeUa(string $ua): bool
    {
        if (!preg_match('/Chrome\/\d+/i', $ua) && !preg_match('/CriOS\/\d+/i', $ua)) {
            return false;
        }
        // Skip clearly non-browser Chrome tokens already covered by crawler lists when possible.
        if (preg_match('/HeadlessChrome|PhantomJS|Selenium|Puppeteer|Playwright/i', $ua) === 1) {
            return true;
        }

        return true;
    }

    /**
     * Compact payload for clicks.extra_json.bot
     *
     * @param array<string, mixed> $detection
     * @return array<string, mixed>
     */
    public static function toExtraJson(array $detection): array
    {
        return [
            'classification' => $detection['classification'] ?? self::CLASS_HUMAN,
            'name' => $detection['name'] ?? null,
            'category' => $detection['category'] ?? null,
            'reasons' => array_values($detection['reasons'] ?? []),
            'exclude_from_stats' => !empty($detection['exclude_from_stats']),
        ];
    }

    private static function crawlerDetect(): ?CrawlerDetect
    {
        if (self::$crawlerDetect === false) {
            return null;
        }
        if (self::$crawlerDetect instanceof CrawlerDetect) {
            return self::$crawlerDetect;
        }
        if (!class_exists(CrawlerDetect::class)) {
            self::$crawlerDetect = false;
            return null;
        }
        try {
            self::$crawlerDetect = new CrawlerDetect();
            return self::$crawlerDetect;
        } catch (\Throwable $e) {
            self::$crawlerDetect = false;
            return null;
        }
    }

    private static function normalizeCategory(?string $category): string
    {
        if ($category === null || $category === '') {
            return 'Unknown Automation';
        }

        $lower = strtolower($category);
        if (str_contains($lower, 'search')) {
            return 'Search Engine';
        }
        if (str_contains($lower, 'social') || str_contains($lower, 'feed')) {
            return 'Social Preview';
        }
        if (str_contains($lower, 'email') || str_contains($lower, 'security')) {
            return 'Email Security';
        }
        if (str_contains($lower, 'seo')) {
            return 'SEO Crawler';
        }
        if (str_contains($lower, 'monitor') || str_contains($lower, 'uptime') || str_contains($lower, 'check')) {
            return 'Monitoring';
        }
        if (str_contains($lower, 'scrap') || str_contains($lower, 'automat') || str_contains($lower, 'library')) {
            return 'Browser Automation';
        }

        return $category;
    }

    private static function guessCategoryFromName(string $name): string
    {
        return self::normalizeCategory($name);
    }

    /** Clear per-request UA cache (tests / long-running workers). */
    public static function clearCache(): void
    {
        self::$uaCache = [];
    }
}
