# AGENTS.md — onitok-com/user

Follow `/home/tom/github/AGENTS.md` and `.governance/manifest.json`.
- Keep PersonAuth / HMAC merchant secrets strictly outside Git (on Plesk: `/var/www/vhosts/onitok.com/onitok-user-private/user.config.php` mode `0600`).
- Run `make validate test` and `wellman check` before claiming done.
