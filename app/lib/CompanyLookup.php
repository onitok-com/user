<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\User;

use PDO;
use RuntimeException;

/**
 * NIP / VAT-UE / KRS company lookup with EU VIES, MF Biała Lista, VATComply, KRS Open API,
 * SQLite response cache, and IP rate limiting.
 */
final class CompanyLookup
{
    public const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR',
        'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL',
        'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    ];

    private const CACHE_TTL_FOUND = 86400; // 24h
    private const CACHE_TTL_MISS = 300;    // 5m
    private const RATE_WINDOW_SECONDS = 300;
    private const RATE_MAX_UPSTREAM = 25;

    private const DEFAULT_VIES_TPL = 'https://ec.europa.eu/taxation_customs/vies/rest-api/ms/{country}/vat/{number}';
    private const DEFAULT_MF_TPL = 'https://wykazpodatnikowvat.mf.gov.pl/api/search/nip/{nip}?date={date}';
    private const DEFAULT_VATCOMPLY_TPL = 'https://api.vatcomply.com/vat?vat_number={vat_id}';
    private const DEFAULT_KRS_TPL = 'https://api-krs.ms.gov.pl/api/krs/OdpisAktualny/{krs}?rejestr={registry}&format=json';

    public static function isValidPolishNip(string $digits): bool
    {
        if (preg_match('/^\d{10}$/', $digits) !== 1) {
            return false;
        }
        $weights = [6, 5, 7, 2, 3, 4, 5, 6, 7];
        $sum = 0;
        for ($i = 0; $i < 9; $i++) {
            $sum += ((int)$digits[$i]) * $weights[$i];
        }
        $mod = $sum % 11;
        return $mod !== 10 && $mod === (int)$digits[9];
    }

    public static function normalizeAddress(string $raw): string
    {
        $clean = trim(str_replace(["\r\n", "\r", "\n", "\t"], ', ', $raw));
        $clean = (string)preg_replace('/\s*,\s*/', ', ', $clean);
        $clean = (string)preg_replace('/\s{2,}/', ' ', $clean);
        $clean = trim($clean, " \t\n\r\0\x0B,");
        if ($clean === '' || $clean === '---' || $clean === '-') {
            return '';
        }
        return $clean;
    }

    public static function suggestTenantSlug(string $companyName): string
    {
        $name = trim($companyName);
        if ($name === '' || $name === '---') {
            return '';
        }
        $map = [
            'ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z',
            'Ą' => 'a', 'Ć' => 'c', 'Ę' => 'e', 'Ł' => 'l', 'Ń' => 'n', 'Ó' => 'o', 'Ś' => 's', 'Ź' => 'z', 'Ż' => 'z',
            'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'Ä' => 'a', 'Ö' => 'o', 'Ü' => 'u',
            'á' => 'a', 'č' => 'c', 'ď' => 'd', 'é' => 'e', 'ě' => 'e', 'í' => 'i', 'ň' => 'n', 'ř' => 'r', 'š' => 's', 'ť' => 't', 'ú' => 'u', 'ů' => 'u', 'ý' => 'y', 'ž' => 'z',
            'Á' => 'a', 'Č' => 'c', 'Ď' => 'd', 'É' => 'e', 'Ě' => 'e', 'Í' => 'i', 'Ň' => 'n', 'Ř' => 'r', 'Š' => 's', 'Ť' => 't', 'Ú' => 'u', 'Ů' => 'u', 'Ý' => 'y', 'Ž' => 'z',
            'à' => 'a', 'â' => 'a', 'ç' => 'c', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'û' => 'u',
        ];
        $ascii = mb_strtolower(strtr($name, $map), 'UTF-8');
        $ascii = (string)preg_replace(
            '/\b(spolka\s+z\s+ograniczona\s+odpowiedzialnoscia|sp\.\s*z\s*o\.\s*o\.|sp\s+z\s+o\s+o|spolka\s+akcyjna|s\.?\s*a\.?|sp\.?\s*k\.?|sp\.?\s*j\.?|gmbh|limited|ltd\.?|inc\.?|a\.?\s*s\.?|b\.?\s*v\.?|s\.?\s*r\.?\s*o\.?|sas|sarl|sp)\b/u',
            ' ',
            $ascii
        );
        $slug = (string)preg_replace('/[^a-z0-9]+/', '-', $ascii);
        $slug = trim($slug, '-');
        if ($slug === '') {
            return '';
        }
        $slug = rtrim(substr($slug, 0, 32), '-');
        return $slug !== '' ? ($slug . '.onitok.local') : '';
    }

    public static function normalizeIdentifier(string $raw, string $countryHint = ''): array
    {
        $stripped = trim((string)preg_replace('/^(NIP|VAT)\s*:\s*/i', '', trim($raw)));
        $clean = strtoupper((string)preg_replace('/[\s.-]+/', '', $stripped));
        $hint = strtoupper(trim($countryHint));

        if ($clean === '') {
            throw new RuntimeException('Podaj numer NIP (10 cyfr), VAT-UE (np. PL..., DE..., CZ...) lub KRS.', 422);
        }

        if (preg_match('/^KRS(\d{10})$/', $clean, $m) === 1) {
            return [
                'type' => 'krs',
                'country' => 'PL',
                'vies_country' => 'PL',
                'number' => $m[1],
                'vat_id' => '',
                'nip' => '',
                'krs' => $m[1],
                'cache_key' => 'KRS:' . $m[1],
            ];
        }

        if (preg_match('/^(AT|BE|BG|HR|CY|CZ|DK|EE|FI|FR|DE|GR|EL|HU|IE|IT|LV|LT|LU|MT|NL|PL|PT|RO|SK|SI|ES|SE)([A-Z0-9]{6,14})$/', $clean, $m) === 1) {
            $iso = $m[1] === 'EL' ? 'GR' : $m[1];
            $viesCountry = $iso === 'GR' ? 'EL' : $iso;
            $num = $m[2];
            if ($iso === 'PL' && !self::isValidPolishNip($num)) {
                throw new RuntimeException('Nieprawidłowa suma kontrolna polskiego numeru NIP.', 422);
            }
            return [
                'type' => 'vat',
                'country' => $iso,
                'vies_country' => $viesCountry,
                'number' => $num,
                'vat_id' => $viesCountry . $num,
                'nip' => $iso === 'PL' ? $num : '',
                'krs' => '',
                'cache_key' => 'VAT:' . $viesCountry . ':' . $num,
            ];
        }

        if (preg_match('/^\d{10}$/', $clean) === 1 && ($hint === '' || $hint === 'PL')) {
            if (!self::isValidPolishNip($clean)) {
                throw new RuntimeException('Nieprawidłowa suma kontrolna polskiego numeru NIP.', 422);
            }
            return [
                'type' => 'vat',
                'country' => 'PL',
                'vies_country' => 'PL',
                'number' => $clean,
                'vat_id' => 'PL' . $clean,
                'nip' => $clean,
                'krs' => '',
                'cache_key' => 'VAT:PL:' . $clean,
            ];
        }

        if (in_array($hint, self::EU_COUNTRIES, true) && $hint !== 'PL' && preg_match('/^[A-Z0-9]{6,14}$/', $clean) === 1) {
            $viesCountry = $hint === 'GR' ? 'EL' : $hint;
            return [
                'type' => 'vat',
                'country' => $hint,
                'vies_country' => $viesCountry,
                'number' => $clean,
                'vat_id' => $viesCountry . $clean,
                'nip' => '',
                'krs' => '',
                'cache_key' => 'VAT:' . $viesCountry . ':' . $clean,
            ];
        }

        throw new RuntimeException('Podaj poprawny NIP (10 cyfr), numer VAT-UE z prefiksem kraju (np. PL..., DE..., CZ...) lub KRS (KRS0000...).', 422);
    }

    public static function lookup(array $cfg, string $rawIdentifier, string $countryHint = '', string $clientIp = '127.0.0.1'): array
    {
        $id = self::normalizeIdentifier($rawIdentifier, $countryHint);
        $pdo = self::openDb((string)($cfg['db_path'] ?? ''));

        $cached = self::readCache($pdo, $id['cache_key']);
        if ($cached !== null) {
            $cached['cached'] = true;
            return $cached;
        }

        $allowLoopback = !empty($cfg['allow_loopback']);
        if (!$allowLoopback) {
            self::enforceRateLimit($pdo, $clientIp);
        }

        $templates = is_array($cfg['company_lookup'] ?? null) ? $cfg['company_lookup'] : [];
        if ($id['type'] === 'krs') {
            $result = self::lookupKrs($id, $templates, $allowLoopback);
        } else {
            $result = self::lookupViaCentralRouter($cfg, $id, $allowLoopback)
                ?? self::lookupVat($id, $templates, $allowLoopback);
        }

        $ttl = !empty($result['found']) ? self::CACHE_TTL_FOUND : self::CACHE_TTL_MISS;
        self::writeCache($pdo, $id['cache_key'], $result, $ttl);
        $result['cached'] = false;
        return $result;
    }

    private static function openDb(string $dbPath): PDO
    {
        if ($dbPath === '') {
            throw new RuntimeException('Brak skonfigurowanej ścieżki bazy cache.', 500);
        }
        $dir = dirname($dbPath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Nie można utworzyć katalogu bazy danych.', 500);
        }
        $pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $pdo->exec('PRAGMA journal_mode = WAL');
        $pdo->exec('PRAGMA busy_timeout = 5000');
        $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS company_cache (
    cache_key TEXT PRIMARY KEY,
    payload_json TEXT NOT NULL,
    expires_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS company_rate_limit (
    ip_hash TEXT NOT NULL,
    ts INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS idx_company_rate_ip_ts ON company_rate_limit (ip_hash, ts);
SQL);
        return $pdo;
    }

    private static function readCache(PDO $pdo, string $cacheKey): ?array
    {
        $stmt = $pdo->prepare('SELECT payload_json, expires_at FROM company_cache WHERE cache_key = :k LIMIT 1');
        $stmt->execute([':k' => $cacheKey]);
        $row = $stmt->fetch();
        if (!is_array($row) || (int)$row['expires_at'] <= time()) {
            return null;
        }
        $decoded = json_decode((string)$row['payload_json'], true);
        return is_array($decoded) ? $decoded : null;
    }

    private static function writeCache(PDO $pdo, string $cacheKey, array $payload, int $ttl): void
    {
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($json)) {
            return;
        }
        $stmt = $pdo->prepare(<<<SQL
INSERT INTO company_cache (cache_key, payload_json, expires_at)
VALUES (:k, :p, :exp)
ON CONFLICT(cache_key) DO UPDATE SET payload_json = excluded.payload_json, expires_at = excluded.expires_at
SQL);
        $stmt->execute([
            ':k' => $cacheKey,
            ':p' => $json,
            ':exp' => time() + max(30, $ttl),
        ]);
    }

    private static function enforceRateLimit(PDO $pdo, string $clientIp): void
    {
        $now = time();
        $cutoff = $now - self::RATE_WINDOW_SECONDS;
        $ipHash = hash('sha256', trim($clientIp) ?: 'unknown');

        $pdo->prepare('DELETE FROM company_rate_limit WHERE ts < :cutoff')->execute([':cutoff' => $cutoff]);
        $stmt = $pdo->prepare('SELECT COUNT(*) AS cnt FROM company_rate_limit WHERE ip_hash = :ip AND ts >= :cutoff');
        $stmt->execute([':ip' => $ipHash, ':cutoff' => $cutoff]);
        $cnt = (int)($stmt->fetch()['cnt'] ?? 0);
        if ($cnt >= self::RATE_MAX_UPSTREAM) {
            throw new RuntimeException('Przekroczono limit zapytań do rejestrów firm. Odczekaj chwilę przed kolejnym sprawdzeniem.', 429);
        }
        $pdo->prepare('INSERT INTO company_rate_limit (ip_hash, ts) VALUES (:ip, :ts)')->execute([
            ':ip' => $ipHash,
            ':ts' => $now,
        ]);
    }

    private static function lookupViaCentralRouter(array $cfg, array $id, bool $allowLoopback): ?array
    {
        $apiUrl = rtrim((string)($cfg['router_api_url'] ?? ''), '/');
        $channelId = (string)($cfg['router_channel_id'] ?? 'user-onitok-com');
        $secret = (string)($cfg['router_channel_secret'] ?? '');
        if ($apiUrl === '' || $secret === '' || !extension_loaded('curl')) {
            return null;
        }
        $target = $apiUrl . '/api.php?op=company/lookup';
        $parts = parse_url($target);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if ($scheme !== 'https' && !($allowLoopback && $isLoop && $scheme === 'http')) {
            return null;
        }

        $body = json_encode([
            'nip' => $id['country'] === 'PL' ? $id['number'] : $id['vat_id'],
            'country' => $id['country'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
        $ts = (string)time();
        $sig = hash_hmac('sha256', $ts . '.' . $body, $secret);

        $ch = curl_init($target);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 7,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => $allowLoopback ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json; charset=utf-8',
                'Accept: application/json',
                'X-Channel-Id: ' . $channelId,
                'X-Router-Timestamp: ' . $ts,
                'X-Router-Signature: ' . $sig,
            ],
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if ($code === 422 && is_array($decoded) && !empty($decoded['error'])) {
            throw new RuntimeException((string)$decoded['error'], 422);
        }
        if ($code === 404) {
            $errMsg = is_array($decoded) && !empty($decoded['error'])
                ? (string)$decoded['error']
                : ('Nie znaleziono firmy dla ' . ($id['vat_id'] ?: $id['number']) . '. Sprawdź numer lub wpisz dane ręcznie.');
            return self::buildResponse($id, false, false, false, 'api.prototypowanie.pl', $errMsg, ['vat_status' => 'NOT_FOUND']);
        }
        if ($code < 200 || $code >= 300 || !is_array($decoded) || empty($decoded['ok']) || !is_array($decoded['company'] ?? null)) {
            return null;
        }

        $comp = $decoded['company'];
        $src = (string)($comp['source'] ?? 'api.prototypowanie.pl');
        $found = !empty($comp['found']);
        $valid = !empty($comp['valid']);
        $name = trim((string)($comp['name'] ?? ''));
        $redacted = $valid && ($name === '' || $name === '---');
        $statusVat = (string)($comp['vat_status'] ?? ($valid ? 'VALID' : ''));
        $msg = $redacted
            ? 'Numer VAT-UE ' . $id['vat_id'] . ' jest aktywny (Reverse Charge 0%), lecz kraj wystawcy ukrywa nazwę — uzupełnij ją ręcznie.'
            : 'Pobrano dane firmy przez centralny router api.prototypowanie.pl (' . $src . ($statusVat !== '' ? ', VAT: ' . $statusVat : '') . ').';

        return self::buildResponse(
            $id,
            $found,
            $valid,
            $redacted,
            $src,
            $msg,
            [
                'name' => $name,
                'address' => (string)($comp['address'] ?? ''),
                'nip' => (string)($comp['nip'] ?? $id['nip']),
                'vat_id' => (string)($comp['vat_id'] ?? $id['vat_id']),
                'regon' => (string)($comp['regon'] ?? ''),
                'krs' => (string)($comp['krs'] ?? $id['krs']),
                'vat_status' => $statusVat,
            ]
        );
    }

    private static function resolveTemplate(array $templates, string $key, string $defaultTpl, bool $allowLoopback): string
    {
        $tpl = (string)($templates[$key] ?? '');
        if ($tpl === '') {
            return $defaultTpl;
        }
        $parts = parse_url($tpl);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if ($scheme === 'https' || ($allowLoopback && $isLoop && $scheme === 'http')) {
            return $tpl;
        }
        return $defaultTpl;
    }

    private static function httpGetJson(string $url, bool $allowLoopback, int $connectTimeout = 3, int $timeout = 6): array
    {
        if (!extension_loaded('curl')) {
            return ['ok' => false, 'status' => 0, 'data' => null];
        }
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if ($scheme !== 'https' && !($allowLoopback && $isLoop && $scheme === 'http')) {
            return ['ok' => false, 'status' => 0, 'data' => null];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status' => 0, 'data' => null];
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => $allowLoopback ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'User-Agent: OnitokUser/1.0 (+https://user.onitok.com)',
            ],
        ]);
        $raw = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        return [
            'ok' => is_array($decoded) && $code >= 200 && $code < 300,
            'status' => $code,
            'data' => is_array($decoded) ? $decoded : null,
        ];
    }

    private static function buildResponse(array $id, bool $found, bool $vatValid, bool $nameRedacted, string $source, string $message, array $companyOverrides = []): array
    {
        $name = trim((string)($companyOverrides['name'] ?? ''));
        if ($name === '---') {
            $name = '';
        }
        $address = self::normalizeAddress((string)($companyOverrides['address'] ?? ''));
        $nip = (string)($companyOverrides['nip'] ?? $id['nip']);
        $vatId = (string)($companyOverrides['vat_id'] ?? $id['vat_id']);
        $krs = (string)($companyOverrides['krs'] ?? $id['krs']);
        $regon = (string)($companyOverrides['regon'] ?? '');
        $vatStatus = (string)($companyOverrides['vat_status'] ?? ($vatValid ? 'VALID' : ''));

        return [
            'ok' => true,
            'cached' => false,
            'found' => $found,
            'vat_valid' => $vatValid,
            'name_redacted' => $nameRedacted,
            'source' => $source,
            'message' => $message,
            'company' => [
                'country' => $id['country'],
                'nip' => $nip,
                'vat_id' => $vatId,
                'name' => $name,
                'address' => $address,
                'regon' => $regon,
                'krs' => $krs,
                'vat_status' => $vatStatus,
                'suggested_tenant_slug' => self::suggestTenantSlug($name),
            ],
        ];
    }

    private static function lookupVat(array $id, array $templates, bool $allowLoopback): array
    {
        $viesTpl = self::resolveTemplate($templates, 'vies_url_template', self::DEFAULT_VIES_TPL, $allowLoopback);
        $viesUrl = str_replace(['{country}', '{number}'], [rawurlencode($id['vies_country']), rawurlencode($id['number'])], $viesTpl);
        $vies = self::httpGetJson($viesUrl, $allowLoopback, 3, 6);

        $viesValid = false;
        $viesUnavailable = !$vies['ok'];
        $viesRedacted = false;

        if ($vies['ok'] && is_array($vies['data'])) {
            $vd = $vies['data'];
            $userErr = strtoupper((string)($vd['userError'] ?? ''));
            $isValid = !empty($vd['isValid']);
            $name = trim((string)($vd['name'] ?? ''));
            $addr = self::normalizeAddress((string)($vd['address'] ?? ''));

            if ($isValid && $name !== '' && $name !== '---') {
                return self::buildResponse(
                    $id,
                    true,
                    true,
                    false,
                    'EU VIES',
                    'Pobrano dane firmy z rejestru EU VIES (' . $id['vat_id'] . ').',
                    [
                        'name' => $name,
                        'address' => $addr,
                        'vat_status' => $userErr !== '' ? $userErr : 'VALID',
                    ]
                );
            }
            if ($isValid) {
                $viesValid = true;
                $viesRedacted = true;
            }
            if (in_array($userErr, ['MS_UNAVAILABLE', 'SERVICE_UNAVAILABLE', 'TIMEOUT', 'SERVER_BUSY'], true)) {
                $viesUnavailable = true;
            }
        }

        // PL fallback: MF Biała Lista VAT (working when DNS/route permits)
        if ($id['country'] === 'PL') {
            $mfTpl = self::resolveTemplate($templates, 'mf_url_template', self::DEFAULT_MF_TPL, $allowLoopback);
            $mfUrl = str_replace(['{nip}', '{date}'], [rawurlencode($id['number']), rawurlencode(gmdate('Y-m-d'))], $mfTpl);
            $mf = self::httpGetJson($mfUrl, $allowLoopback, 2, 3);
            $subj = is_array($mf['data']['result']['subject'] ?? null) ? $mf['data']['result']['subject'] : null;
            if ($mf['ok'] && is_array($subj) && !empty($subj['name'])) {
                $addr = trim((string)($subj['workingAddress'] ?? ''));
                if ($addr === '') {
                    $addr = trim((string)($subj['residenceAddress'] ?? ''));
                }
                $statusVat = (string)($subj['statusVat'] ?? '');
                return self::buildResponse(
                    $id,
                    true,
                    strtolower($statusVat) === 'czynny' || $viesValid,
                    false,
                    'Biała Lista MF',
                    'Pobrano dane firmy z Białej Listy VAT MF (' . ($statusVat !== '' ? 'status VAT: ' . $statusVat : $id['nip']) . ').',
                    [
                        'name' => (string)$subj['name'],
                        'address' => $addr,
                        'regon' => (string)($subj['regon'] ?? ''),
                        'krs' => (string)($subj['krs'] ?? ''),
                        'vat_status' => $statusVat,
                    ]
                );
            }
        }

        // Fallback via VATComply when VIES had empty name / failed / MS_UNAVAILABLE
        $vcTpl = self::resolveTemplate($templates, 'vatcomply_url_template', self::DEFAULT_VATCOMPLY_TPL, $allowLoopback);
        $vcUrl = str_replace('{vat_id}', rawurlencode($id['vat_id']), $vcTpl);
        $vc = self::httpGetJson($vcUrl, $allowLoopback, 2, 4);
        if ($vc['ok'] && is_array($vc['data'])) {
            $vd = $vc['data'];
            $vcValid = !empty($vd['valid']);
            $vcName = trim((string)($vd['name'] ?? ''));
            $vcAddr = self::normalizeAddress((string)($vd['address'] ?? ''));
            if ($vcValid && $vcName !== '' && $vcName !== '---') {
                return self::buildResponse(
                    $id,
                    true,
                    true,
                    false,
                    'VATComply',
                    'Pobrano dane firmy z rejestru VAT-UE (' . $id['vat_id'] . ').',
                    ['name' => $vcName, 'address' => $vcAddr, 'vat_status' => 'VALID']
                );
            }
            if ($vcValid) {
                $viesValid = true;
                $viesRedacted = true;
            }
        }

        if ($viesValid && $viesRedacted) {
            return self::buildResponse(
                $id,
                true,
                true,
                true,
                'EU VIES (RODO)',
                'Numer VAT-UE ' . $id['vat_id'] . ' jest aktywny (Reverse Charge 0%), lecz kraj wystawcy ukrywa nazwę i adres — uzupełnij je ręcznie.',
                ['vat_status' => 'VALID_REDACTED']
            );
        }

        if ($viesUnavailable) {
            return self::buildResponse(
                $id,
                false,
                false,
                false,
                'registry-unavailable',
                'Rejestr kraju ' . $id['country'] . ' chwilowo nie odpowiada. Ustawiono kraj ' . $id['country'] . ' — wpisz nazwę i adres ręcznie.',
                ['vat_status' => 'UNAVAILABLE']
            );
        }

        return self::buildResponse(
            $id,
            false,
            false,
            false,
            'EU VIES',
            'Nie znaleziono aktywnej rejestracji VAT-UE dla ' . $id['vat_id'] . '. Sprawdź numer lub wpisz dane firmy ręcznie.',
            ['vat_status' => 'INVALID']
        );
    }

    private static function lookupKrs(array $id, array $templates, bool $allowLoopback): array
    {
        $tpl = self::resolveTemplate($templates, 'krs_url_template', self::DEFAULT_KRS_TPL, $allowLoopback);
        foreach (['P', 'S'] as $reg) {
            $url = str_replace(['{krs}', '{registry}'], [rawurlencode($id['krs']), rawurlencode($reg)], $tpl);
            $res = self::httpGetJson($url, $allowLoopback, 3, 6);
            if (!$res['ok'] || !is_array($res['data'])) {
                continue;
            }
            $dzial1 = $res['data']['odpis']['dane']['dzial1'] ?? [];
            $podmiot = $dzial1['danePodmiotu'] ?? [];
            $name = trim((string)($podmiot['nazwa'] ?? ''));
            if ($name === '') {
                continue;
            }
            $ident = $podmiot['identyfikatory'] ?? ($dzial1['identyfikatory'] ?? []);
            $nip = preg_replace('/\D/', '', (string)($ident['nip'] ?? '')) ?: '';
            $regon = preg_replace('/\D/', '', (string)($ident['regon'] ?? '')) ?: '';

            $adr = $dzial1['siedzibaIAdres']['adres'] ?? [];
            $ul = trim((string)($adr['ulica'] ?? ''));
            $nrDomu = trim((string)($adr['nrDomu'] ?? ''));
            $nrLok = trim((string)($adr['nrLokalu'] ?? ''));
            $kod = trim((string)($adr['kodPocztowy'] ?? ''));
            $miejsc = trim((string)($adr['miejscowosc'] ?? ''));
            $nr = $nrDomu . ($nrLok !== '' ? '/' . $nrLok : '');
            $streetLine = trim($ul . ($nr !== '' ? ' ' . $nr : ''));
            $cityLine = trim($kod . ($miejsc !== '' ? ' ' . $miejsc : ''));
            $address = trim($streetLine . ($streetLine !== '' && $cityLine !== '' ? ', ' : '') . $cityLine);

            return self::buildResponse(
                $id,
                true,
                $nip !== '' && self::isValidPolishNip($nip),
                false,
                'KRS (' . $reg . ')',
                'Pobrano dane podmiotu z Open API KRS (' . $id['krs'] . ').',
                [
                    'name' => $name,
                    'address' => $address,
                    'nip' => $nip,
                    'vat_id' => $nip !== '' ? ('PL' . $nip) : '',
                    'regon' => $regon,
                    'krs' => $id['krs'],
                    'vat_status' => $nip !== '' ? 'KRS+NIP' : 'KRS',
                ]
            );
        }

        return self::buildResponse(
            $id,
            false,
            false,
            false,
            'KRS',
            'Nie znaleziono podmiotu o numerze KRS ' . $id['krs'] . '.',
            ['vat_status' => 'NOT_FOUND']
        );
    }
}
