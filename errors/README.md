# Katalog błędów `onitok-com/user`

| Kod / HTTP | Znaczenie | Działanie naprawcze |
| --- | --- | --- |
| `401` Auth | Brak aktywnej sesji klienta PersonAuth | Zaloguj się przez `/api.php?op=auth/login` |
| `403` CSRF | Brak nagłówka `X-Onitok-User: 1` lub niezgodny `X-CSRF` | Odśwież panel i powtórz żądanie |
| `403` Webhook | Błędny podpis `X-Onitok-Pay-Signature` lub stare okno >300s | Porównaj `merchant_secret` w `user.config.php` i `pay.config.php` |
| `502` PersonAuth | Błąd komunikacji OIDC / odrzucony `client_id=user-onitok-com` | Sprawdź rejestrację klienta `user-onitok-com` w `personauth.config.php` |
| `502` Pay Portal | Błąd utworzenia sesji w `pay.onitok.com` | Sprawdź dostępność `https://pay.onitok.com/api.php?op=healthz` i secret merchanta |
