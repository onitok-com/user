# onitok-com/user (`https://user.onitok.com/`)

Panel klienta Onitok (`user.onitok.com`): bezhasłowe logowanie PersonAuth OIDC+PKCE S256 (`user-onitok-com`), synchronizacja oferty na żywo z `onitok.com`, konfigurator tenanta i VAT B2B, przekierowanie do portalu płatności [`pay.onitok.com`](https://pay.onitok.com/) przez podpisany protokół HMAC oraz wydawanie poświadczeń wdrożeniowych `onitok.entitlement/v1`.

## Funkcje

- **Membership-before-payment** (`wellmanifest/saas-lifecycle`): dowolny zweryfikowany użytkownik PersonAuth może założyć zamówienie.
- **Live catalog sync:** czyta pakiety i ceny bezpośrednio z `versions.json` (lub `https://onitok.com/?op=config`).
- **Kalkulator VAT B2B:** PL 23%, VAT-UE 0% Reverse Charge, eksport poza UE 0%.
- **Integracja z `pay.onitok.com`:** podpisane żądania `sessions/create`, weryfikacja webhooków HMAC w `api.php?op=pay/webhook`, synchronizacja statusu i generacja podpisanego `onitok.entitlement/v1`.

## Testy i wdrożenie

```bash
make validate   # walidacja ssot/project.ssot.json oraz składni PHP
make test       # test E2E user.onitok.com <-> pay.onitok.com + webhook + entitlement
make publish    # deploy rsync + PHP 8.3 lint + live HTTPS & PersonAuth check
```

## Dokumentacja i standardy

- [Spis dokumentacji (`docs/README.md`)](docs/README.md)
- [Katalog błędów (`errors/README.md`)](errors/README.md)
- [SSOT projektu (`ssot/project.ssot.json`)](ssot/project.ssot.json)
- [Wytyczne dla agentów (`AGENTS.md`)](AGENTS.md)
