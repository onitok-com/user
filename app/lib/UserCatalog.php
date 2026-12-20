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

    public static function defaultPackages(): array
    {
        return [
            ['id' => 'start', 'name' => 'Start (VM / Docker)', 'sub_pl' => 'Dla firm 10–200 osób z własnym serwerem Linux / Proxmox / ESXi.', 'price' => '4 900 PLN', 'unit' => '/ setup', 'featured' => false, 'enabled' => true],
            ['id' => 'local-box', 'name' => 'Local Box (Appliance)', 'sub_pl' => 'Gotowe pudełko sprzętowe (mini-PC) — wpinasz kablem w istniejący router.', 'price' => '8 900 PLN', 'unit' => '/ komplet', 'featured' => true, 'enabled' => true],
            ['id' => 'autonomous-pro', 'name' => 'Autonomous Pro', 'sub_pl' => 'Dla zespołów automatyzujących ERP/CRM przez lokalne agenty AI.', 'price' => '16 900 PLN', 'unit' => '/ wdrożenie', 'featured' => false, 'enabled' => true],
            ['id' => 'msp', 'name' => 'Multi-Org / MSP', 'sub_pl' => 'Dla software house’ów, grup kapitałowych i integratorów IT.', 'price' => 'Indywidualnie', 'unit' => '/ per tenant', 'featured' => false, 'enabled' => true],
        ];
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

    public static function packages(array $cfg): array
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
        if (!is_array($rawPackages) || $rawPackages === []) {
            $rawPackages = self::defaultPackages();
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
            $netMinor = self::parsePlnMinor($priceStr);
            $out[] = [
                'id' => $id,
                'name' => (string)($pkg['name'] ?? $id),
                'sub_pl' => (string)($pkg['sub_pl'] ?? ''),
                'price_label' => $priceStr,
                'unit' => (string)($pkg['unit'] ?? ''),
                'featured' => !empty($pkg['featured']),
                'net_minor' => $netMinor ?? 0,
                'quote_only' => $netMinor === null,
                'currency' => 'PLN',
                'supports_addon_support' => $id === 'start',
                'support_addon_minor' => $id === 'start' ? self::SUPPORT_ADDON_MINOR : 0,
                'features' => is_array($pkg['features'] ?? null) ? array_values($pkg['features']) : [],
            ];
        }
        return $out;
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
