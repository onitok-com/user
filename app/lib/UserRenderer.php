<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\User;

require_once __DIR__ . '/UserAuth.php';

/**
 * HTML renderer for the Customer Portal (user.onitok.com).
 */
final class UserRenderer
{
    public static function h(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function render(?array $actor, array $packages, string $selectedPlan, string $csrf, array $cfg, array $orders = [], string $cspNonce = ''): string
    {
        $nonceAttr = $cspNonce !== '' ? ' nonce="' . self::h($cspNonce) . '"' : '';
        $isAuth = $actor !== null;
        $email = $isAuth ? self::h((string)$actor['email']) : '';
        $retParams = UserAuth::sanitizeReturnParams(
            $selectedPlan,
            trim((string)($_GET['device'] ?? '')),
            (int)($_GET['qty'] ?? 0)
        );
        $deviceQuerySuffix = $retParams['device'] !== ''
            ? '&device=' . rawurlencode($retParams['device']) . '&qty=' . $retParams['qty']
            : '';
        $loginHref = '/api.php?op=auth/login'
            . ($retParams['plan'] !== '' ? '&plan=' . rawurlencode($retParams['plan']) : '')
            . $deviceQuerySuffix;
        $payUrl = self::h((string)$cfg['pay_base_url']);

        $pkgJson = json_encode($packages, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '[]';
        $hwJson = json_encode(UserCatalog::hardwareDevices(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '[]';
        $ordersJson = json_encode($orders, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '[]';
        $selectedJson = json_encode($selectedPlan, JSON_HEX_TAG | JSON_HEX_AMP) ?: '""';
        $csrfJson = json_encode($csrf, JSON_HEX_TAG | JSON_HEX_AMP) ?: '""';
        $isAuthJson = $isAuth ? 'true' : 'false';
        $routerApiUrl = rtrim((string)($cfg['router_api_url'] ?? 'https://api.prototypowanie.pl'), '/');
        if ($routerApiUrl === '') {
            $routerApiUrl = 'https://api.prototypowanie.pl';
        }
        $thinClientUrl = self::h($routerApiUrl . '/client/payment-form.js');

        $authBar = $isAuth
            ? '<span class="user-pill">' . $email . '</span> <button id="logoutBtn" class="btn btn-ghost btn-sm" type="button">Wyloguj</button>'
            : '<a class="btn btn-primary btn-sm" href="' . self::h($loginHref) . '">Zaloguj przez PersonAuth</a>';

        $preLoginBanner = '';
        if (!$isAuth) {
            $cards = '';
            foreach ($packages as $p) {
                $isSel = ($selectedPlan === $p['id']);
                $cls = $isSel ? 'pkg-card selected' : 'pkg-card';
                $badge = $isSel ? '<span class="tag ok">WYBRANY Z OFERTY</span>' : (!empty($p['featured']) ? '<span class="tag info">REKOMENDOWANY</span>' : '');
                $cards .= '<div class="' . $cls . '">' . $badge
                    . '<h3>' . self::h((string)$p['name']) . '</h3>'
                    . '<div class="price">' . self::h((string)$p['price_label']) . ' <small>' . self::h((string)$p['unit']) . '</small></div>'
                    . '<p>' . self::h((string)$p['sub_pl']) . '</p>'
                    . '<a class="btn btn-primary" href="' . self::h('/api.php?op=auth/login&plan=' . rawurlencode((string)$p['id']) . $deviceQuerySuffix) . '">Zaloguj i zamów &rarr;</a>'
                    . '</div>';
            }
            $preLoginBanner = <<<HTML
      <div class="hero">
        <div class="pill">membership-before-payment &bull; PersonAuth OTP + PKCE</div>
        <h1>Panel klienta <span class="acc">Onitok</span></h1>
        <p class="lead">Zaloguj się bezhasłowo kodem e-mail (PersonAuth), aby skonfigurować dane firmy / tenanta, złożyć zamówienie z wybranej oferty i opłacić je w portalu <a href="{$payUrl}">pay.onitok.com</a>.</p>
        <div class="actions">
          <a class="btn btn-primary" href="{$loginHref}">Zaloguj się przez PersonAuth (OTP e-mail) &rarr;</a>
          <a class="btn btn-ghost" href="https://onitok.com/#pakiety">&larr; Wróć do oferty onitok.com</a>
        </div>
      </div>
      <h2 style="margin-bottom:14px;">Pakiety zsynchronizowane na żywo z onitok.com</h2>
      <div class="pkg-grid">{$cards}</div>
HTML;
        } else {
            $preLoginBanner = <<<HTML
      <div class="tabs">
        <button class="tab active" data-tab="order" type="button">1. Zamów pakiet</button>
        <button class="tab" data-tab="orders" type="button">2. Moje zamówienia (<span id="ordersCount">0</span>)</button>
        <button class="tab" data-tab="deploy" type="button">3. Wdrożenie i licencja</button>
      </div>

      <section id="tab-order" class="tab-panel active">
        <div class="grid-2">
          <div class="card">
            <h2>1. Subskrypcja oprogramowania Onitok</h2>
            <p class="sub">Oprogramowanie do pobrania (1 organizacja lub mesh dla wielu organizacji). Ceny zsynchronizowane z <a href="https://onitok.com/">onitok.com</a>.</p>
            <div id="pkgSelector" class="pkg-list"></div>
            <h2 style="margin-top:24px;">2. Urządzenia sieciowe <span class="acc">onitok.net</span> (z przesyłką)</h2>
            <p class="sub">Opcjonalnie dobierz urządzenia tworzące lokalną sieć <code>onitok.net</code> (można też kupić same urządzenia). Dostawa w PL: <strong>0 PLN</strong>, UE: 49 PLN netto.</p>
            <div id="hwSelector" class="pkg-list"></div>
          </div>
          <div class="card">
            <h2>Dane do faktury i wdrożenia</h2>
            <form id="orderForm">
              <div class="field">
                <label for="f_nip">NIP / VAT-UE (lub KRS) &mdash; autouzupełnianie</label>
                <div class="nip-row">
                  <input id="f_nip" name="buyer_nip" type="text" placeholder="np. 5252344078, CZ27082440, KRS0000240611">
                  <button id="lookupNipBtn" class="btn btn-ghost" type="button">Pobierz dane firmy</button>
                </div>
              </div>
              <div id="nipStatus" class="lookup-status" aria-live="polite">Wpisz NIP (10 cyfr), VAT-UE (np. DE..., CZ...) lub KRS — nazwa firmy, adres i podatek VAT uzupełnią się automatycznie.</div>
              <div class="field">
                <label for="f_country">Kraj (ISO)</label>
                <select id="f_country" name="buyer_country">
                  <option value="PL" selected>PL — Polska (VAT 23%)</option>
                  <option value="DE">DE — Niemcy (UE)</option>
                  <option value="CZ">CZ — Czechy (UE)</option>
                  <option value="SK">SK — Słowacja (UE)</option>
                  <option value="LT">LT — Litwa (UE)</option>
                  <option value="NL">NL — Holandia (UE)</option>
                  <option value="FR">FR — Francja (UE)</option>
                  <option value="IE">IE — Irlandia (UE)</option>
                  <option value="AT">AT — Austria (UE)</option>
                  <option value="BE">BE — Belgia (UE)</option>
                  <option value="BG">BG — Bułgaria (UE)</option>
                  <option value="HR">HR — Chorwacja (UE)</option>
                  <option value="CY">CY — Cypr (UE)</option>
                  <option value="DK">DK — Dania (UE)</option>
                  <option value="EE">EE — Estonia (UE)</option>
                  <option value="FI">FI — Finlandia (UE)</option>
                  <option value="GR">GR — Grecja (UE)</option>
                  <option value="ES">ES — Hiszpania (UE)</option>
                  <option value="LU">LU — Luksemburg (UE)</option>
                  <option value="LV">LV — Łotwa (UE)</option>
                  <option value="MT">MT — Malta (UE)</option>
                  <option value="PT">PT — Portugalia (UE)</option>
                  <option value="RO">RO — Rumunia (UE)</option>
                  <option value="SI">SI — Słowenia (UE)</option>
                  <option value="SE">SE — Szwecja (UE)</option>
                  <option value="HU">HU — Węgry (UE)</option>
                  <option value="IT">IT — Włochy (UE)</option>
                  <option value="GB">GB — Wielka Brytania (Eksport 0%)</option>
                  <option value="CH">CH — Szwajcaria (Eksport 0%)</option>
                  <option value="NO">NO — Norwegia (Eksport 0%)</option>
                  <option value="US">US — USA / Poza UE (Eksport 0%)</option>
                </select>
              </div>
              <div class="field">
                <label for="f_name">Nazwa firmy / nabywcy</label>
                <input id="f_name" name="buyer_name" type="text" placeholder="Firma Sp. z o.o." required>
              </div>
              <div class="field">
                <label for="f_addr">Adres rozliczeniowy</label>
                <input id="f_addr" name="buyer_address" type="text" placeholder="ul. Przykładowa 1, 00-001 Warszawa">
              </div>
              <div class="field">
                <label for="f_tenant">Domena / identyfikator tenanta (np. firma.internal)</label>
                <input id="f_tenant" name="tenant_slug" type="text" value="firma.internal" required>
              </div>
              <div id="supportWrap" class="field check-row" style="display:none;">
                <label><input id="f_support" name="add_support" type="checkbox"> Dodaj roczne wsparcie i aktualizacje (+2 400 PLN netto)</label>
              </div>
              <div id="shippingWrap" class="ship-box" style="display:none;">
                <h3>Dane do przesyłki urządzeń onitok.net</h3>
                <div class="field check-row">
                  <label><input id="f_ship_same" name="shipping_same_as_billing" type="checkbox" checked> Adres dostawy taki sam jak adres rozliczeniowy</label>
                </div>
                <div id="shippingCustomFields" style="display:none;">
                  <div class="field">
                    <label for="f_ship_recipient">Odbiorca przesyłki</label>
                    <input id="f_ship_recipient" name="shipping_recipient" type="text" placeholder="Imię i nazwisko lub firma">
                  </div>
                  <div class="field">
                    <label for="f_ship_addr">Adres dostawy (ulica, kod, miasto)</label>
                    <input id="f_ship_addr" name="shipping_address" type="text" placeholder="ul. Przykładowa 1, 00-001 Warszawa">
                  </div>
                </div>
                <div class="field" style="margin-bottom:0;">
                  <label for="f_ship_phone">Telefon kontaktowy dla kuriera</label>
                  <input id="f_ship_phone" name="shipping_phone" type="tel" placeholder="+48 600 000 000">
                </div>
              </div>
              <div class="totals-box" id="totalsBox"></div>
              <div id="orderMsg" class="notice" style="display:none;"></div>
              <div class="actions">
                <button id="orderBtn" class="btn btn-primary" type="submit">Utwórz zamówienie i przejdź do płatności &rarr;</button>
              </div>
            </form>
          </div>
        </div>
      </section>

      <section id="tab-orders" class="tab-panel">
        <div class="card">
          <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;">
            <h2>Moje zamówienia i płatności</h2>
            <button id="refreshOrdersBtn" class="btn btn-ghost btn-sm" type="button">Odśwież status</button>
          </div>
          <div id="ordersList"></div>
        </div>
      </section>

      <section id="tab-deploy" class="tab-panel">
        <div class="card">
          <h2>Poświadczenia wdrożeniowe (`onitok.entitlement/v1`) i instalacja</h2>
          <p class="sub">Po opłaceniu zamówienia w portalu <a href="{$payUrl}">pay.onitok.com</a> tutaj pobierzesz podpisane poświadczenie, a paczkę instalacyjną <code>.deb</code> dla Ubuntu/Debian pobierzesz w portalu <a href="https://get.onitok.com/">get.onitok.com</a> (<a href="https://docs.onitok.com/" target="_blank" rel="noopener">docs.onitok.com</a>).</p>
          <div id="deployList"></div>
        </div>
      </section>
HTML;
        }

        return <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Onitok User — Panel klienta, zamówienia i licencje</title>
  <style>
    :root { --bg:#0B1020; --card:#121932; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; --ok:#34D399; --warn:#FBBF24; --err:#F87171; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,sans-serif; background:radial-gradient(1100px 550px at 50% -10%, #192652 0%, var(--bg) 60%); color:var(--text); line-height:1.55; min-height:100vh; }
    a { color:var(--acc); text-decoration:none; } a:hover { text-decoration:underline; }
    header { background:#0f162d; border-bottom:1px solid var(--border); padding:14px 0; }
    .wrap { max-width:1120px; margin:0 auto; padding:0 22px; }
    .nav { display:flex; align-items:center; justify-content:space-between; gap:14px; flex-wrap:wrap; }
    .brand { display:flex; align-items:center; gap:10px; font-weight:800; font-size:1.15rem; color:var(--text); }
    .dot { width:11px; height:11px; border-radius:50%; background:linear-gradient(135deg, var(--acc), var(--ok)); }
    .nav-links { display:flex; align-items:center; gap:16px; font-size:0.9rem; flex-wrap:wrap; } .nav-links a { color:var(--muted); }
    .user-pill { padding:5px 11px; border-radius:999px; background:#0d1429; border:1px solid var(--border); font-size:0.84rem; color:var(--ok); }
    main { padding:32px 0 60px; }
    .hero { margin-bottom:32px; }
    .pill { display:inline-block; padding:4px 12px; border-radius:999px; border:1px solid var(--border); color:var(--acc); font-size:0.8rem; font-weight:600; margin-bottom:12px; }
    h1 { font-size:clamp(1.7rem, 3.2vw, 2.4rem); line-height:1.18; margin-bottom:10px; }
    h2 { font-size:1.22rem; margin-bottom:8px; }
    .acc { color:var(--acc); }
    .lead, .sub { color:var(--muted); font-size:0.94rem; margin-bottom:16px; }
    .actions { display:flex; flex-wrap:wrap; gap:12px; }
    .btn { display:inline-flex; align-items:center; justify-content:center; padding:10px 18px; border-radius:10px; font-weight:600; font-size:0.92rem; border:1px solid transparent; cursor:pointer; }
    .btn-sm { padding:6px 12px; font-size:0.84rem; border-radius:8px; }
    .btn-primary { background:linear-gradient(135deg, var(--acc), #2563eb); color:#fff; }
    .btn-ghost { background:#0e152b; color:var(--text); border-color:var(--border); }
    .pkg-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(240px, 1fr)); gap:16px; }
    .pkg-card { background:var(--card); border:1px solid var(--border); border-radius:14px; padding:20px; display:flex; flex-direction:column; gap:10px; position:relative; }
    .pkg-card.selected { border-color:var(--ok); box-shadow:0 0 0 1px var(--ok); }
    .pkg-card .price { font-size:1.35rem; font-weight:800; }
    .pkg-card .price small { font-size:0.82rem; color:var(--muted); font-weight:500; }
    .pkg-card p { color:var(--muted); font-size:0.9rem; flex:1; }
    .tag { display:inline-block; align-self:flex-start; padding:2px 9px; border-radius:999px; font-size:0.72rem; font-weight:700; }
    .tag.ok { background:rgba(52,211,153,.15); color:var(--ok); border:1px solid rgba(52,211,153,.4); }
    .tag.info { background:rgba(56,189,248,.15); color:var(--acc); border:1px solid rgba(56,189,248,.4); }
    .tag.warn { background:rgba(251,191,36,.15); color:var(--warn); border:1px solid rgba(251,191,36,.4); }
    .tabs { display:flex; gap:10px; flex-wrap:wrap; margin-bottom:20px; }
    .tab { background:#0e152b; color:var(--muted); border:1px solid var(--border); padding:9px 16px; border-radius:10px; font-weight:600; cursor:pointer; }
    .tab.active { background:var(--card); color:var(--text); border-color:var(--acc); }
    .tab-panel { display:none; } .tab-panel.active { display:block; }
    .grid-2 { display:grid; grid-template-columns:1fr 1.15fr; gap:20px; }
    @media (max-width:860px) { .grid-2 { grid-template-columns:1fr; } }
    .card { background:var(--card); border:1px solid var(--border); border-radius:14px; padding:26px; }
    .pkg-list { display:grid; gap:12px; }
    .pkg-opt { display:flex; gap:12px; padding:15px; border:1px solid var(--border); border-radius:10px; background:#0d1429; cursor:pointer; }
    .pkg-opt.active { border-color:var(--acc); background:#131d3b; }
    .pkg-opt p { color:var(--muted); font-size:0.86rem; margin-top:4px; }
    .field { margin-bottom:18px; }
    .field-row { display:grid; grid-template-columns:1fr; gap:14px; }
    .field label { display:block; font-size:0.86rem; color:var(--muted); margin-bottom:7px; font-weight:600; }
    .field input, .field select { width:100%; background:#0b1020; color:var(--text); border:1px solid var(--border); border-radius:10px; padding:11px 13px; font-size:0.95rem; }
    .nip-row { display:flex; gap:10px; align-items:stretch; }
    .nip-row input { flex:1; min-width:0; }
    .nip-row .btn { white-space:nowrap; flex-shrink:0; padding:11px 16px; }
    @media (max-width:560px) { .nip-row { flex-direction:column; } }
    .lookup-status { font-size:0.85rem; color:var(--muted); margin:-6px 0 18px; padding:10px 13px; border-radius:10px; background:#0b1020; border:1px solid var(--border); line-height:1.45; }
    .lookup-status.ok { color:var(--ok); border-color:rgba(52,211,153,.4); background:rgba(52,211,153,.08); }
    .lookup-status.warn { color:var(--warn); border-color:rgba(251,191,36,.4); background:rgba(251,191,36,.08); }
    .lookup-status.err { color:#fecaca; border-color:rgba(248,113,113,.4); background:rgba(248,113,113,.1); }
    .lookup-status.loading { color:var(--acc); border-color:rgba(56,189,248,.4); background:rgba(56,189,248,.08); }
    .check-row label { display:flex; align-items:center; gap:8px; cursor:pointer; color:var(--text); }
    .check-row input { width:auto; }
    .hw-opt { display:flex; justify-content:space-between; align-items:center; gap:12px; padding:14px; border:1px solid var(--border); border-radius:10px; background:#0d1429; }
    .hw-opt.active { border-color:var(--ok); background:#102235; }
    .hw-opt p { color:var(--muted); font-size:0.84rem; margin-top:4px; }
    .hw-qty { display:flex; align-items:center; gap:6px; flex-shrink:0; }
    .hw-qty input { width:62px; text-align:center; background:#0b1020; color:var(--text); border:1px solid var(--border); border-radius:8px; padding:7px 6px; font-size:0.92rem; }
    .ship-box { background:#0d1429; border:1px solid var(--border); border-radius:12px; padding:16px; margin:16px 0; }
    .ship-box h3 { font-size:0.95rem; margin-bottom:12px; color:var(--acc); }
    .totals-box { background:#0b1020; border:1px solid var(--border); border-radius:10px; padding:16px 18px; margin:18px 0; font-size:0.94rem; display:grid; gap:8px; }
    .totals-box div { display:flex; justify-content:space-between; }
    .notice { padding:12px 14px; border-radius:10px; margin-bottom:14px; font-size:0.9rem; border:1px solid var(--border); }
    .notice.ok { background:rgba(52,211,153,.1); border-color:rgba(52,211,153,.4); }
    .notice.err { background:rgba(248,113,113,.12); border-color:rgba(248,113,113,.4); color:#fecaca; }
    .order-item { border:1px solid var(--border); border-radius:12px; padding:16px; margin-bottom:12px; background:#0d1429; }
    .order-top { display:flex; justify-content:space-between; gap:10px; flex-wrap:wrap; margin-bottom:8px; }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.83rem; word-break:break-all; }
    pre.code { background:#090d1a; border:1px solid var(--border); border-radius:10px; padding:12px; overflow-x:auto; font-size:0.82rem; margin-top:10px; }
    footer.onitok-portal-footer { border-top:1px solid var(--border); padding:24px 0 36px; color:var(--muted); font-size:0.84rem; margin-top:24px; }
    .onitok-foot-head { display:flex; flex-wrap:wrap; justify-content:space-between; gap:10px 16px; padding-bottom:12px; border-bottom:1px solid var(--border); margin-bottom:14px; }
    .onitok-foot-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:14px 22px; }
    .onitok-foot-group { display:flex; flex-direction:column; gap:5px; }
    .onitok-foot-group strong { color:var(--text); font-size:0.78rem; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:2px; }
    .onitok-foot-group a, .onitok-foot-head a { color:var(--muted); text-decoration:none; }
    .onitok-foot-group a:hover, .onitok-foot-head a:hover { color:var(--acc); text-decoration:underline; }
  </style>
</head>
<body>
  <header>
    <div class="wrap nav">
      <a class="brand" href="/"><span class="dot"></span><span>onitok <small style="color:var(--acc);font-weight:600;">user</small></span></a>
      <nav class="nav-links">
        <a href="https://onitok.com/">Oferta</a>
        <a href="https://get.onitok.com/">Pobierz (.deb)</a>
        <a href="{$payUrl}">Portal płatności</a>
        <a href="https://docs.onitok.com/">Dokumentacja</a>
        {$authBar}
      </nav>
    </div>
  </header>
  <main>
    <div class="wrap">
{$preLoginBanner}
    </div>
  </main>
  <footer class="onitok-portal-footer">
    <div class="wrap">
      <div class="onitok-foot-head">
        <div><strong>user.onitok.com</strong> &bull; Panel Klienta Onitok</div>
        <div><a href="https://personauth.com/" target="_blank" rel="noopener">PersonAuth SSO</a> &bull; <a href="mailto:info@prototypowanie.pl">info@prototypowanie.pl</a></div>
      </div>
      <div class="onitok-foot-grid">
        <div class="onitok-foot-group">
          <strong>Portale onitok.com</strong>
          <a href="https://onitok.com/">onitok.com</a>
          <a href="https://admin.onitok.com/">admin.onitok.com</a>
          <a href="https://user.onitok.com/">user.onitok.com</a>
          <a href="https://pay.onitok.com/">pay.onitok.com</a>
          <a href="https://get.onitok.com/">get.onitok.com</a>
          <a href="https://docs.onitok.com/" target="_blank" rel="noopener">docs.onitok.com</a>
          <a href="https://status.onitok.com/">status.onitok.com</a>
        </div>
        <div class="onitok-foot-group">
          <strong>Ekosystem onitok.net</strong>
          <a href="https://onitok.net/">onitok.net</a>
          <a href="https://nano.onitok.net/">nano.onitok.net</a>
          <a href="https://pi.onitok.net/">pi.onitok.net</a>
          <a href="https://orin.onitok.net/">orin.onitok.net</a>
          <a href="https://get.onitok.net/">get.onitok.net</a>
          <a href="https://docs.onitok.net/">docs.onitok.net</a>
          <a href="https://nas.onitok.net/">nas.onitok.net</a>
          <a href="https://status.onitok.net/">status.onitok.net</a>
        </div>
        <div class="onitok-foot-group">
          <strong>Infrastruktura i tożsamość</strong>
          <a href="https://personauth.com/" target="_blank" rel="noopener">PersonAuth SSO</a>
          <a href="https://personauth.com/api/v1/portal/menu" target="_blank" rel="noopener">Katalog portali PersonAuth</a>
          <a href="https://status.personauth.com/" target="_blank" rel="noopener">PersonAuth Status</a>
          <a href="https://github.com/semcod/portalhub" target="_blank" rel="noopener">PortalHub</a>
          <a href="https://github.com/semcod/portalmenu" target="_blank" rel="noopener">PortalMenu</a>
        </div>
        <div class="onitok-foot-group">
          <strong>Prawne i kontakt</strong>
          <a href="https://onitok.com/legal/terms.html">Regulamin</a>
          <a href="https://onitok.com/legal/privacy.html">RODO</a>
          <a href="https://onitok.com/legal/dpa.html">DPA</a>
          <a href="https://onitok.com/legal/sla.html">SLA</a>
          <a href="mailto:info@prototypowanie.pl">info@prototypowanie.pl</a>
        </div>
      </div>
    </div>
  </footer>
  <script src="{$thinClientUrl}"></script>
  <script src="https://cdn.jsdelivr.net/gh/semcod/portalmenu@9edbccfa3a311e5256540c6ff184ab5e3ac38edd/portalmenu.js" data-portalmenu data-title="PortalHub • PersonAuth" defer></script>
  <script{$nonceAttr}>
    (function () {
      var PACKAGES = {$pkgJson};
      var HARDWARE_DEVICES = {$hwJson};
      var ORDERS = {$ordersJson};
      var SELECTED_PLAN = {$selectedJson};
      var CSRF = {$csrfJson};
      var IS_AUTH = {$isAuthJson};

      var logoutBtn = document.getElementById('logoutBtn');
      if (logoutBtn) {
        logoutBtn.addEventListener('click', async function () {
          await fetch('/api.php?op=auth/logout', { method: 'POST', headers: { 'X-Onitok-User': '1', 'X-CSRF': CSRF } });
          window.location.href = '/';
        });
      }
      if (!IS_AUTH) return;

      var activePlan = SELECTED_PLAN || (PACKAGES.find(function (p) { return p.featured; }) || PACKAGES[0] || {}).id || 'local-box';

      function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
          return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[c];
        });
      }
      function fmtPln(minor) {
        return (minor / 100).toLocaleString('pl-PL', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' PLN';
      }

      document.querySelectorAll('.tab').forEach(function (btn) {
        btn.addEventListener('click', function () {
          var target = btn.getAttribute('data-tab');
          document.querySelectorAll('.tab').forEach(function (b) { b.classList.toggle('active', b === btn); });
          document.querySelectorAll('.tab-panel').forEach(function (p) { p.classList.toggle('active', p.id === 'tab-' + target); });
        });
      });

      var pkgSelector = document.getElementById('pkgSelector');
      var hwSelector = document.getElementById('hwSelector');
      var supportWrap = document.getElementById('supportWrap');
      var supportChk = document.getElementById('f_support');
      var shippingWrap = document.getElementById('shippingWrap');
      var shipSameChk = document.getElementById('f_ship_same');
      var shippingCustomFields = document.getElementById('shippingCustomFields');
      var shipRecipientIn = document.getElementById('f_ship_recipient');
      var shipAddrIn = document.getElementById('f_ship_addr');
      var shipPhoneIn = document.getElementById('f_ship_phone');
      var hwQty = {};
      HARDWARE_DEVICES.forEach(function (d) { hwQty[d.id] = 0; });
      (function () {
        var qs = new URLSearchParams(window.location.search);
        var devParam = (qs.get('device') || '').trim();
        var qtyParam = Math.max(1, Math.min(50, Number(qs.get('qty') || 1) || 1));
        if (devParam && Object.prototype.hasOwnProperty.call(hwQty, devParam)) {
          hwQty[devParam] = qtyParam;
        }
      })();
      var countrySel = document.getElementById('f_country');
      var nipInput = document.getElementById('f_nip');
      var nameInput = document.getElementById('f_name');
      var addrInput = document.getElementById('f_addr');
      var tenantInput = document.getElementById('f_tenant');
      var lookupBtn = document.getElementById('lookupNipBtn');
      var nipStatus = document.getElementById('nipStatus');
      var totalsBox = document.getElementById('totalsBox');
      var orderBtn = document.getElementById('orderBtn');

      var EU_COUNTRIES = [
        'AT','BE','BG','HR','CY','CZ','DK','EE','FI','FR',
        'DE','GR','HU','IE','IT','LV','LT','LU','MT','NL',
        'PL','PT','RO','SK','SI','ES','SE'
      ];
      var lastLookupKey = '';
      var lastAutoTenant = 'firma.internal';
      var nipDebounceTimer = null;

      function setLookupStatus(cls, text) {
        if (!nipStatus) return;
        nipStatus.className = 'lookup-status' + (cls ? (' ' + cls) : '');
        nipStatus.textContent = text;
      }

      function normalizeLookupCandidate(raw) {
        return String(raw || '')
          .trim()
          .replace(/^(NIP|VAT)\s*:\s*/i, '')
          .replace(/[\s.-]+/g, '')
          .toUpperCase();
      }

      function isReadyIdentifier(clean) {
        return /^\d{10}$/.test(clean) || /^KRS\d{10}$/.test(clean) || /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(clean);
      }

      async function runCompanyLookup(force) {
        var clean = normalizeLookupCandidate(nipInput.value);
        if (!clean) {
          if (force) setLookupStatus('warn', 'Wpisz NIP (10 cyfr), VAT-UE (np. PL..., DE..., CZ...) lub KRS.');
          return;
        }
        if (!force && !isReadyIdentifier(clean)) return;
        var ccHint = (countrySel.value || 'PL').toUpperCase();
        var reqKey = clean + '|' + ccHint;
        if (!force && reqKey === lastLookupKey) return;
        lastLookupKey = reqKey;

        if (lookupBtn) lookupBtn.disabled = true;
        setLookupStatus('loading', 'Sprawdzam dane firmy w rejestrach (EU VIES / MF / KRS)...');
        try {
          var url = '/api.php?op=company/lookup&nip=' + encodeURIComponent(clean) + '&country=' + encodeURIComponent(ccHint);
          var res = await fetch(url, { headers: { 'X-Onitok-User': '1' } });
          var data = await res.json();
          if (!res.ok || !data || !data.ok) {
            throw new Error((data && data.error) || ('Błąd HTTP ' + res.status));
          }
          var comp = data.company || {};
          if (comp.country && countrySel.querySelector('option[value="' + comp.country + '"]')) {
            countrySel.value = comp.country;
          }
          if (comp.nip || comp.vat_id) {
            var preferredId = (comp.country === 'PL' && comp.nip) ? comp.nip : (comp.vat_id || comp.nip);
            if (preferredId && normalizeLookupCandidate(nipInput.value) === clean) {
              nipInput.value = preferredId;
              lastLookupKey = normalizeLookupCandidate(preferredId) + '|' + (countrySel.value || 'PL').toUpperCase();
            }
          }
          if (comp.name) nameInput.value = comp.name;
          if (comp.address) addrInput.value = comp.address;
          if (comp.suggested_tenant_slug) {
            var curTenant = (tenantInput.value || '').trim();
            if (!curTenant || curTenant === 'firma.internal' || curTenant === lastAutoTenant) {
              tenantInput.value = comp.suggested_tenant_slug;
              lastAutoTenant = comp.suggested_tenant_slug;
            }
          }
          updateTotals();
          var suffix = data.cached ? ' [cache]' : (data.source ? (' [' + data.source + ']') : '');
          if (data.found && !data.name_redacted) {
            setLookupStatus('ok', (data.message || 'Uzupełniono dane firmy.') + suffix);
          } else {
            setLookupStatus('warn', (data.message || 'Zweryfikowano numer — sprawdź pola firmy.') + suffix);
          }
        } catch (err) {
          setLookupStatus('err', err.message || 'Nie udało się pobrać danych firmy.');
        } finally {
          if (lookupBtn) lookupBtn.disabled = false;
        }
      }

      function currentPkg() {
        return PACKAGES.find(function (p) { return p.id === activePlan; }) || PACKAGES[0];
      }

      function renderPackages() {
        pkgSelector.innerHTML = PACKAGES.map(function (p) {
          var cls = p.id === activePlan ? 'pkg-opt active' : 'pkg-opt';
          return '<label class="' + cls + '">'
            + '<input type="radio" name="selected_pkg" value="' + esc(p.id) + '"' + (p.id === activePlan ? ' checked' : '') + '>'
            + '<div><strong>' + esc(p.name) + '</strong> &middot; <strong>' + esc(p.price_label) + '</strong> <small>' + esc(p.unit) + '</small>'
            + '<p>' + esc(p.sub_pl) + '</p></div></label>';
        }).join('');
        pkgSelector.querySelectorAll('input[name="selected_pkg"]').forEach(function (inp) {
          inp.addEventListener('change', function () {
            activePlan = inp.value;
            renderPackages();
            updateTotals();
          });
        });
      }

      function renderHardware() {
        if (!hwSelector) return;
        hwSelector.innerHTML = HARDWARE_DEVICES.map(function (d) {
          var q = Number(hwQty[d.id] || 0);
          return '<div class="hw-opt' + (q > 0 ? ' active' : '') + '">'
            + '<div><strong>' + esc(d.name) + '</strong> &middot; <strong>' + esc(d.price_label) + '</strong> <small>netto / szt.</small>'
            + '<p>' + esc(d.sub_pl) + '</p></div>'
            + '<div class="hw-qty">'
            + '<button type="button" class="btn btn-ghost btn-sm" data-hw-dec="' + esc(d.id) + '">&minus;</button>'
            + '<input type="number" min="0" max="50" value="' + q + '" data-hw-in="' + esc(d.id) + '" aria-label="Ilość ' + esc(d.name) + '">'
            + '<button type="button" class="btn btn-ghost btn-sm" data-hw-inc="' + esc(d.id) + '">+</button>'
            + '</div></div>';
        }).join('');
        hwSelector.querySelectorAll('[data-hw-dec]').forEach(function (b) {
          b.addEventListener('click', function () {
            var id = b.getAttribute('data-hw-dec');
            hwQty[id] = Math.max(0, Number(hwQty[id] || 0) - 1);
            renderHardware();
            updateTotals();
          });
        });
        hwSelector.querySelectorAll('[data-hw-inc]').forEach(function (b) {
          b.addEventListener('click', function () {
            var id = b.getAttribute('data-hw-inc');
            hwQty[id] = Math.min(50, Number(hwQty[id] || 0) + 1);
            renderHardware();
            updateTotals();
          });
        });
        hwSelector.querySelectorAll('[data-hw-in]').forEach(function (inp) {
          inp.addEventListener('change', function () {
            var id = inp.getAttribute('data-hw-in');
            hwQty[id] = Math.max(0, Math.min(50, Number(inp.value || 0)));
            renderHardware();
            updateTotals();
          });
        });
      }

      function computeHardwareNet() {
        var sum = 0;
        var count = 0;
        HARDWARE_DEVICES.forEach(function (d) {
          var q = Number(hwQty[d.id] || 0);
          if (q > 0) {
            sum += q * Number(d.net_minor || 0);
            count += q;
          }
        });
        return { net: sum, count: count };
      }

      function updateTotals() {
        var pkg = currentPkg();
        if (!pkg) return;
        supportWrap.style.display = pkg.supports_addon_support ? 'block' : 'none';
        if (!pkg.supports_addon_support) supportChk.checked = false;
        var hw = computeHardwareNet();
        if (shippingWrap) shippingWrap.style.display = hw.count > 0 ? 'block' : 'none';
        if (shippingCustomFields && shipSameChk) {
          shippingCustomFields.style.display = shipSameChk.checked ? 'none' : 'block';
        }
        if (pkg.quote_only && hw.count === 0) {
          totalsBox.innerHTML = '<div><span>Wycena</span><strong>Indywidualna (MSP / Multi-Org)</strong></div>';
          orderBtn.textContent = 'Wyślij zapytanie o wycenę MSP';
          return;
        }
        orderBtn.textContent = 'Utwórz zamówienie i przejdź do płatności →';
        var swNet = pkg.quote_only ? 0 : (pkg.net_minor + (supportChk.checked ? pkg.support_addon_minor : 0));
        var cc = (countrySel.value || 'PL').toUpperCase();
        var shipNet = hw.count > 0 ? (cc === 'PL' ? 0 : (EU_COUNTRIES.indexOf(cc) >= 0 ? 4900 : 9900)) : 0;
        var net = swNet + hw.net + shipNet;
        var cleanVat = (nipInput.value || '').replace(/[\s-]+/g, '').toUpperCase();
        var bps = 2300;
        var rule = 'PL VAT 23%';
        if (cc !== 'PL') {
          if (EU_COUNTRIES.indexOf(cc) >= 0 && /^[A-Z]{2}[A-Z0-9]{6,14}$/.test(cleanVat)) {
            bps = 0; rule = 'EU Reverse Charge 0% (VAT-UE)';
          } else if (EU_COUNTRIES.indexOf(cc) >= 0) {
            bps = 2300; rule = 'EU bez aktywnego VAT-UE (23%)';
          } else {
            bps = 0; rule = 'Eksport usług poza UE (0%)';
          }
        }
        var vat = Math.round(net * (bps / 10000));
        var rows = '<div><span>Pakiet / subskrypcja</span><strong>' + esc(pkg.name) + (swNet > 0 ? (' (' + fmtPln(swNet) + ')') : '') + '</strong></div>';
        if (hw.count > 0) {
          rows += '<div><span>Urządzenia onitok.net (' + hw.count + ' szt.)</span><strong>' + fmtPln(hw.net) + '</strong></div>';
          rows += '<div><span>Przesyłka (' + esc(cc) + ')</span><strong>' + (shipNet === 0 ? '0,00 PLN (Gratis)' : fmtPln(shipNet)) + '</strong></div>';
        }
        rows += '<div><span>Razem netto</span><strong>' + fmtPln(net) + '</strong></div>'
          + '<div><span>' + esc(rule) + '</span><strong>' + fmtPln(vat) + '</strong></div>'
          + '<div><span>Do zapłaty brutto</span><strong>' + fmtPln(net + vat) + '</strong></div>';
        totalsBox.innerHTML = rows;
      }

      function renderOrders() {
        document.getElementById('ordersCount').textContent = String(ORDERS.length);
        var list = document.getElementById('ordersList');
        var deploy = document.getElementById('deployList');
        if (!ORDERS.length) {
          list.innerHTML = '<p class="sub">Brak zamówień. Wybierz pakiet w pierwszej zakładce.</p>';
          deploy.innerHTML = '<p class="sub">Po opłaceniu zamówienia pojawi się tutaj podpisane poświadczenie i konfiguracja wdrożeniowa.</p>';
          return;
        }
        list.innerHTML = ORDERS.map(function (o) {
          var statusTag = o.status === 'paid'
            ? '<span class="tag ok">' + (o.is_live ? 'OPŁACONE (LIVE)' : 'OPŁACONE (SANDBOX)') + '</span>'
            : (o.status === 'awaiting_transfer'
              ? '<span class="tag info">PROFORMA / PRZELEW B2B</span>'
              : (o.status === 'quote_requested' ? '<span class="tag warn">ZAPYTANIE MSP</span>' : '<span class="tag warn">' + esc(o.status) + '</span>'));
          var action = (o.status !== 'paid' && o.status !== 'quote_requested' && o.pay_checkout_url)
            ? '<a class="btn btn-primary btn-sm" href="' + esc(o.pay_checkout_url) + '">Opłać w pay.onitok.com &rarr;</a>'
            : (o.status === 'paid'
              ? '<button class="btn btn-primary btn-sm" type="button" data-goto-deploy="1">Przejdź do wdrożenia i licencji &rarr;</button>'
              : '');
          var shipLine = (Number(o.hardware_net_minor || 0) > 0)
            ? '<div class="sub" style="margin-bottom:8px;">Przesyłka sprzętu: <span class="tag info">' + esc(o.shipping_status || 'pending_shipment') + '</span>'
              + (o.shipping_address ? (' &bull; Adres: ' + esc(o.shipping_address)) : '')
              + (o.tracking_number ? (' &bull; List: <span class="mono">' + esc(o.tracking_number) + '</span>') : '') + '</div>'
            : '';
          return '<div class="order-item">'
            + '<div class="order-top"><div><strong>' + esc(o.plan_name) + '</strong> &middot; <span class="mono">' + esc(o.id) + '</span></div>' + statusTag + '</div>'
            + '<div class="sub" style="margin-bottom:8px;">Tenant: <span class="mono">' + esc(o.tenant_slug) + '</span> &bull; Nabywca: ' + esc(o.buyer_name) + ' &bull; Brutto: <strong>' + fmtPln(Number(o.gross_minor || 0)) + '</strong>'
            + (o.payment_reference ? ' &bull; Ref: <span class="mono">' + esc(o.payment_reference) + '</span>' : '') + '</div>'
            + shipLine
            + '<div class="actions">' + action + '</div>'
            + '</div>';
        }).join('');
        list.querySelectorAll('[data-goto-deploy]').forEach(function (b) {
          b.addEventListener('click', function () {
            var depTab = document.querySelector('[data-tab="deploy"]');
            if (depTab) depTab.click();
          });
        });

        var paid = ORDERS.filter(function (o) { return o.status === 'paid' && o.entitlement_json; });
        if (!paid.length) {
          deploy.innerHTML = '<p class="sub">Brak opłaconych wdrożeń. Dokończ płatność w zakładce „Moje zamówienia”.</p>';
        } else {
          deploy.innerHTML = paid.map(function (o) {
            return '<div class="order-item">'
              + '<div class="order-top"><strong>' + esc(o.plan_name) + ' (' + esc(o.tenant_slug) + ')</strong><span class="tag ok">ENTITLEMENT READY</span></div>'
              + '<div class="sub">SHA-256: <span class="mono">' + esc(o.entitlement_sha256) + '</span></div>'
              + '<div class="actions"><a class="btn btn-ghost btn-sm" href="/api.php?op=orders/entitlement&id=' + encodeURIComponent(o.id) + '">Pobierz entitlement JSON</a></div>'
              + '<pre class="code">onitok-cli init --domain ' + esc(o.tenant_slug) + ' --ingress-port 443\\ncd local-box &amp;&amp; docker compose up -d</pre>'
              + '</div>';
          }).join('');
        }
      }

      supportChk.addEventListener('change', updateTotals);
      countrySel.addEventListener('change', updateTotals);
      if (shipSameChk) shipSameChk.addEventListener('change', updateTotals);

      if (window.PrototypowaniePaymentForm && typeof window.PrototypowaniePaymentForm.bindExisting === 'function') {
        window.PrototypowaniePaymentForm.bindExisting({
          plans: PACKAGES,
          selectedPlan: activePlan,
          lookupUrl: '/api.php?op=company/lookup',
          lookupHeaders: { 'X-Onitok-User': '1' },
          nipInput: nipInput,
          lookupBtn: lookupBtn,
          countrySel: countrySel,
          nipStatus: nipStatus,
          nameInput: nameInput,
          addrInput: addrInput,
          tenantInput: tenantInput
        });
      } else {
        nipInput.addEventListener('input', function () {
          updateTotals();
          clearTimeout(nipDebounceTimer);
          var clean = normalizeLookupCandidate(nipInput.value);
          if (isReadyIdentifier(clean)) {
            nipDebounceTimer = setTimeout(function () { runCompanyLookup(false); }, 550);
          }
        });
        nipInput.addEventListener('blur', function () {
          clearTimeout(nipDebounceTimer);
          if (isReadyIdentifier(normalizeLookupCandidate(nipInput.value))) {
            runCompanyLookup(false);
          }
        });
        nipInput.addEventListener('keydown', function (ev) {
          if (ev.key === 'Enter') {
            ev.preventDefault();
            clearTimeout(nipDebounceTimer);
            runCompanyLookup(true);
          }
        });
        if (lookupBtn) {
          lookupBtn.addEventListener('click', function () {
            clearTimeout(nipDebounceTimer);
            runCompanyLookup(true);
          });
        }
      }
      renderPackages();
      renderHardware();
      updateTotals();
      renderOrders();

      document.getElementById('orderForm').addEventListener('submit', async function (ev) {
        ev.preventDefault();
        var msg = document.getElementById('orderMsg');
        msg.style.display = 'none';
        orderBtn.disabled = true;
        var fd = new FormData(ev.target);
        try {
          var res = await fetch('/api.php?op=orders/create', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-Onitok-User': '1', 'X-CSRF': CSRF },
            body: JSON.stringify({
              plan_id: activePlan,
              tenant_slug: fd.get('tenant_slug'),
              buyer_name: fd.get('buyer_name'),
              buyer_country: fd.get('buyer_country'),
              buyer_nip: fd.get('buyer_nip'),
              buyer_address: fd.get('buyer_address'),
              add_support: supportChk.checked,
              hardware_items: hwQty,
              shipping_same_as_billing: shipSameChk ? shipSameChk.checked : true,
              shipping_recipient: shipRecipientIn ? shipRecipientIn.value : '',
              shipping_address: shipAddrIn ? shipAddrIn.value : '',
              shipping_phone: shipPhoneIn ? shipPhoneIn.value : ''
            })
          });
          var data = await res.json();
          if (!res.ok || !data.ok) throw new Error(data.error || ('Błąd HTTP ' + res.status));
          if (data.checkout_url) {
            window.location.href = data.checkout_url;
            return;
          }
          msg.className = 'notice ok';
          msg.textContent = 'Zapisano zapytanie MSP (' + data.order.id + '). Skontaktujemy się e-mailem.';
          msg.style.display = 'block';
          ORDERS.unshift(data.order);
          renderOrders();
        } catch (e) {
          msg.className = 'notice err';
          msg.textContent = e.message;
          msg.style.display = 'block';
        } finally {
          orderBtn.disabled = false;
        }
      });

      var params = new URLSearchParams(window.location.search);
      if (params.get('order') || params.get('pay_status')) {
        document.querySelector('[data-tab="orders"]').click();
      }

      document.getElementById('refreshOrdersBtn').addEventListener('click', async function () {
        var res = await fetch('/api.php?op=orders&sync=1', { headers: { 'X-Onitok-User': '1' } });
        var data = await res.json();
        if (data && data.ok) {
          ORDERS = data.items || [];
          renderOrders();
        }
      });
    })();
  </script>
</body>
</html>
HTML;
    }
}
