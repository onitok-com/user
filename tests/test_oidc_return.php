<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

require_once dirname(__DIR__) . '/app/lib/UserConfig.php';
require_once dirname(__DIR__) . '/app/lib/UserAuth.php';
require_once dirname(__DIR__) . '/app/lib/UserCatalog.php';
require_once dirname(__DIR__) . '/app/lib/UserRenderer.php';

use Onitok\User\UserAuth;
use Onitok\User\UserCatalog;
use Onitok\User\UserConfig;
use Onitok\User\UserRenderer;

function assertOidc(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

assertOidc(
    UserAuth::buildReturnUrl(['plan' => 'one', 'device' => 'orin-onitok-net', 'qty' => 2]) === '/?plan=one&device=orin-onitok-net&qty=2',
    'buildReturnUrl preserves plan, device and qty'
);
assertOidc(
    UserAuth::buildReturnUrl(['plan' => 'one', 'device' => 'orin-onitok-net', 'qty' => 999]) === '/?plan=one&device=orin-onitok-net&qty=50',
    'buildReturnUrl clamps qty to 50'
);
assertOidc(
    UserAuth::buildReturnUrl(['plan' => 'bad/../../evil', 'device' => 'bad<script>', 'qty' => 3]) === '/',
    'buildReturnUrl rejects invalid plan/device characters'
);

$cfg = UserConfig::load();
$_GET['device'] = 'orin-onitok-net';
$_GET['qty'] = '3';
$rendered = UserRenderer::render(null, UserCatalog::packages($cfg), 'one', 'csrf123', $cfg);
unset($_GET['device'], $_GET['qty']);

assertOidc(
    str_contains($rendered, '/api.php?op=auth/login&amp;plan=one&amp;device=orin-onitok-net&amp;qty=3'),
    'UserRenderer preserves device and qty in PersonAuth login href'
);
echo "PASS onitok-com/user OIDC device+qty preservation (PLF-001)\n";
