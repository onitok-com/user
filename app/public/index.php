<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

$libDir = getenv('ONITOK_USER_LIB_DIR') ?: (is_dir(dirname(__DIR__) . '/onitok-user-app/lib')
    ? dirname(__DIR__) . '/onitok-user-app/lib'
    : dirname(__DIR__) . '/lib');

require_once $libDir . '/UserConfig.php';
require_once $libDir . '/UserCatalog.php';
require_once $libDir . '/UserAuth.php';
require_once $libDir . '/UserStore.php';
require_once $libDir . '/PayClient.php';
require_once $libDir . '/UserRenderer.php';

use Onitok\User\PayClient;
use Onitok\User\UserAuth;
use Onitok\User\UserCatalog;
use Onitok\User\UserConfig;
use Onitok\User\UserRenderer;
use Onitok\User\UserStore;

header_remove('X-Powered-By');
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('Strict-Transport-Security: max-age=31536000');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
$cspNonce = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-{$cspNonce}' https://cdn.jsdelivr.net https://api.prototypowanie.pl; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; font-src 'self' data:; connect-src 'self' https://api.prototypowanie.pl https://personauth.com https://pay.onitok.com; frame-ancestors 'none'; base-uri 'self'");

try {
    $cfg = UserConfig::load();
    $csrf = UserAuth::csrfToken();
    $actor = UserAuth::actor();
    $selectedPlan = trim((string)($_GET['plan'] ?? ''));
    if (preg_match('/^[a-z0-9-]{1,32}$/', $selectedPlan) !== 1) {
        $selectedPlan = '';
    }
    $packages = UserCatalog::packages($cfg);
    $orders = [];
    if ($actor !== null) {
        $store = new UserStore((string)$cfg['db_path']);
        $orders = $store->listByCustomer((string)$actor['sub']);
        if (!empty($_GET['pay_session']) && !empty($_GET['order'])) {
            foreach ($orders as $idx => $ord) {
                if ($ord['id'] === (string)$_GET['order'] && $ord['pay_session_id'] === (string)$_GET['pay_session'] && $ord['status'] !== 'paid') {
                    try {
                        $ps = PayClient::fetchStatus($cfg, (string)$ord['pay_session_id']);
                        $orders[$idx] = $store->applyPaymentSession($ps, (string)$cfg['entitlement_secret']);
                    } catch (\Throwable) {
                        // Ignore temporary pay status sync failure on page load.
                    }
                }
            }
        }
    }
    echo UserRenderer::render($actor, $packages, $selectedPlan, $csrf, $cfg, $orders, $cspNonce);
} catch (\Throwable $e) {
    $code = $e->getCode();
    http_response_code((is_int($code) && $code >= 400 && $code < 600) ? $code : 500);
    echo 'Onitok User error: ' . UserRenderer::h($e->getMessage());
}
