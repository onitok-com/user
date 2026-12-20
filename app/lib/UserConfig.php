<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\User;

/**
 * Runtime configuration loader for the Customer Portal (user.onitok.com).
 */
final class UserConfig
{
    public const DEFAULT_CONFIG_FILE = '/var/www/vhosts/onitok.com/onitok-user-private/user.config.php';
    public const DEFAULT_DB_FILE = '/var/www/vhosts/onitok.com/onitok-user-private/orders.sqlite';

    public static function load(): array
    {
        $envCfg = getenv('ONITOK_USER_CONFIG');
        $file = (is_string($envCfg) && $envCfg !== '') ? $envCfg : self::DEFAULT_CONFIG_FILE;
        $loaded = is_file($file) ? (require $file) : [];
        if (!is_array($loaded)) {
            $loaded = [];
        }
        $envDb = getenv('ONITOK_USER_DB');
        $dbPath = (is_string($envDb) && $envDb !== '')
            ? $envDb
            : (string)($loaded['db_path'] ?? self::DEFAULT_DB_FILE);

        $envPay = getenv('ONITOK_PAY_URL');
        $payBaseUrl = (is_string($envPay) && $envPay !== '')
            ? $envPay
            : (string)($loaded['pay_base_url'] ?? 'https://pay.onitok.com');

        $envRouter = getenv('ONITOK_ROUTER_API_URL');
        $routerApiUrl = (is_string($envRouter) && $envRouter !== '')
            ? $envRouter
            : (string)($loaded['router_api_url'] ?? ($loaded['router']['api_url'] ?? 'https://api.prototypowanie.pl'));

        $envRouterSecret = getenv('ONITOK_ROUTER_CHANNEL_SECRET');
        $routerChannelSecret = (is_string($envRouterSecret) && $envRouterSecret !== '')
            ? $envRouterSecret
            : (string)($loaded['router_channel_secret'] ?? ($loaded['router']['channel_secret'] ?? ''));

        return [
            'base_url' => rtrim((string)($loaded['base_url'] ?? 'https://user.onitok.com'), '/'),
            'personauth_issuer' => rtrim((string)($loaded['personauth_issuer'] ?? 'https://personauth.com'), '/'),
            'personauth_client_id' => (string)($loaded['personauth_client_id'] ?? 'user-onitok-com'),
            'personauth_redirect_uri' => (string)($loaded['personauth_redirect_uri'] ?? 'https://user.onitok.com/auth-callback.php'),
            'pay_base_url' => rtrim($payBaseUrl, '/'),
            'merchant_id' => (string)($loaded['merchant_id'] ?? 'user-onitok-com'),
            'merchant_secret' => (string)($loaded['merchant_secret'] ?? ''),
            'entitlement_secret' => (string)($loaded['entitlement_secret'] ?? ''),
            'router_api_url' => rtrim($routerApiUrl, '/'),
            'router_channel_id' => (string)($loaded['router_channel_id'] ?? ($loaded['router']['channel_id'] ?? 'user-onitok-com')),
            'router_channel_secret' => $routerChannelSecret,
            'db_path' => $dbPath,
            'dsl_versions_file' => (string)($loaded['dsl_versions_file'] ?? '/var/www/vhosts/onitok.com/onitok-dsl-private/versions.json'),
            'onitok_config_url' => (string)($loaded['onitok_config_url'] ?? 'https://onitok.com/?op=config'),
            'allow_loopback' => (bool)($loaded['allow_loopback'] ?? (getenv('ONITOK_USER_ALLOW_LOOPBACK') === '1')),
            'company_lookup' => is_array($loaded['company_lookup'] ?? null) ? $loaded['company_lookup'] : [],
        ];
    }
}
