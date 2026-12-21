<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\User;

use PDO;
use RuntimeException;

/**
 * SQLite persistence and signed onitok.entitlement/v1 license receipt issuer for user.onitok.com.
 */
final class UserStore
{
    private PDO $pdo;

    public function __construct(string $dbPath)
    {
        $dir = dirname($dbPath);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Nie można utworzyć katalogu bazy zamówień.', 500);
        }
        $this->pdo = new PDO('sqlite:' . $dbPath, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS orders (
    id TEXT PRIMARY KEY,
    customer_sub TEXT NOT NULL,
    customer_email TEXT NOT NULL,
    plan_id TEXT NOT NULL,
    plan_name TEXT NOT NULL,
    add_support INTEGER NOT NULL DEFAULT 0,
    tenant_slug TEXT NOT NULL,
    buyer_name TEXT NOT NULL,
    buyer_nip TEXT NOT NULL DEFAULT '',
    buyer_address TEXT NOT NULL DEFAULT '',
    buyer_country TEXT NOT NULL DEFAULT 'PL',
    net_minor INTEGER NOT NULL,
    vat_bps INTEGER NOT NULL,
    vat_minor INTEGER NOT NULL,
    gross_minor INTEGER NOT NULL,
    currency TEXT NOT NULL DEFAULT 'PLN',
    status TEXT NOT NULL,
    is_live INTEGER NOT NULL DEFAULT 0,
    pay_session_id TEXT NOT NULL DEFAULT '',
    pay_checkout_url TEXT NOT NULL DEFAULT '',
    pay_provider TEXT NOT NULL DEFAULT '',
    payment_reference TEXT NOT NULL DEFAULT '',
    pay_receipt_sha256 TEXT NOT NULL DEFAULT '',
    entitlement_json TEXT NOT NULL DEFAULT '',
    entitlement_sha256 TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    paid_at TEXT NOT NULL DEFAULT ''
);

CREATE TABLE IF NOT EXISTS order_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    order_id TEXT NOT NULL,
    event_type TEXT NOT NULL,
    detail_json TEXT NOT NULL DEFAULT '{}',
    created_at TEXT NOT NULL
);
SQL);
        $cols = [];
        foreach ($this->pdo->query('PRAGMA table_info(orders)')->fetchAll() as $c) {
            $cols[(string)$c['name']] = true;
        }
        $addCols = [
            'hardware_items_json' => "TEXT NOT NULL DEFAULT '[]'",
            'hardware_net_minor' => 'INTEGER NOT NULL DEFAULT 0',
            'shipping_net_minor' => 'INTEGER NOT NULL DEFAULT 0',
            'shipping_recipient' => "TEXT NOT NULL DEFAULT ''",
            'shipping_address' => "TEXT NOT NULL DEFAULT ''",
            'shipping_phone' => "TEXT NOT NULL DEFAULT ''",
            'shipping_status' => "TEXT NOT NULL DEFAULT 'not_required'",
            'tracking_number' => "TEXT NOT NULL DEFAULT ''",
        ];
        foreach ($addCols as $name => $ddl) {
            if (!isset($cols[$name])) {
                $this->pdo->exec("ALTER TABLE orders ADD COLUMN {$name} {$ddl}");
            }
        }
    }

    public function createOrder(array $actor, array $pkg, array $input): array
    {
        $buyerName = trim((string)($input['buyer_name'] ?? ''));
        $buyerNip = trim((string)($input['buyer_nip'] ?? ''));
        $buyerAddress = trim((string)($input['buyer_address'] ?? ''));
        $buyerCountry = strtoupper(trim((string)($input['buyer_country'] ?? 'PL')));
        $tenantSlug = strtolower(trim((string)($input['tenant_slug'] ?? '')));
        $addSupport = !empty($input['add_support']) && !empty($pkg['supports_addon_support']);
        $hwResolved = UserCatalog::resolveHardwareOrder(is_array($input['hardware_items'] ?? null) ? $input['hardware_items'] : []);
        $hasHardware = $hwResolved['has_hardware'];
        $isHardwareOnly = ($pkg['kind'] ?? '') === 'hardware_only' || ($pkg['id'] ?? '') === 'hardware-only';

        if ($buyerName === '' || mb_strlen($buyerName, 'UTF-8') > 160) {
            throw new RuntimeException('Podaj nazwę firmy lub imię i nazwisko nabywcy.', 422);
        }
        if ($buyerCountry === '' || preg_match('/^[A-Z]{2}$/', $buyerCountry) !== 1) {
            throw new RuntimeException('Nieprawidłowy kod kraju (ISO-3166 alpha-2).', 422);
        }
        if ($isHardwareOnly && !$hasHardware) {
            throw new RuntimeException('Wybierz co najmniej jedno urządzenie onitok.net (nano, pi lub orin).', 422);
        }
        if (!$isHardwareOnly && ($tenantSlug === '' || preg_match('/^[a-z0-9][a-z0-9.-]{1,62}[a-z0-9]$/', $tenantSlug) !== 1)) {
            throw new RuntimeException('Podaj poprawną domenę / tenant (np. firma.internal lub biuro.onitok.lan).', 422);
        }
        if ($isHardwareOnly && $tenantSlug === '') {
            $tenantSlug = 'hardware.onitok.net';
        }

        $shippingSameAsBilling = !empty($input['shipping_same_as_billing']);
        $shippingRecipient = trim((string)($input['shipping_recipient'] ?? ''));
        $shippingAddress = trim((string)($input['shipping_address'] ?? ''));
        $shippingPhone = trim((string)($input['shipping_phone'] ?? ''));
        if ($hasHardware) {
            if ($shippingSameAsBilling) {
                if ($shippingRecipient === '') {
                    $shippingRecipient = $buyerName;
                }
                if ($shippingAddress === '') {
                    $shippingAddress = $buyerAddress;
                }
            }
            if ($shippingAddress === '') {
                throw new RuntimeException('Zamówienie zawiera sprzęt onitok.net — podaj adres dostawy dla przesyłki.', 422);
            }
            if ($shippingRecipient === '') {
                $shippingRecipient = $buyerName;
            }
        }

        $quoteOnly = !empty($pkg['quote_only']) && !$hasHardware;
        $swNetMinor = $quoteOnly ? 0 : (int)($pkg['net_minor'] ?? 0) + ($addSupport ? (int)($pkg['support_addon_minor'] ?? 0) : 0);
        $hwNetMinor = (int)$hwResolved['hardware_net_minor'];
        $shippingNetMinor = UserCatalog::computeShippingMinor($buyerCountry, $hasHardware);
        $netMinor = $swNetMinor + $hwNetMinor + $shippingNetMinor;
        $vat = $quoteOnly
            ? ['vat_bps' => 2300, 'vat_minor' => 0, 'gross_minor' => 0]
            : UserCatalog::computeVat($netMinor, $buyerCountry, $buyerNip);
        $status = $quoteOnly ? 'quote_requested' : 'created';
        $shippingStatus = $hasHardware ? 'awaiting_payment' : 'not_required';
        $hwSummary = '';
        if ($hasHardware) {
            $parts = array_map(static fn(array $i): string => $i['qty'] . '× ' . $i['domain'], $hwResolved['items']);
            $hwSummary = ' + ' . implode(', ', $parts);
        }
        $planDisplayName = ($isHardwareOnly ? 'Sprzęt onitok.net' : (string)$pkg['name'])
            . ($addSupport ? ' + Wsparcie 12m' : '')
            . $hwSummary;
        $id = 'ord_' . bin2hex(random_bytes(10));
        $now = gmdate('c');

        $stmt = $this->pdo->prepare(<<<SQL
INSERT INTO orders (
    id, customer_sub, customer_email, plan_id, plan_name, add_support, tenant_slug,
    buyer_name, buyer_nip, buyer_address, buyer_country,
    hardware_items_json, hardware_net_minor, shipping_net_minor,
    shipping_recipient, shipping_address, shipping_phone, shipping_status,
    net_minor, vat_bps, vat_minor, gross_minor, currency, status, created_at, updated_at
) VALUES (
    :id, :sub, :email, :pid, :pname, :supp, :tenant,
    :bname, :bnip, :baddr, :bcc,
    :hwjson, :hwnet, :shipnet,
    :srec, :saddr, :sphone, :sstat,
    :net, :vbps, :vat, :gross, 'PLN', :status, :now, :now
)
SQL);
        $stmt->execute([
            ':id' => $id,
            ':sub' => (string)$actor['sub'],
            ':email' => (string)$actor['email'],
            ':pid' => (string)$pkg['id'],
            ':pname' => $planDisplayName,
            ':supp' => $addSupport ? 1 : 0,
            ':tenant' => $tenantSlug,
            ':bname' => $buyerName,
            ':bnip' => $buyerNip,
            ':baddr' => $buyerAddress,
            ':bcc' => $buyerCountry,
            ':hwjson' => json_encode($hwResolved['items'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
            ':hwnet' => $hwNetMinor,
            ':shipnet' => $shippingNetMinor,
            ':srec' => $shippingRecipient,
            ':saddr' => $shippingAddress,
            ':sphone' => $shippingPhone,
            ':sstat' => $shippingStatus,
            ':net' => $netMinor,
            ':vbps' => $vat['vat_bps'],
            ':vat' => $vat['vat_minor'],
            ':gross' => $vat['gross_minor'],
            ':status' => $status,
            ':now' => $now,
        ]);
        $this->logEvent($id, 'order.' . $status, [
            'plan_id' => $pkg['id'],
            'tenant_slug' => $tenantSlug,
            'hardware_items' => $hwResolved['items'],
            'shipping_net_minor' => $shippingNetMinor,
        ]);

        return $this->getOrder($id) ?? throw new RuntimeException('Nie udało się odczytać zamówienia.', 500);
    }

    public function getOrder(string $orderId): ?array
    {
        if (preg_match('/^ord_[a-f0-9]{16,32}$/', $orderId) !== 1) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    public function listByCustomer(string $sub): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM orders WHERE customer_sub = :sub ORDER BY created_at DESC');
        $stmt->execute([':sub' => $sub]);
        return $stmt->fetchAll() ?: [];
    }

    public function attachCheckout(string $orderId, string $paySessionId, string $checkoutUrl): array
    {
        $now = gmdate('c');
        $stmt = $this->pdo->prepare(<<<SQL
UPDATE orders
SET status = CASE WHEN status = 'created' THEN 'checkout_open' ELSE status END,
    pay_session_id = :psid,
    pay_checkout_url = :url,
    updated_at = :now
WHERE id = :id
SQL);
        $stmt->execute([':psid' => $paySessionId, ':url' => $checkoutUrl, ':now' => $now, ':id' => $orderId]);
        $this->logEvent($orderId, 'checkout.attached', ['pay_session_id' => $paySessionId]);
        return $this->getOrder($orderId) ?? throw new RuntimeException('Zamówienie nie istnieje.', 404);
    }

    public function applyPaymentSession(array $paySession, string $entitlementSecret): array
    {
        $orderId = (string)($paySession['external_order_id'] ?? '');
        $order = $this->getOrder($orderId);
        if ($order === null) {
            throw new RuntimeException('Nie znaleziono zamówienia dla sesji płatności.', 404);
        }
        if ((int)($paySession['gross_minor'] ?? -1) !== (int)$order['gross_minor']
            || (string)($paySession['currency'] ?? '') !== (string)$order['currency']) {
            throw new RuntimeException('Niezgodność kwoty lub waluty płatności.', 409);
        }

        $payStatus = (string)($paySession['status'] ?? '');
        $provider = (string)($paySession['provider'] ?? '');
        $isLive = !empty($paySession['is_live']) ? 1 : 0;
        $ref = (string)($paySession['payment_reference'] ?? '');
        $receiptSha = (string)($paySession['receipt_sha256'] ?? '');
        $now = gmdate('c');

        if ($payStatus === 'awaiting_transfer') {
            $stmt = $this->pdo->prepare(<<<SQL
UPDATE orders
SET status = CASE WHEN status = 'paid' THEN 'paid' ELSE 'awaiting_transfer' END,
    pay_provider = :prov,
    payment_reference = :ref,
    updated_at = :now
WHERE id = :id
SQL);
            $stmt->execute([':prov' => $provider, ':ref' => $ref, ':now' => $now, ':id' => $orderId]);
            $this->logEvent($orderId, 'payment.awaiting_transfer', ['reference' => $ref]);
            return $this->getOrder($orderId) ?? $order;
        }

        if ($payStatus === 'paid') {
            $paidAt = (string)($paySession['paid_at'] ?: $now);
            $entitlement = [
                'schema' => 'onitok.entitlement/v1',
                'order_id' => $orderId,
                'customer_sub' => $order['customer_sub'],
                'customer_email' => $order['customer_email'],
                'plan_id' => $order['plan_id'],
                'plan_name' => $order['plan_name'],
                'tenant_slug' => $order['tenant_slug'],
                'buyer_name' => $order['buyer_name'],
                'buyer_nip' => $order['buyer_nip'],
                'gross_minor' => (int)$order['gross_minor'],
                'currency' => $order['currency'],
                'is_live' => $isLive === 1,
                'pay_session_id' => (string)($paySession['id'] ?? $order['pay_session_id']),
                'pay_provider' => $provider,
                'payment_reference' => $ref,
                'pay_receipt_sha256' => $receiptSha,
                'issued_at' => $paidAt,
            ];
            $canonical = (string)json_encode($entitlement, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $entitlement['hmac_sha256'] = $entitlementSecret !== ''
                ? hash_hmac('sha256', $canonical, $entitlementSecret)
                : hash('sha256', $canonical);
            $entitlementJson = (string)json_encode($entitlement, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $entitlementSha = hash('sha256', $entitlementJson);

            $stmt = $this->pdo->prepare(<<<SQL
UPDATE orders
SET status = 'paid',
    is_live = :live,
    pay_provider = :prov,
    payment_reference = :ref,
    pay_receipt_sha256 = :rsha,
    entitlement_json = :ejson,
    entitlement_sha256 = :esha,
    shipping_status = CASE WHEN hardware_net_minor > 0 AND shipping_status = 'awaiting_payment' THEN 'pending_shipment' ELSE shipping_status END,
    paid_at = :paid_at,
    updated_at = :now
WHERE id = :id
SQL);
            $stmt->execute([
                ':live' => $isLive,
                ':prov' => $provider,
                ':ref' => $ref,
                ':rsha' => $receiptSha,
                ':ejson' => $entitlementJson,
                ':esha' => $entitlementSha,
                ':paid_at' => $paidAt,
                ':now' => $now,
                ':id' => $orderId,
            ]);
            $this->logEvent($orderId, 'payment.paid', ['provider' => $provider, 'is_live' => $isLive, 'entitlement_sha256' => $entitlementSha]);
            return $this->getOrder($orderId) ?? $order;
        }

        return $order;
    }

    private function logEvent(string $orderId, string $eventType, array $detail): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO order_events (order_id, event_type, detail_json, created_at) VALUES (:oid, :ev, :det, :now)');
        $stmt->execute([
            ':oid' => $orderId,
            ':ev' => $eventType,
            ':det' => json_encode($detail, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
            ':now' => gmdate('c'),
        ]);
    }
}
