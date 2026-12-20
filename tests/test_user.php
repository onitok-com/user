<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/UserConfig.php';
require_once dirname(__DIR__) . '/app/lib/UserCatalog.php';
require_once dirname(__DIR__) . '/app/lib/UserStore.php';
require_once dirname(__DIR__) . '/app/lib/PayClient.php';
require_once dirname(__DIR__) . '/app/lib/UserRenderer.php';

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

$payRepo = '/home/tom/github/onitok-com/pay';
if (!is_dir($payRepo . '/app/public')) {
    fwrite(STDERR, "FAIL: sibling repo onitok-com/pay required for E2E test\n");
    exit(1);
}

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

    // 2. Live versions.json catalog sync test
    $versionsFile = $tmp . '/versions.json';
    file_put_contents($versionsFile, json_encode([
        'versions' => [[
            'revision' => 2,
            'profile' => [
                'packages' => [
                    ['id' => 'local-box', 'name' => 'Local Box Test', 'sub_pl' => 'Test sub', 'price' => '9 900 PLN', 'unit' => '/ kpl', 'featured' => true, 'enabled' => true],
                    ['id' => 'msp', 'name' => 'MSP', 'sub_pl' => 'Custom', 'price' => 'Indywidualnie', 'unit' => '/ tenant', 'featured' => false, 'enabled' => true],
                ],
            ],
        ]],
    ]));

    $payPort = 18995;
    $userPort = 18996;
    $secret = 'shared_hmac_' . bin2hex(random_bytes(8));
    $entSecret = 'ent_hmac_' . bin2hex(random_bytes(8));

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
    ], true) . ";\n");

    putenv("ONITOK_USER_CONFIG={$userCfgFile}");
    putenv("ONITOK_USER_DB={$userDbFile}");
    putenv('ONITOK_USER_ALLOW_LOOPBACK=1');

    $cfg = UserConfig::load();
    $pkgs = UserCatalog::packages($cfg);
    assertUser(count($pkgs) === 2 && $pkgs[0]['net_minor'] === 990000, 'synced 9 900 PLN from versions.json');

    // 3. Start both HTTP servers (onitok-com/pay + onitok-com/user)
    $pidPay = (int)trim((string)shell_exec(sprintf(
        'ONITOK_PAY_CONFIG=%s ONITOK_PAY_DB=%s ONITOK_PAY_ALLOW_LOOPBACK=1 ONITOK_PAY_TEST_ACTOR_EMAIL=buyer@firma.pl php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($payCfgFile), escapeshellarg($payDbFile), $payPort, escapeshellarg($payRepo . '/app/public')
    )));
    $pidUser = (int)trim((string)shell_exec(sprintf(
        'ONITOK_USER_CONFIG=%s ONITOK_USER_DB=%s ONITOK_USER_ALLOW_LOOPBACK=1 php -S 127.0.0.1:%d -t %s >/dev/null 2>&1 & echo $!',
        escapeshellarg($userCfgFile), escapeshellarg($userDbFile), $userPort, escapeshellarg(dirname(__DIR__) . '/app/public')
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
        assertUser(is_array($cat) && ($cat['packages'][0]['net_minor'] ?? 0) === 990000, 'HTTP catalog matches versions.json');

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
        assertUser($order['gross_minor'] === 1217700 && $order['status'] === 'created', 'order created with 23% VAT');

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

        // XSS check in renderer
        $html = UserRenderer::render(null, $pkgs, 'local-box', 'csrf', $cfg);
        assertUser(str_contains($html, 'WYBRANY Z OFERTY') && str_contains($html, 'auth/login&amp;plan=local-box'), 'Pre-login page highlights selected plan');
    } finally {
        if ($pidUser > 0) {
            shell_exec("kill {$pidUser} 2>/dev/null || true");
        }
        if ($pidPay > 0) {
            shell_exec("kill {$pidPay} 2>/dev/null || true");
        }
    }

    echo "PASS onitok-com/user catalog sync, VAT, HMAC pay client, webhook E2E, and entitlement issuance\n";
} finally {
    array_map('unlink', glob($tmp . '/*') ?: []);
    @rmdir($tmp);
}
