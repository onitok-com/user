<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/UserConfig.php';
require_once dirname(__DIR__) . '/app/lib/UserCatalog.php';
require_once dirname(__DIR__) . '/app/lib/CompanyLookup.php';
require_once dirname(__DIR__) . '/app/lib/UserStore.php';
require_once dirname(__DIR__) . '/app/lib/PayClient.php';
require_once dirname(__DIR__) . '/app/lib/UserRenderer.php';

use Onitok\User\CompanyLookup;
use Onitok\User\PayClient;
use Onitok\User\UserCatalog;
use Onitok\User\UserConfig;
use Onitok\User\UserRenderer;
use Onitok\User\UserStore;

function assertUser(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$payRepo = getenv('ONITOK_PAY_REPO') ?: '/home/tom/github/onitok-com/pay';
$hasPaySibling = is_dir($payRepo . '/app/public');

$tmp = sys_get_temp_dir() . '/onitok-user-test-' . bin2hex(random_bytes(4));
mkdir($tmp, 0700, true);

try {
    // 1. VAT & price parsing unit tests
    assertUser(UserCatalog::parsePlnMinor('8 900 PLN') === 890000, 'parse 8 900 PLN');
    assertUser(UserCatalog::parsePlnMinor('Indywidualnie') === null, 'parse Indywidualnie as quote-only');
    $vatPl = UserCatalog::computeVat(890000, 'PL', '5250001009');
    assertUser($vatPl['vat_bps'] === 2300 && $vatPl['vat_minor'] === 204700 && $vatPl['gross_minor'] === 1094700, 'PL 23% VAT');
    $vatDe = UserCatalog::computeVat(890000, 'DE', 'DE123456789');
    assertUser($vatDe['vat_bps'] === 0 && $vatDe['gross_minor'] === 890000, 'DE VAT-UE 0% reverse charge');

    // 2. Live versions.json catalog sync test (One 199 PLN/m + Multi 499 PLN/m + auto hardware-only)
    $versionsFile = $tmp . '/versions.json';
    file_put_contents($versionsFile, json_encode([
        'versions' => [[
            'revision' => 2,
            'profile' => [
                'packages' => [
                    ['id' => 'one', 'name' => 'Onitok One', 'sub_pl' => '1 organizacja', 'price' => '199 PLN', 'unit' => '/ mies.', 'featured' => false, 'enabled' => true],
                    ['id' => 'multi', 'name' => 'Onitok Multi (Mesh)', 'sub_pl' => 'Wiele organizacji + mesh', 'price' => '499 PLN', 'unit' => '/ mies.', 'featured' => true, 'enabled' => true],
                ],
            ],
        ]],
    ]));

    $payPort = 18995;
    $userPort = 18996;
    $mockRegistryPort = 18997;
    $secret = 'shared_hmac_' . bin2hex(random_bytes(8));
    $entSecret = 'ent_hmac_' . bin2hex(random_bytes(8));

    $mockRouter = $tmp . '/mock_registry.php';
    file_put_contents($mockRouter, <<<'PHP'
<?php
$uri = $_SERVER['REQUEST_URI'] ?? '';
header('Content-Type: application/json; charset=utf-8');
if (str_contains($uri, 'op=company/lookup')) {
    $raw = (string)file_get_contents('php://input');
    $sig = (string)($_SERVER['HTTP_X_ROUTER_SIGNATURE'] ?? '');
    $ts = (string)($_SERVER['HTTP_X_ROUTER_TIMESTAMP'] ?? '');
    $cid = (string)($_SERVER['HTTP_X_CHANNEL_ID'] ?? '');
    $expected = hash_hmac('sha256', $ts . '.' . $raw, 'central_router_test_secret');
    if ($cid !== 'user-onitok-com' || !hash_equals($expected, $sig)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'invalid sig']);
        exit;
    }
    $body = json_decode($raw, true) ?: [];
    if (($body['nip'] ?? '') === '5261040828') {
        echo json_encode(['ok' => true, 'company' => [
            'found' => true, 'valid' => true, 'source' => 'mf-wykaz-vat',
            'country' => 'PL', 'nip' => '5261040828', 'vat_id' => 'PL5261040828',
            'name' => 'GŁÓWNY URZĄD STATYSTYCZNY', 'address' => 'ALEJA NIEPODLEGŁOŚCI 208, 00-925 WARSZAWA',
            'vat_status' => 'Czynny', 'regon' => '000331501', 'krs' => '',
        ]]);
        exit;
    }
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'router down']);
    exit;
}
if (str_contains($uri, '/vies/PL/5252344078')) {
    echo json_encode(['isValid' => true, 'userError' => 'VALID', 'name' => 'GOOGLE POLAND SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ', 'address' => "RONDO IGNACEGO DASZYŃSKIEGO 2C\n00-843 WARSZAWA"]);
    exit;
}
if (str_contains($uri, '/vies/CZ/27082440')) {
    http_response_code(503);
    echo json_encode(['userError' => 'MS_UNAVAILABLE']);
    exit;
}
if (str_contains($uri, '/vatcomply/CZ27082440')) {
    echo json_encode(['valid' => true, 'country_code' => 'CZ', 'vat_number' => '27082440', 'name' => 'Alza.cz a.s.', 'address' => "Jankovcova 1522/53\n170 00 PRAHA 7"]);
    exit;
}
if (str_contains($uri, '/vies/DE/123456789')) {
    echo json_encode(['isValid' => true, 'userError' => 'VALID', 'name' => '---', 'address' => '---']);
    exit;
}
if (str_contains($uri, '/krs/0000240611')) {
    echo json_encode(['odpis' => ['dane' => ['dzial1' => [
        'danePodmiotu' => [
            'nazwa' => 'GOOGLE POLAND SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ',
            'identyfikatory' => ['nip' => '5252344078', 'regon' => '140182840'],
        ],
        'siedzibaIAdres' => ['adres' => [
            'ulica' => 'RONDO IGNACEGO DASZYŃSKIEGO', 'nrDomu' => '2C', 'nrLokalu' => '',
            'kodPocztowy' => '00-843', 'miejscowosc' => 'WARSZAWA',
        ]],
    ]]]]);
    exit;
}
http_response_code(404);
echo json_encode(['error' => 'not found']);
PHP);

    // CompanyLookup unit tests (checksum, normalization, tenant suggestion)
    assertUser(CompanyLookup::isValidPolishNip('5252344078') === true, 'valid NIP 5252344078');
    assertUser(CompanyLookup::isValidPolishNip('1234567890') === false, 'invalid NIP checksum 1234567890');
    $normPl = CompanyLookup::normalizeIdentifier('PL 525-234-40-78');
    assertUser($normPl['country'] === 'PL' && $normPl['nip'] === '5252344078' && $normPl['vat_id'] === 'PL5252344078', 'normalize PL VAT');
    $normGr = CompanyLookup::normalizeIdentifier('GR123456789');
    assertUser($normGr['country'] === 'GR' && $normGr['vies_country'] === 'EL' && $normGr['vat_id'] === 'EL123456789', 'map GR -> EL for VIES');
    $normKrs = CompanyLookup::normalizeIdentifier('KRS 0000240611');
    assertUser($normKrs['type'] === 'krs' && $normKrs['krs'] === '0000240611', 'normalize KRS');
    assertUser(CompanyLookup::suggestTenantSlug('GOOGLE POLAND SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ') === 'google-poland.onitok.local', 'suggest tenant slug');

    $payCfgFile = $tmp . '/pay.config.php';
    $payDbFile = $tmp . '/pay.sqlite';
    $userCfgFile = $tmp . '/user.config.php';
    $userDbFile = $tmp . '/user.sqlite';

    file_put_contents($payCfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$payPort}",
        'db_path' => $payDbFile,
        'allow_loopback_urls' => true,
        'seller' => ['name' => 'Test', 'email' => 't@example.com'],
        'merchants' => [
            'user-onitok-com' => [
                'secret' => $secret,
                'webhook_url' => "http://127.0.0.1:{$userPort}/api.php?op=pay/webhook",
                'allowed_return_hosts' => ['127.0.0.1'],
            ],
        ],
        'providers' => ['bank_transfer' => ['enabled' => true], 'sandbox' => ['enabled' => true]],
    ], true) . ";\n");

    file_put_contents($userCfgFile, "<?php\nreturn " . var_export([
        'base_url' => "http://127.0.0.1:{$userPort}",
        'pay_base_url' => "http://127.0.0.1:{$payPort}",
        'merchant_id' => 'user-onitok-com',
        'merchant_secret' => $secret,
        'entitlement_secret' => $entSecret,
        'db_path' => $userDbFile,
        'dsl_versions_file' => $versionsFile,
        'allow_loopback' => true,
        'company_lookup' => [
            'vies_url_template' => "http://127.0.0.1:{$mockRegistryPort}/vies/{country}/{number}",
            'mf_url_template' => "http://127.0.0.1:{$mockRegistryPort}/mf/{nip}",
            'vatcomply_url_template' => "http://127.0.0.1:{$mockRegistryPort}/vatcomply/{vat_id}",
            'krs_url_template' => "http://127.0.0.1:{$mockRegistryPort}/krs/{krs}?reg={registry}",
        ],
    ], true) . ";\n");

    putenv("ONITOK_USER_CONFIG={$userCfgFile}");
    putenv("ONITOK_USER_DB={$userDbFile}");
    putenv('ONITOK_USER_ALLOW_LOOPBACK=1');

    $cfg = UserConfig::load();
    $pkgs = UserCatalog::packages($cfg);
    assertUser(count($pkgs) === 3 && $pkgs[0]['id'] === 'one' && $pkgs[0]['net_minor'] === 19900 && $pkgs[1]['id'] === 'multi' && $pkgs[1]['net_minor'] === 49900 && $pkgs[2]['id'] === 'hardware-only', 'synced One (199 PLN/m), Multi (499 PLN/m) and hardware-only');

    // 3. Start both HTTP servers (onitok-com/pay + onitok-com/user) when sibling pay repo is present
    if (!$hasPaySibling) {
        echo "SKIP cross-repo onitok-com/pay E2E (sibling repo not present)\n";
    } else {
    $pidPay = (int)trim((string)shell_exec(sprintf(
        'ONITOK_PAY_CONFIG=%s ONITOK_PAY_DB=%s ONITOK_PAY_ALLOW_LOOPBACK=1 ONITOK_PAY_TEST_ACTOR_EMAIL=buyer@firma.pl php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($payCfgFile), escapeshellarg($payDbFile), $payPort, escapeshellarg($payRepo . '/app/public')
    )));
    $pidUser = (int)trim((string)shell_exec(sprintf(
        'ONITOK_USER_CONFIG=%s ONITOK_USER_DB=%s ONITOK_USER_ALLOW_LOOPBACK=1 php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($userCfgFile), escapeshellarg($userDbFile), $userPort, escapeshellarg(dirname(__DIR__) . '/app/public')
    )));
    $pidMock = (int)trim((string)shell_exec(sprintf(
        'php -S 127.0.0.1:%d %s >/dev/null 2>&1 & echo $!',
        $mockRegistryPort, escapeshellarg($mockRouter)
    )));

    try {
        $ready = false;
        for ($i = 0; $i < 30; $i++) {
            usleep(100000);
            $hp = @file_get_contents("http://127.0.0.1:{$payPort}/api.php?op=healthz");
            $hu = @file_get_contents("http://127.0.0.1:{$userPort}/api.php?op=healthz");
            if (is_string($hp) && str_contains($hp, 'onitok-pay') && is_string($hu) && str_contains($hu, 'onitok-user')) {
                $ready = true;
                break;
            }
        }
        assertUser($ready, 'both pay and user HTTP servers started');

        // 4. Verify unauthenticated orders returns 401 and public catalog returns 200
        $ctxUnauth = stream_context_create(['http' => ['ignore_errors' => true]]);
        @file_get_contents("http://127.0.0.1:{$userPort}/api.php?op=orders", false, $ctxUnauth);
        assertUser(str_contains($http_response_header[0] ?? '', '401'), 'unauthenticated /api.php?op=orders returns 401');

        $catRaw = @file_get_contents("http://127.0.0.1:{$userPort}/api.php?op=catalog");
        $cat = is_string($catRaw) ? json_decode($catRaw, true) : null;
        assertUser(is_array($cat) && ($cat['packages'][0]['net_minor'] ?? 0) === 19900 && ($cat['packages'][1]['net_minor'] ?? 0) === 49900, 'HTTP catalog matches One 199 PLN/m & Multi 499 PLN/m');

        // 4b. Live HTTP company/lookup tests (PL NIP + SQLite cache + VIES 503 fallback + DE RODO + KRS + 422)
        $l1 = json_decode((string)@file_get_contents("http://127.0.0.1:{$userPort}/api.php?op=company/lookup&nip=525-234-40-78"), true);
        assertUser(($l1['ok'] ?? false) === true && ($l1['found'] ?? false) === true && ($l1['cached'] ?? true) === false, 'HTTP company/lookup PL uncached');
        assertUser(($l1['company']['name'] ?? '') === 'GOOGLE POLAND SPÓŁKA Z OGRANICZONĄ ODPOWIEDZIALNOŚCIĄ', 'PL lookup company name');
        $l2 = json_decode((string)@file_get_contents("http://127.0.0.1:{$userPort}/api.php?op=company/lookup&nip=5252344078"), true);
        assertUser(($l2['ok'] ?? false) === true && ($l2['cached'] ?? false) === true, 'HTTP company/lookup PL returns SQLite cache on second request');

        $cz = json_decode((string)@file_get_contents("http://127.0.0.1:{$userPort}/api.php?op=company/lookup&nip=CZ27082440"), true);
        assertUser(($cz['ok'] ?? false) === true && ($cz['source'] ?? '') === 'VATComply' && ($cz['company']['name'] ?? '') === 'Alza.cz a.s.', 'CZ fallback to VATComply when VIES returns 503');

        $de = json_decode((string)@file_get_contents("http://127.0.0.1:{$userPort}/api.php?op=company/lookup&nip=DE123456789"), true);
        assertUser(($de['ok'] ?? false) === true && ($de['vat_valid'] ?? false) === true && ($de['name_redacted'] ?? false) === true, 'DE redacted VAT-UE handled gracefully');

        $krs = json_decode((string)@file_get_contents("http://127.0.0.1:{$userPort}/api.php?op=company/lookup&nip=KRS0000240611"), true);
        assertUser(($krs['ok'] ?? false) === true && ($krs['found'] ?? false) === true && ($krs['company']['nip'] ?? '') === '5252344078', 'KRS lookup returns name and NIP');

        @file_get_contents("http://127.0.0.1:{$userPort}/api.php?op=company/lookup&nip=1234567890", false, $ctxUnauth);
        assertUser(str_contains($http_response_header[0] ?? '', '422'), 'Invalid NIP checksum returns HTTP 422');

        // 4c. Central HMAC router delegation + 503 fallback
        $centralCfg = $cfg;
        $centralCfg['router_api_url'] = "http://127.0.0.1:{$mockRegistryPort}";
        $centralCfg['router_channel_id'] = 'user-onitok-com';
        $centralCfg['router_channel_secret'] = 'central_router_test_secret';
        $centralCfg['db_path'] = $tmp . '/user-central.sqlite';
        $cHit = CompanyLookup::lookup($centralCfg, '5261040828', 'PL');
        assertUser(($cHit['ok'] ?? false) === true && ($cHit['source'] ?? '') === 'mf-wykaz-vat' && ($cHit['company']['regon'] ?? '') === '000331501', 'Central HMAC router returns mf-wykaz-vat + REGON');
        $cFallback = CompanyLookup::lookup($centralCfg, 'PL 525-234-40-78', 'PL');
        assertUser(($cFallback['ok'] ?? false) === true && ($cFallback['source'] ?? '') === 'EU VIES', 'Falls back to direct EU VIES when central router returns 503');

        // 5. Reject forged webhook with 403
        $ctxForge = stream_context_create([
            'http' => [
                'method' => 'POST',
                'ignore_errors' => true,
                'header' => "Content-Type: application/json\r\nX-Onitok-Pay-Timestamp: " . time() . "\r\nX-Onitok-Pay-Signature: deadbeef\r\n",
                'content' => '{"session":{"external_order_id":"ord_fake"}}',
            ],
        ]);
        @file_get_contents("http://127.0.0.1:{$userPort}/api.php?op=pay/webhook", false, $ctxForge);
        assertUser(str_contains($http_response_header[0] ?? '', '403'), 'forged webhook rejected with 403');

        // 6. Full E2E order -> PayClient::createSession -> pay.onitok.com Sandbox -> webhook -> paid + entitlement!
        $store = new UserStore($userDbFile);
        $actor = ['sub' => 'pa_test_buyer_1234', 'email' => 'buyer@firma.pl'];
        $order = $store->createOrder($actor, $pkgs[0], [
            'tenant_slug' => 'firma.internal',
            'buyer_name' => 'Firma Sp. z o.o.',
            'buyer_country' => 'PL',
            'buyer_nip' => '5250001009',
            'buyer_address' => 'Warszawa 1',
        ]);
        assertUser($order['gross_minor'] === 24477 && $order['status'] === 'created', 'order created with 23% VAT (199 PLN netto -> 244.77 PLN brutto)');

        $payResp = PayClient::createSession($cfg, [
            'external_order_id' => $order['id'],
            'plan_id' => $order['plan_id'],
            'plan_name' => $order['plan_name'],
            'tenant_slug' => $order['tenant_slug'],
            'currency' => 'PLN',
            'amount_minor' => (int)$order['net_minor'],
            'vat_minor' => (int)$order['vat_minor'],
            'gross_minor' => (int)$order['gross_minor'],
            'buyer_email' => $actor['email'],
            'buyer_name' => $order['buyer_name'],
            'return_url' => "http://127.0.0.1:{$userPort}/?order=" . $order['id'],
            'cancel_url' => "http://127.0.0.1:{$userPort}/?plan=" . $order['plan_id'],
            'webhook_url' => "http://127.0.0.1:{$userPort}/api.php?op=pay/webhook",
        ]);
        $attached = $store->attachCheckout($order['id'], $payResp['session']['id'], $payResp['checkout_url']);
        assertUser($attached['status'] === 'checkout_open', 'checkout attached to order');

        // Fetch pay checkout page to obtain CSRF & cookie, then complete sandbox over HTTP!
        $cookieJar = $tmp . '/cookies.txt';
        $payPageHtml = (string)shell_exec(sprintf(
            'curl -s -c %s %s',
            escapeshellarg($cookieJar),
            escapeshellarg("http://127.0.0.1:{$payPort}/?session=" . $payResp['session']['id'])
        ));
        assertUser(preg_match('/name="_csrf" value="([a-f0-9]+)"/', $payPageHtml, $m) === 1, 'pay checkout page exposes CSRF token');
        $payCsrf = $m[1];

        $completeResp = (string)shell_exec(sprintf(
            'curl -s -b %s -X POST -H "Content-Type: application/json" -H "X-Onitok-Pay: 1" -H %s -d %s %s',
            escapeshellarg($cookieJar),
            escapeshellarg('X-CSRF: ' . $payCsrf),
            escapeshellarg(json_encode(['session_id' => $payResp['session']['id'], 'consent_terms' => true, 'consent_digital' => true])),
            escapeshellarg("http://127.0.0.1:{$payPort}/api.php?op=checkout/sandbox-complete")
        ));
        $complete = json_decode($completeResp, true);
        assertUser(is_array($complete) && ($complete['ok'] ?? false) === true && ($complete['webhook']['delivered'] ?? false) === true, 'Sandbox complete delivered webhook to user.onitok.com');

        // Confirm UserStore was updated to PAID + entitlement issued via webhook!
        $paidOrder = $store->getOrder($order['id']);
        assertUser($paidOrder !== null && $paidOrder['status'] === 'paid' && !empty($paidOrder['entitlement_json']), 'Order flipped to paid with signed entitlement via webhook');
        $ent = json_decode((string)$paidOrder['entitlement_json'], true);
        assertUser(($ent['schema'] ?? '') === 'onitok.entitlement/v1' && $ent['is_live'] === false && !empty($ent['hmac_sha256']), 'Entitlement JSON valid');

        // 6b. Hardware devices + shipping order tests (nano 300 + pi 900 + orin 2900)
        $hwCheck = UserCatalog::resolveHardwareOrder(['nano-onitok-net' => 2, 'pi-onitok-net' => 1, 'orin-onitok-net' => 1]);
        assertUser($hwCheck['has_hardware'] === true && $hwCheck['hardware_net_minor'] === 440000, 'Hardware math: 2*300 + 900 + 2900 = 4400 PLN netto');
        assertUser(UserCatalog::computeShippingMinor('PL', true) === 0 && UserCatalog::computeShippingMinor('DE', true) === 4900, 'Shipping: PL=0, DE=49 PLN netto');
        $hwOrder = $store->createOrder($actor, UserCatalog::defaultPackages()[2], [
            'buyer_name' => 'Firma Sp. z o.o.',
            'buyer_country' => 'DE',
            'buyer_nip' => 'DE123456789',
            'buyer_address' => 'Berlin 1',
            'hardware_items' => ['nano-onitok-net' => 1, 'orin-onitok-net' => 1],
            'shipping_same_as_billing' => true,
            'shipping_phone' => '+48 600 100 200',
        ]);
        assertUser((int)$hwOrder['hardware_net_minor'] === 320000 && (int)$hwOrder['shipping_net_minor'] === 4900 && (int)$hwOrder['gross_minor'] === 324900 && $hwOrder['shipping_status'] === 'awaiting_payment', 'Hardware-only EU reverse-charge order calculates shipping & 0% VAT');

        // XSS & UI autocomplete check in renderer
        $html = UserRenderer::render(null, $pkgs, 'one', 'csrf', $cfg);
        assertUser(str_contains($html, 'WYBRANY Z OFERTY') && str_contains($html, 'auth/login&amp;plan=one'), 'Pre-login page highlights selected plan');
        assertUser(str_contains($html, 'var IS_AUTH = false;'), 'Pre-login page emits valid boolean IS_AUTH = false');
        $authHtml = UserRenderer::render($actor, $pkgs, 'one', 'csrf', $cfg, [$paidOrder]);
        assertUser(str_contains($authHtml, 'id="lookupNipBtn"') && str_contains($authHtml, 'id="nipStatus"') && str_contains($authHtml, 'IE — Irlandia'), 'Authenticated UI includes NIP lookup button, status, and full EU country list');
        assertUser(str_contains($authHtml, 'id="hwSelector"') && str_contains($authHtml, 'nano.onitok.net') && str_contains($authHtml, 'id="shippingWrap"') && str_contains($authHtml, 'data-goto-deploy'), 'Authenticated UI includes onitok.net hardware selector, shipping section, and deploy CTA');
        assertUser(str_contains($authHtml, '/client/payment-form.js') && str_contains($authHtml, 'PrototypowaniePaymentForm.bindExisting'), 'Authenticated UI loads central thin client payment-form.js');
        assertUser(str_contains($authHtml, 'var IS_AUTH = true;'), 'Authenticated page emits valid boolean IS_AUTH = true');
        foreach (['unauth' => $html, 'auth' => $authHtml] as $label => $doc) {
            assertUser(preg_match('/<script>(.*?)<\/script>/s', $doc, $sm) === 1, "Renderer {$label} contains script block");
            $jsFile = $tmp . "/render_{$label}.js";
            file_put_contents($jsFile, $sm[1]);
            if (trim((string)shell_exec('command -v node 2>/dev/null')) !== '') {
                exec('node --check ' . escapeshellarg($jsFile) . ' 2>&1', $nodeOut, $nodeRc);
                assertUser($nodeRc === 0, "Renderer {$label} inline JS passes node --check: " . implode(' ', $nodeOut));
            }
        }
    } finally {
        if ($pidMock > 0) {
            shell_exec("kill {$pidMock} 2>/dev/null || true");
        }
        if ($pidUser > 0) {
            shell_exec("kill {$pidUser} 2>/dev/null || true");
        }
        if ($pidPay > 0) {
            shell_exec("kill {$pidPay} 2>/dev/null || true");
        }
    }

    echo "PASS onitok-com/user catalog sync, VAT, HMAC pay client, webhook E2E, and entitlement issuance\n";
    }
} finally {
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}

// 3. Central api.prototypowanie.pl live offers overlay + fail-safe fallback test
$sockOffer = @stream_socket_server('tcp://127.0.0.1:0', $errNo, $errStr);
assertUser($sockOffer !== false, "allocate ephemeral port for central offers mock: {$errStr}");
$offerAddr = stream_socket_get_name($sockOffer, false);
fclose($sockOffer);

$offerTmp = sys_get_temp_dir() . '/onitok-user-offers-' . bin2hex(random_bytes(4));
mkdir($offerTmp, 0700, true);
$offerRouter = $offerTmp . '/offers.php';
file_put_contents($offerRouter, <<<'PHP'
<?php
header('Content-Type: application/json; charset=utf-8');
echo json_encode([
    'ok' => true,
    'channel' => [
        'channel_id' => 'user-onitok-com',
        'plans_sha256' => 'sha256mockuseronitok',
        'plans' => [
            ['id' => 'one', 'name' => 'Onitok One Live', 'mode' => 'subscription', 'interval' => 'month', 'net_minor' => 24900, 'currency' => 'PLN', 'quote_only' => false],
            ['id' => 'multi', 'name' => 'Onitok Multi Live', 'mode' => 'subscription', 'interval' => 'month', 'net_minor' => 59900, 'currency' => 'PLN', 'quote_only' => false],
        ],
    ],
]);
PHP
);
$offerProc = proc_open([PHP_BINARY, '-S', $offerAddr, $offerRouter], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $oPipes);
assertUser(is_resource($offerProc), 'start mock offers server');
try {
    $cfgLive = [
        'router_api_url' => 'http://' . $offerAddr,
        'router_channel_id' => 'user-onitok-com',
        'allow_loopback' => true,
    ];
    $cat = null;
    for ($i = 0; $i < 25; $i++) {
        usleep(50000);
        $cat = UserCatalog::catalogPayload($cfgLive);
        if (($cat['source'] ?? '') === 'api.prototypowanie.pl') {
            break;
        }
    }
    assertUser(is_array($cat) && ($cat['source'] ?? '') === 'api.prototypowanie.pl', 'catalogPayload fetches api.prototypowanie.pl');
    assertUser(($cat['plans_sha256'] ?? '') === 'sha256mockuseronitok', 'catalogPayload exposes plans_sha256');
    assertUser(count($cat['plans'] ?? []) === 2, 'catalogPayload exposes central plans array');
    $onePkg = null;
    foreach ($cat['packages'] as $p) {
        if ($p['id'] === 'one') {
            $onePkg = $p;
            break;
        }
    }
    assertUser(is_array($onePkg) && (int)$onePkg['net_minor'] === 24900 && $onePkg['price_label'] === '249 PLN', 'central plan overlays price onto UserCatalog::packages');

    $catFallback = UserCatalog::catalogPayload([
        'router_api_url' => 'http://127.0.0.1:1',
        'router_channel_id' => 'user-onitok-com',
        'allow_loopback' => true,
    ]);
    assertUser(($catFallback['source'] ?? '') === 'local-fallback' && count($catFallback['packages']) >= 3, 'unreachable router falls back cleanly to local catalog');
} finally {
    if (is_resource($offerProc)) {
        proc_terminate($offerProc);
        proc_close($offerProc);
    }
    @unlink($offerRouter);
    @rmdir($offerTmp);
}

$userHtml = UserRenderer::render(null, UserCatalog::packages([]), 'one', 'test-csrf', ['pay_base_url' => 'https://pay.onitok.com']);
assertUser(
    str_contains($userHtml, 'onitok-portal-footer')
    && str_contains($userHtml, 'portalmenu@9edbccfa3a311e5256540c6ff184ab5e3ac38edd/portalmenu.js')
    && str_contains($userHtml, 'https://personauth.com/')
    && str_contains($userHtml, 'https://onitok.com/')
    && str_contains($userHtml, 'https://onitok.net/'),
    'UserRenderer includes standardized ecosystem footer and pinned PortalMenu widget'
);

echo "PASS onitok-com/user central live offers overlay\n";
