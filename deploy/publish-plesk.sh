#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
PLESK_HOST="${PLESK_HOST:-plesk}"
VHOST_ROOT="${VHOST_ROOT:-/var/www/vhosts/onitok.com}"
HTTPDOCS_DIR="${VHOST_ROOT}/user.onitok.com"
APP_LIB_DIR="${VHOST_ROOT}/onitok-user-app/lib"
PRIVATE_DIR="${VHOST_ROOT}/onitok-user-private"
USER_OWNER="${USER_OWNER:-onitok.com_iph20yrpw5o:psacln}"
VHOST_OWNER="${VHOST_OWNER:-onitok.com_iph20yrpw5o:psaserv}"

RSYNC_OPTS=(-rlvz --no-owner --no-group --omit-dir-times --delete)

echo "=== 1. Ensuring Plesk user.onitok.com directories exist ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "mkdir -p ${APP_LIB_DIR} ${HTTPDOCS_DIR} ${PRIVATE_DIR} && chown ${USER_OWNER} ${PRIVATE_DIR} && chmod 700 ${PRIVATE_DIR}"

echo "=== 2. Syncing customer portal libraries -> ${APP_LIB_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" "${ROOT_DIR}/app/lib/" "${PLESK_HOST}:${APP_LIB_DIR}/"

echo "=== 3. Syncing customer portal public controllers -> ${HTTPDOCS_DIR}/ ==="
rsync "${RSYNC_OPTS[@]}" --exclude='.php-ini' --exclude='.php-version' --exclude='index.html' "${ROOT_DIR}/app/public/" "${PLESK_HOST}:${HTTPDOCS_DIR}/"

echo "=== 4. Removing placeholder index.html & enforcing Plesk ownership ==="
ssh -o BatchMode=yes "${PLESK_HOST}" "
  rm -f ${HTTPDOCS_DIR}/index.html
  chown ${VHOST_OWNER} ${HTTPDOCS_DIR}
  chmod 750 ${HTTPDOCS_DIR}
  chown -R ${USER_OWNER} ${VHOST_ROOT}/onitok-user-app ${HTTPDOCS_DIR}/index.php ${HTTPDOCS_DIR}/api.php ${HTTPDOCS_DIR}/auth-callback.php
  find ${VHOST_ROOT}/onitok-user-app ${HTTPDOCS_DIR} -type f ! -name '.php-*' -exec chmod 644 {} +
  find ${VHOST_ROOT}/onitok-user-app ${HTTPDOCS_DIR} -mindepth 1 -type d -exec chmod 755 {} +
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/UserConfig.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/UserCatalog.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/CompanyLookup.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/UserAuth.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/UserStore.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/PayClient.php
  /opt/plesk/php/8.3/bin/php -l ${APP_LIB_DIR}/UserRenderer.php
  /opt/plesk/php/8.3/bin/php -l ${HTTPDOCS_DIR}/index.php
  /opt/plesk/php/8.3/bin/php -l ${HTTPDOCS_DIR}/auth-callback.php
  /opt/plesk/php/8.3/bin/php -l ${HTTPDOCS_DIR}/api.php
"

echo "=== 5. Verifying live HTTPS https://user.onitok.com/ ==="
curl -4 --max-time 10 -sfI https://user.onitok.com/ | head -n 6
curl -4 --max-time 10 -sf https://user.onitok.com/api.php?op=healthz
echo ""
curl -4 --max-time 10 -sf https://user.onitok.com/api.php?op=catalog | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['ok'] and len(d['packages'])>=3; print('catalog plans:', [p['id'] for p in d['packages']])"
UNAUTH_CODE="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' https://user.onitok.com/api.php?op=orders)"
test "${UNAUTH_CODE}" = "401"
echo "unauth /api.php?op=orders -> HTTP ${UNAUTH_CODE}"
AUTH_LOC="$(curl -4 --max-time 10 -s -o /dev/null -D - 'https://user.onitok.com/api.php?op=auth/login&plan=local-box' | awk '/^[Ll]ocation:/{print $2}' | tr -d '\r')"
echo "auth redirect -> ${AUTH_LOC}"
AUTH_CODE="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' "${AUTH_LOC}")"
test "${AUTH_CODE}" = "200"
echo "personauth authorize -> HTTP ${AUTH_CODE}"
curl -4 --max-time 10 -sf 'https://user.onitok.com/api.php?op=company/lookup&nip=5252344078' | python3 -c "import sys,json; d=json.load(sys.stdin); assert d['ok'] and d['found'] and 'GOOGLE' in d['company']['name'].upper(); print('company/lookup PL ok:', d['company']['name'])"
BAD_NIP_CODE="$(curl -4 --max-time 10 -so /dev/null -w '%{http_code}' 'https://user.onitok.com/api.php?op=company/lookup&nip=1234567890')"
test "${BAD_NIP_CODE}" = "422"
echo "invalid NIP -> HTTP ${BAD_NIP_CODE}"
echo "=== Published https://user.onitok.com/ successfully ==="
