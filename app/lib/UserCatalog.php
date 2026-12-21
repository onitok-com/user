<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\User;

/**
 * Live DSLLM product catalog sync (from onitok.com versions.json / ?op=config) and integer minor-unit VAT calculator.
 */
final class UserCatalog
{
    private const EU_COUNTRIES = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR',
        'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL',
        'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    ];

    public const SUPPORT_ADDON_MINOR = 240000; // 2 400 PLN netto
    public const SHIPPING_PL_MINOR = 0;        // Darmowa dostawa w PL
    public const SHIPPING_EU_MINOR = 4900;     // 49 PLN netto kurier UE
    public const SHIPPING_GLOBAL_MINOR = 9900; // 99 PLN netto poza UE

    public static function defaultPackages(): array
    {
        return [
            [
                'id' => 'one',
                'name' => 'Onitok One',
                'sub_pl' => 'Subskrypcja oprogramowania dla 1 organizacji (tenant) — natychmiastowe pobranie i wdrożenie w sieci lokalnej.',
                'price' => '199 PLN',
                'unit' => '/ mies.',
                'mode' => 'subscription',
                'interval' => 'month',
                'kind' => 'software',
                'featured' => false,
                'enabled' => true,
            ],
            [
                'id' => 'multi',
                'name' => 'Onitok Multi (Mesh)',
                'sub_pl' => 'Subskrypcja dla wielu organizacji — łączenie wielu urządzeń onitok.net w szyfrowany mesh pomiędzy organizacjami i klientami.',
                'price' => '499 PLN',
                'unit' => '/ mies.',
                'mode' => 'subscription',
                'interval' => 'month',
                'kind' => 'software',
                'featured' => true,
                'enabled' => true,
            ],
            [
                'id' => 'hardware-only',
                'name' => 'Same urządzenia onitok.net',
                'sub_pl' => 'Zakup samych urządzeń sieciowych (nano / pi / orin) z wysyłką — bez nowej subskrypcji oprogramowania.',
                'price' => '0 PLN',
                'unit' => '+ sprzęt',
                'mode' => 'payment',
                'interval' => 'one_time',
                'kind' => 'hardware_only',
                'featured' => false,
                'enabled' => true,
            ],
        ];
    }

    public static function hardwareDevices(): array
    {
        return [
            [
                'id' => 'nano-onitok-net',
                'domain' => 'nano.onitok.net',
                'name' => 'nano.onitok.net (ESP32)',
                'sub_pl' => 'Kompaktowy węzeł sieci onitok.net na ESP32 — lokalny dostęp i mostek sieciowy.',
                'net_minor' => 30000,
                'price_label' => '300 PLN',
                'currency' => 'PLN',
                'requires_shipping' => true,
            ],
            [
                'id' => 'pi-onitok-net',
                'domain' => 'pi.onitok.net',
                'name' => 'pi.onitok.net (Raspberry Pi)',
                'sub_pl' => 'Wydajny węzeł biurowy onitok.net na Raspberry Pi — PersonAuth, Vault i mesh dla zespołu.',
                'net_minor' => 90000,
                'price_label' => '900 PLN',
                'currency' => 'PLN',
                'requires_shipping' => true,
            ],
            [
                'id' => 'orin-onitok-net',
                'domain' => 'orin.onitok.net',
                'name' => 'orin.onitok.net (Jetson Orin)',
                'sub_pl' => 'Węzeł AI/GPU onitok.net na Jetson Orin — lokalne modele LLM i pełna automatyzacja w sieci firmy.',
                'net_minor' => 290000,
                'price_label' => '2 900 PLN',
                'currency' => 'PLN',
                'requires_shipping' => true,
            ],
        ];
    }

    public static function computeShippingMinor(string $country, bool $hasHardware): int
    {
        if (!$hasHardware) {
            return 0;
        }
        $cc = strtoupper(trim($country));
        if ($cc === '' || $cc === 'PL') {
            return self::SHIPPING_PL_MINOR;
        }
        if (in_array($cc, self::EU_COUNTRIES, true)) {
            return self::SHIPPING_EU_MINOR;
        }
        return self::SHIPPING_GLOBAL_MINOR;
    }

    public static function resolveHardwareOrder(array $rawQuantities): array
    {
        $byId = [];
        foreach (self::hardwareDevices() as $dev) {
            $byId[$dev['id']] = $dev;
        }
        $items = [];
        $totalNet = 0;
        foreach ($rawQuantities as $devId => $qtyRaw) {
            $id = (string)$devId;
            $qty = max(0, min(50, (int)$qtyRaw));
            if ($qty <= 0 || !isset($byId[$id])) {
                continue;
            }
            $dev = $byId[$id];
            $lineNet = (int)$dev['net_minor'] * $qty;
            $totalNet += $lineNet;
            $items[] = [
                'id' => $dev['id'],
                'domain' => $dev['domain'],
                'name' => $dev['name'],
                'qty' => $qty,
                'unit_net_minor' => (int)$dev['net_minor'],
                'line_net_minor' => $lineNet,
            ];
        }
        return ['items' => $items, 'hardware_net_minor' => $totalNet, 'has_hardware' => $items !== []];
    }

    public static function parsePlnMinor(string $priceLabel): ?int
    {
        $clean = preg_replace('/[^\d]/', '', $priceLabel);
        if (!is_string($clean) || $clean === '') {
            return null;
        }
        $pln = (int)$clean;
        return $pln > 0 ? $pln * 100 : null;
    }

    public static function fetchCentralOffers(array $cfg): ?array
    {
        $apiUrl = rtrim(trim((string)($cfg['router_api_url'] ?? '')), '/');
        $channelId = trim((string)($cfg['router_channel_id'] ?? 'user-onitok-com')) ?: 'user-onitok-com';
        if ($apiUrl === '' || !extension_loaded('curl')) {
            return null;
        }
        $parts = parse_url($apiUrl);
        $host = strtolower((string)($parts['host'] ?? ''));
        $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
        if (!$isLoop && ($parts['scheme'] ?? '') !== 'https') {
            return null;
        }
        if ($isLoop && empty($cfg['allow_loopback'])) {
            return null;
        }
        $url = $apiUrl . '/api.php?op=offers/channel&channel=' . rawurlencode($channelId);
        $ch = curl_init($url);
        if ($ch === false) {
            return null;
        }
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 3,
            CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
            CURLOPT_SSL_VERIFYPEER => !$isLoop,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                'User-Agent: OnitokUserCatalog/1.0',
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        $decoded = (is_string($resp) && $code === 200) ? json_decode($resp, true) : null;
        $channel = is_array($decoded) ? ($decoded['channel'] ?? null) : null;
        $plans = is_array($channel) ? ($channel['plans'] ?? null) : null;
        if (!is_array($decoded) || empty($decoded['ok']) || !is_array($plans) || $plans === []) {
            return null;
        }
        return [
            'source' => 'api.prototypowanie.pl',
            'plans_sha256' => (string)($channel['plans_sha256'] ?? ''),
            'plans' => array_values($plans),
        ];
    }

    public static function formatPriceLabel(int $netMinor, string $currency = 'PLN', bool $quoteOnly = false): string
    {
        if ($quoteOnly || $netMinor <= 0) {
            return 'Wycena indywidualna';
        }
        $curr = strtoupper(trim($currency)) ?: 'PLN';
        if ($netMinor % 100 === 0) {
            return number_format((int)($netMinor / 100), 0, ',', ' ') . ' ' . $curr;
        }
        return number_format($netMinor / 100, 2, ',', ' ') . ' ' . $curr;
    }

    public static function packages(array $cfg, ?array $centralOffers = null): array
    {
        $rawPackages = null;
        $versionsFile = (string)($cfg['dsl_versions_file'] ?? '');
        if ($versionsFile !== '' && is_file($versionsFile)) {
            $data = json_decode((string)@file_get_contents($versionsFile), true);
            $versions = $data['versions'] ?? null;
            if (is_array($versions) && $versions !== []) {
                $last = $versions[count($versions) - 1];
                if (is_array($last['profile']['packages'] ?? null)) {
                    $rawPackages = $last['profile']['packages'];
                }
            }
        }
        if ($rawPackages === null && !empty($cfg['onitok_config_url']) && extension_loaded('curl')) {
            $url = (string)$cfg['onitok_config_url'];
            $parts = parse_url($url);
            $host = strtolower((string)($parts['host'] ?? ''));
            $isLoop = in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
            if ($isLoop || ($parts['scheme'] ?? '') === 'https') {
                $ch = curl_init($url);
                if ($ch !== false) {
                    curl_setopt_array($ch, [
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_CONNECTTIMEOUT => 2,
                        CURLOPT_TIMEOUT => 4,
                        CURLOPT_PROTOCOLS => $isLoop ? (CURLPROTO_HTTP | CURLPROTO_HTTPS) : CURLPROTO_HTTPS,
                        CURLOPT_SSL_VERIFYHOST => $isLoop ? 0 : 2,
                        CURLOPT_SSL_VERIFYPEER => !$isLoop,
                    ]);
                    $body = curl_exec($ch);
                    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                    curl_close($ch);
                    $decoded = (is_string($body) && $code === 200) ? json_decode($body, true) : null;
                    if (is_array($decoded['packages'] ?? null)) {
                        $rawPackages = $decoded['packages'];
                    }
                }
            }
        }
        $hasSubscriptionModel = false;
        if (is_array($rawPackages)) {
            foreach ($rawPackages as $rp) {
                $rid = (string)($rp['id'] ?? '');
                if ($rid === 'one' || $rid === 'multi') {
                    $hasSubscriptionModel = true;
                    break;
                }
            }
        }
        if (!is_array($rawPackages) || $rawPackages === [] || !$hasSubscriptionModel) {
            $rawPackages = self::defaultPackages();
        } else {
            $hasHwOnly = false;
            foreach ($rawPackages as $rp) {
                if ((string)($rp['id'] ?? '') === 'hardware-only') {
                    $hasHwOnly = true;
                    break;
                }
            }
            if (!$hasHwOnly) {
                foreach (self::defaultPackages() as $dp) {
                    if ($dp['id'] === 'hardware-only') {
                        $rawPackages[] = $dp;
                        break;
                    }
                }
            }
        }

        $live = $centralOffers ?? self::fetchCentralOffers($cfg);
        $centralById = [];
        if (is_array($live) && is_array($live['plans'] ?? null)) {
            foreach ($live['plans'] as $plan) {
                if (is_array($plan) && !empty($plan['id'])) {
                    $centralById[(string)$plan['id']] = $plan;
                }
            }
        }

        $out = [];
        foreach ($rawPackages as $pkg) {
            if (empty($pkg['enabled'])) {
                continue;
            }
            $id = (string)($pkg['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $priceStr = (string)($pkg['price'] ?? '');
            $isHardwareOnly = ($id === 'hardware-only') || (($pkg['kind'] ?? '') === 'hardware_only');
            $netMinor = $isHardwareOnly ? 0 : self::parsePlnMinor($priceStr);
            $currency = 'PLN';
            $quoteOnly = !$isHardwareOnly && $netMinor === null;
            $name = (string)($pkg['name'] ?? $id);
            $mode = (string)($pkg['mode'] ?? (($id === 'one' || $id === 'multi') ? 'subscription' : 'payment'));
            $interval = (string)($pkg['interval'] ?? (($id === 'one' || $id === 'multi') ? 'month' : 'one_time'));

            if (isset($centralById[$id])) {
                $cp = $centralById[$id];
                $cNet = (int)($cp['net_minor'] ?? 0);
                $cQuote = !empty($cp['quote_only']);
                $cCurr = strtoupper(trim((string)($cp['currency'] ?? $currency))) ?: $currency;
                $currency = $cCurr;
                $quoteOnly = $cQuote;
                if (!$isHardwareOnly) {
                    $netMinor = $cNet;
                    $priceStr = self::formatPriceLabel($cNet, $cCurr, $cQuote);
                }
                if (trim((string)($cp['name'] ?? '')) !== '') {
                    $name = (string)$cp['name'];
                }
                if (trim((string)($cp['mode'] ?? '')) !== '') {
                    $mode = (string)$cp['mode'];
                }
                if (trim((string)($cp['interval'] ?? '')) !== '') {
                    $interval = (string)$cp['interval'];
                }
            }

            $out[] = [
                'id' => $id,
                'name' => $name,
                'sub_pl' => (string)($pkg['sub_pl'] ?? ''),
                'price_label' => $priceStr,
                'unit' => (string)($pkg['unit'] ?? ''),
                'mode' => $mode,
                'interval' => $interval,
                'kind' => (string)($pkg['kind'] ?? ($isHardwareOnly ? 'hardware_only' : 'software')),
                'featured' => !empty($pkg['featured']),
                'net_minor' => $netMinor ?? 0,
                'quote_only' => $quoteOnly,
                'currency' => $currency,
                'supports_addon_support' => $id === 'start',
                'support_addon_minor' => $id === 'start' ? self::SUPPORT_ADDON_MINOR : 0,
                'features' => is_array($pkg['features'] ?? null) ? array_values($pkg['features']) : [],
            ];
        }
        return $out;
    }

    public static function catalogPayload(array $cfg): array
    {
        $live = self::fetchCentralOffers($cfg);
        $packages = self::packages($cfg, $live);
        return [
            'ok' => true,
            'channel_id' => (string)($cfg['router_channel_id'] ?? 'user-onitok-com'),
            'source' => $live !== null ? 'api.prototypowanie.pl' : 'local-fallback',
            'plans_sha256' => $live !== null ? (string)$live['plans_sha256'] : '',
            'plans' => $live !== null ? $live['plans'] : $packages,
            'packages' => $packages,
            'hardware_devices' => self::hardwareDevices(),
            'shipping' => [
                'PL' => self::SHIPPING_PL_MINOR,
                'EU' => self::SHIPPING_EU_MINOR,
                'GLOBAL' => self::SHIPPING_GLOBAL_MINOR,
            ],
        ];
    }

    public static function findPackage(array $cfg, string $planId): ?array
    {
        foreach (self::packages($cfg) as $pkg) {
            if ($pkg['id'] === $planId) {
                return $pkg;
            }
        }
        return null;
    }

    public static function computeVat(int $netMinor, string $country, string $nipOrVat): array
    {
        $cc = strtoupper(trim($country));
        $cleanVat = strtoupper((string)preg_replace('/[\s-]+/', '', trim($nipOrVat)));
        if ($cc === 'PL' || $cc === '') {
            $vatBps = 2300;
            $rule = 'PL VAT 23%';
        } elseif (in_array($cc, self::EU_COUNTRIES, true) && preg_match('/^[A-Z]{2}[A-Z0-9]{6,14}$/', $cleanVat) === 1) {
            $vatBps = 0;
            $rule = 'EU Reverse Charge 0% (VAT-UE)';
        } elseif (in_array($cc, self::EU_COUNTRIES, true)) {
            $vatBps = 2300;
            $rule = 'EU bez aktywnego VAT-UE (23%)';
        } else {
            $vatBps = 0;
            $rule = 'Eksport usług poza UE (0%)';
        }
        $vatMinor = (int)round($netMinor * ($vatBps / 10000));
        return [
            'vat_bps' => $vatBps,
            'vat_minor' => $vatMinor,
            'gross_minor' => $netMinor + $vatMinor,
            'vat_rule' => $rule,
        ];
    }
}
