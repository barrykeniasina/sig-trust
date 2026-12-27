#!/usr/bin/env bash
# SIG Digital Trust UAT server: install, start, check, back up and restore.
#
#   ./uat.sh init          Make uat.env, the passwords and the keys (safe to run again)
#   ./uat.sh make-test-ca  Make a private CA and certificate, for a first test without the real one
#   ./uat.sh start         Load the images and start everything (also after an update or a settings change)
#   ./uat.sh status        Check all parts through the HTTPS addresses
#   ./uat.sh users         Show the first accounts and their passwords
#   ./uat.sh sync          Read the employee file again; Entra ID and Outlook too, when they are on
#   ./uat.sh signins       Read Windows sign-ins on the office network (Entra ID sign-in log)
#   ./uat.sh signins --days N   Read everyone's sign-ins of the last N days again (1-30)
#   ./uat.sh seed NAME     Add a prepared staff list, e.g. ./uat.sh seed SigIctsStaffSeeder (safe to run again)
#   ./uat.sh seed NAME preview   Show what it would do and save nothing (IctsWorkforceSeeder and CorporateServicesSeeder)
#   ./uat.sh reminders     Remind people still clocked in to clock out; clear old web clock-in photos;
#                          remind about late approvals; read the Application access groups and the directory when due (cron, every 5 minutes)
#   ./uat.sh reminders-schedule   Run reminders every 5 minutes (cron)
#   ./uat.sh logs [part]   Show the last log lines
#   ./uat.sh stop          Stop everything. The data stays
#   ./uat.sh backup        Stop, copy all data and keys to backups/, start again
#   ./uat.sh backup-share  Set the Windows file share for backups and its account (asks; tests it)
#   ./uat.sh backup-upload Back up, then copy the backup to the file share and remove old ones
#   ./uat.sh backup-schedule   Run backup-upload every day at 02:00 Honiara time (cron)
#   ./uat.sh restore DIR   Replace all data and keys with a backup
#   ./uat.sh reset         Delete ALL data and keys (it asks first)
set -euo pipefail
umask 077
cd "$(dirname "$(readlink -f "$0")")"

RT=runtime
VERSION=$(<VERSION); export VERSION
VOLUMES='postgres redis certify-keys issuer-portal attendance-db'
step() { printf '\n\033[1m== %s\033[0m\n' "$*"; }
ok()   { printf '  \033[32mOK\033[0m    %s\n' "$*"; }
bad()  { printf '  \033[31mFAIL\033[0m  %s\n' "$*"; }
die()  { printf '\033[31mERROR\033[0m %s\n' "$*" >&2; exit 1; }

# ---------------------------------------------------------------- settings
load_env() {
  set -a; . ./uat.env; set +a
  [[ ${DOMAIN:-} =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$ ]] || die "DOMAIN in uat.env is not a valid domain: ${DOMAIN:-empty}"
  # SIG Workforce answers at workforce-<DOMAIN> from 1.1.28; ATTENDANCE_NAME=sigtams keeps the name before it.
  ATTENDANCE_NAME=${ATTENDANCE_NAME:-workforce}
  [[ $ATTENDANCE_NAME =~ ^[a-z0-9]([a-z0-9-]*[a-z0-9])?$ ]] || die "ATTENDANCE_NAME in uat.env is not a valid name: $ATTENDANCE_NAME"
  # A dash, not a dot: a certificate for *.sig.gov.sb covers one level of names only.
  export ATTENDANCE_HOST=$ATTENDANCE_NAME-$DOMAIN ISSUER_HOST=issuer-$DOMAIN VERIFY_HOST=verify-$DOMAIN
  # The names before it (sigtams from 1.1.20, sigtime at first) stay for kiosk tablets (API) and move browsers on.
  local n; OLD_ATTENDANCE_HOSTS=
  for n in sigtams sigtime; do [[ $n == "$ATTENDANCE_NAME" ]] || OLD_ATTENDANCE_HOSTS+="${OLD_ATTENDANCE_HOSTS:+ }$n-$DOMAIN"; done
  export OLD_ATTENDANCE_HOSTS
}
load_settings() {
  [[ -f uat.env && -f $RT/secrets.env ]] || die 'Run "./uat.sh init" first.'
  load_env
  set -a; . ./$RT/secrets.env; set +a
  if [[ ${TEST_ACCOUNTS:-yes} == yes ]]; then export ATTENDANCE_DEMO_PASSWORD=$TEST_ACCOUNTS_PASSWORD; else export ATTENDANCE_DEMO_PASSWORD=; fi
}
dc() { docker compose --env-file uat.env --env-file $RT/secrets.env -f compose.yaml "$@"; }
need_docker() {
  local c; for c in docker openssl curl; do command -v "$c" >/dev/null || die "$c is not installed."; done
  docker info >/dev/null 2>&1 || die 'Docker does not answer. Does it run, and is your user in the "docker" group?'
  docker compose version >/dev/null 2>&1 || die 'The Docker Compose plugin is not installed.'
}

# ---------------------------------------------------------------- init
hex() { openssl rand -hex "$1"; }
make_secrets() {
  [[ -f $RT/secrets.env ]] && { ok 'The passwords exist already'; return; }
  {
    echo '# Made by "./uat.sh init". Secret. Never change these by hand: the databases and the stored photos use them.'
    for n in POSTGRES CERTIFY_DB VERIFY_DB REDIS CERTIFY_KEYSTORE VERIFY_KEYSTORE; do echo "${n}_PASSWORD=$(hex 20)"; done
    # SQL Server wants upper case, lower case, digits and a symbol.
    echo "ATTENDANCE_SA_PASSWORD=Sa1_$(hex 20)"
    echo "ATTENDANCE_DB_PASSWORD=Ap1_$(hex 20)"
    echo "ATTENDANCE_APP_KEY=base64:$(openssl rand -base64 32)"
    echo "ATTENDANCE_ADMIN_PASSWORD=Adm-$(hex 8)"
    echo "TEST_ACCOUNTS_PASSWORD=Uat-$(hex 5)"
    echo "ISSUER_PORTAL_PASSWORD=Iss-$(hex 8)"
    echo "ISSUER_PORTAL_SECRET=$(hex 24)"
  } > $RT/secrets.env
  ok 'Passwords made'
}
make_keys() {
  mkdir -p $RT/keys
  [[ -f $RT/keys/verify.p12 ]] && { ok 'The verifier key exists already'; return; }
  openssl genpkey -algorithm ED25519 -out $RT/keys/verify.key
  openssl req -new -x509 -key $RT/keys/verify.key -out $RT/keys/verify.crt -days 1825 -subj "/C=SB/O=SIG UAT/CN=$VERIFY_HOST"
  openssl pkcs12 -export -inkey $RT/keys/verify.key -in $RT/keys/verify.crt -name sig-uat-verifier \
    -out $RT/keys/verify.p12 -passout "pass:$VERIFY_KEYSTORE_PASSWORD"
  ok 'Verifier key made. The issuer makes its own keys at the first start'
}
make_registry() {
  mkdir -p $RT/registry
  [[ -f $RT/registry/employees.csv ]] && return
  if [[ ${TEST_ACCOUNTS:-yes} == yes ]]; then cp app/config/employees-test.csv $RT/registry/employees.csv
  else head -1 app/config/employees-test.csv > $RT/registry/employees.csv; fi
  ok "$RT/registry/employees.csv made"
}
# Fill in the @@NAME@@ markers of templates/.
render() {
  local f out
  while IFS= read -r f; do
    out=$RT/${f#templates/}; mkdir -p "$(dirname "$out")"
    sed -e "s/@@OLD_ATTENDANCE_HOSTS@@/$OLD_ATTENDANCE_HOSTS/g" -e "s/@@ATTENDANCE_HOST@@/$ATTENDANCE_HOST/g" -e "s/@@ISSUER_HOST@@/$ISSUER_HOST/g" -e "s/@@VERIFY_HOST@@/$VERIFY_HOST/g" "$f" > "$out.new"
    mv "$out.new" "$out"
  done < <(find templates -type f)
}
permissions() {
  # The containers run as other users, so mounted files must be readable for them. runtime/ itself
  # stays closed (700): other users of this server cannot get in.
  chmod -R a+rX app
  local d; for d in gateway registry config wallet-config trust; do [[ ! -d $RT/$d ]] || chmod -R a+rX $RT/$d; done
  chmod 700 $RT; chmod 600 $RT/secrets.env
}
identity() { echo "$ISSUER_HOST $VERIFY_HOST"; }
init() {
  command -v openssl >/dev/null || die 'openssl is not installed.'
  mkdir -p $RT certs backups; chmod 700 $RT certs backups
  if [[ ! -f uat.env ]]; then
    cp uat.env.example uat.env
    ok 'uat.env made. Set DOMAIN in it, then run "./uat.sh init" again.'; return
  fi
  step 'Settings'
  load_env
  # Until the first start nothing is tied to the names, so they may still change.
  if [[ -f $RT/identity && $(<$RT/identity) != "$(identity)" ]]; then
    die "The issuer or verifier name changed (was: $(<$RT/identity)). Issued credentials have the old names. Put them back, or run \"./uat.sh reset\" and install again."
  fi
  make_secrets; load_settings; make_keys; make_registry; render; permissions
  ok "Attendance $ATTENDANCE_HOST, issuer $ISSUER_HOST, verifier $VERIFY_HOST"
  [[ -f certs/server.crt && -f certs/server.key ]] || echo '
Next: put the certificate in certs/server.crt and certs/server.key (see SIG-TRUST-UAT.md, section 3).'
}

# ---------------------------------------------------------------- certificate
# A server certificate from the test CA (certs/ca.key) for all the names.
test_server_cert() {
  local h names=; for h in "$ATTENDANCE_HOST" $OLD_ATTENDANCE_HOSTS "$ISSUER_HOST" "$VERIFY_HOST" localhost; do names+="${names:+,}DNS:$h"; done
  openssl req -new -newkey rsa:2048 -nodes -keyout certs/server.key -out certs/server.csr -subj "/C=SB/O=SIG UAT/CN=$ATTENDANCE_HOST" 2>/dev/null
  openssl x509 -req -in certs/server.csr -CA certs/ca.crt -CAkey certs/ca.key -CAcreateserial -days 365 -out certs/server.crt \
    -extfile <(printf 'subjectAltName=%s\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\nauthorityKeyIdentifier=keyid\n' "$names") 2>/dev/null
  rm -f certs/server.csr certs/ca.srl
}
make_test_ca() {
  load_settings
  [[ ! -f certs/server.crt ]] || die 'certs/server.crt exists already.'
  openssl req -x509 -newkey rsa:3072 -nodes -days 365 -keyout certs/ca.key -out certs/ca.crt -subj '/C=SB/O=SIG UAT/CN=SIG UAT test CA' \
    -addext 'basicConstraints=critical,CA:TRUE,pathlen:0' -addext 'keyUsage=critical,keyCertSign,cRLSign' 2>/dev/null
  test_server_cert
  ok 'Made certs/ca.crt and certs/server.crt. Computers must trust certs/ca.crt. Phones and tablets do not accept it.'
}
install_certificate() {
  [[ -f certs/server.crt && -f certs/server.key ]] || die 'No certificate. Put it in certs/ (see SIG-TRUST-UAT.md, section 3), or run "./uat.sh make-test-ca".'
  # A test certificate made before the name workforce- (1.1.28): make it again from the same test CA,
  # so computers that trust certs/ca.crt keep trusting the server.
  if [[ -f certs/ca.key && -f certs/ca.crt ]] && ! openssl x509 -in certs/server.crt -noout -checkhost "$ATTENDANCE_HOST" | grep -q 'does match' \
     && openssl verify -CAfile certs/ca.crt certs/server.crt >/dev/null 2>&1; then
    test_server_cert
    ok "Test certificate made again for $ATTENDANCE_HOST (same test CA)"
  fi
  cmp -s <(openssl x509 -in certs/server.crt -noout -pubkey) <(openssl pkey -in certs/server.key -pubout) || die 'certs/server.key does not belong to certs/server.crt. The server certificate must come first in the file.'
  local h
  for h in "$ATTENDANCE_HOST" "$ISSUER_HOST" "$VERIFY_HOST"; do
    openssl x509 -in certs/server.crt -noout -checkhost "$h" | grep -q 'does match' || die "The certificate is not valid for $h. Use the *.${DOMAIN#*.} certificate, or one with the three names."
  done
  for h in $OLD_ATTENDANCE_HOSTS; do
    openssl x509 -in certs/server.crt -noout -checkhost "$h" | grep -q 'does match' \
      || echo "  NOTE  The certificate is not valid for the old name $h: kiosk tablets set up with it stop working. Set them up with $ATTENDANCE_HOST."
  done
  openssl x509 -in certs/server.crt -noout -checkend 0 >/dev/null || die 'The certificate has expired.'
  openssl x509 -in certs/server.crt -noout -checkend 2592000 >/dev/null || echo '  NOTE  The certificate expires in less than 30 days.'
  # Phones do not fetch a missing intermediate certificate, so check the chain like they do.
  local trust=(); [[ ! -f certs/ca.crt ]] || trust=(-CAfile certs/ca.crt)
  openssl verify "${trust[@]}" -untrusted certs/server.crt certs/server.crt >/dev/null 2>&1 \
    || die 'The certificate chain is not complete or not trusted. Add the intermediate certificates to certs/server.crt, after the server certificate. For an internal CA, put its certificate in certs/ca.crt.'
  mkdir -p $RT/tls $RT/trust
  cp certs/server.crt certs/server.key $RT/tls/
  rm -f $RT/trust/*; [[ ! -f certs/ca.crt ]] || cp certs/ca.crt $RT/trust/ca.crt
  ok 'The certificate is correct for the three names'
}

# ---------------------------------------------------------------- start
load_images() {
  local i f=images/images.tar.gz missing=() name print old
  # An update package leaves out the images that did not change: re-tag the copy this server has
  # (same layers and creation time; the template is the same as in build-package.py).
  if [[ -f images/IMAGES ]]; then
    while read -r name print; do
      docker image inspect "$name" >/dev/null 2>&1 && continue
      for old in $(docker image ls "${name%%:*}" --format '{{.Repository}}:{{.Tag}}'); do
        if [[ $(docker image inspect -f '{{json .RootFS.Layers}} {{.Created}}' "$old" | sha256sum | cut -d' ' -f1) == "$print" ]]; then
          docker tag "$old" "$name"; break
        fi
      done
    done < images/IMAGES
  fi
  # --profile tools: also the images of the parts run only on demand (backup-upload).
  for i in $(dc --profile tools config --images | sort -u); do docker image inspect "$i" >/dev/null 2>&1 || missing+=("$i"); done
  if ((${#missing[@]})); then
    # An update package has no images: it needs the images of the version before.
    [[ -f $f ]] || die "Images are missing (${missing[*]}), and this package has no $f. Use the -offline package. Nothing changed."
    grep -q " $f\$" SHA256SUMS 2>/dev/null && { grep " $f\$" SHA256SUMS | sha256sum -c --quiet || die 'The package is damaged. Copy it again.'; }
    echo '  Loading the images. This takes 5 to 10 minutes.'
    docker load -q -i "$f" >/dev/null || die 'The images were not loaded. Check the free disk (df -h), then run "./uat.sh start" again.'
    for i in "${missing[@]}"; do docker image inspect "$i" >/dev/null 2>&1 || die "The image $i is not in $f."; done
  fi
  ok 'All images are here'
}
up() { dc up -d --wait --wait-timeout 600 --remove-orphans "$@" || { dc ps -a; die 'A part did not start. See: ./uat.sh logs <part>'; }; }
# The attendance database and its own login. The password goes over standard input, not the command line.
# SQL Server is "healthy" a few seconds before it has opened its databases again: try for a minute.
attendance_database() {
  local i out
  for i in {1..20}; do
    if out=$(attendance_database_sql 2>&1); then ok 'Attendance database and its login'; return; fi
    sleep 3
  done
  printf '%s\n' "$out" | grep -vi password | tail -5 >&2
  die 'The attendance database was not made.'
}
attendance_database_sql() {
  dc exec -T attendance-db bash -c 'SQLCMDPASSWORD="$MSSQL_SA_PASSWORD" /opt/mssql-tools18/bin/sqlcmd -C -S localhost -U sa -b -i /dev/stdin' <<SQL
IF DB_ID('sig_attendance') IS NULL
BEGIN
  CREATE DATABASE sig_attendance;
  ALTER DATABASE sig_attendance SET READ_COMMITTED_SNAPSHOT ON;
END
GO
IF SUSER_ID('sig_attendance') IS NULL
  CREATE LOGIN sig_attendance WITH PASSWORD = '$ATTENDANCE_DB_PASSWORD', DEFAULT_DATABASE = sig_attendance;
GO
USE sig_attendance;
IF USER_ID('sig_attendance') IS NULL CREATE USER sig_attendance FOR LOGIN sig_attendance;
ALTER ROLE db_owner ADD MEMBER sig_attendance;
GO
SQL
}
register_credentials() {
  local f id code method url base=http://certify:8090/v1/certify/credential-configurations
  for f in $RT/config/credentials/*.json; do
    id=$(grep -oE '"credentialConfigKeyId": *"[^"]+"' "$f" | cut -d'"' -f4)
    if dc exec -T gateway curl -s -m 15 "$base/$id" < /dev/null | grep -q '"credentialConfigKeyId"'; then method=PUT url=$base/$id; else method=POST url=$base; fi
    code=$(dc exec -T gateway curl -s -m 30 -X $method -H 'Content-Type: application/json' --data-binary @- "$url" < "$f")
    web "$ISSUER_HOST" /.well-known/openid-credential-issuer | grep -q "\"$id\"" || die "The issuer refused the credential type $id: $code"
    ok "Credential type $id"
  done
}
start() {
  need_docker; load_settings
  step '1/5 Settings, certificate and images'
  [[ ! -f $RT/identity || $(<$RT/identity) == "$(identity)" ]] || die 'The issuer or verifier name changed. Run "./uat.sh init" for the details.'
  make_registry; render; install_certificate; permissions; load_images
  # Containers keep old settings files open: make them again when the files are different.
  # Not app/wallet/: the SIG Identity APK is read from its folder, so a new one needs no restart.
  local now; now=$(cat VERSION compose.yaml; find app $RT/gateway $RT/config $RT/wallet-config $RT/tls $RT/trust -path app/wallet -prune -o -type f -print0 | sort -z | xargs -0 sha256sum)
  now=$(sha256sum <<<"$now")
  if [[ $(cat $RT/applied 2>/dev/null || true) != "$now" ]]; then dc down --remove-orphans >/dev/null 2>&1; fi
  step '2/5 Databases';            up database redis attendance-db; attendance_database
  identity > $RT/identity
  step '3/5 Issuer and verifier';  up certify verify-service verify-ui issuer-portal
  step '4/5 Attendance';           up
  echo "$now" > $RT/applied
  step '5/5 Credential types';     register_credentials
  status
}

# ---------------------------------------------------------------- checks
web() {  # like a browser on the network, but without the DNS server
  local host=$1 path=$2 address=${BIND_ADDRESS:-0.0.0.0}; shift 2
  [[ $address != 0.0.0.0 ]] || address=127.0.0.1
  local ca=(); [[ ! -f certs/ca.crt ]] || ca=(--cacert certs/ca.crt)
  curl -s -m 15 "${ca[@]}" --noproxy '*' --resolve "$host:443:$address" "$@" "https://$host$path"
}
status() {
  load_settings
  local fails=0 c name host path want code
  step 'Addresses'
  for c in "SIG Workforce web app|$ATTENDANCE_HOST|/attendance/|200" "SIG Workforce API|$ATTENDANCE_HOST|/attendance/api/healthz|200" \
           "SIG Workforce database|$ATTENDANCE_HOST|/attendance/api/v1/registrations/departments|200" \
           "Issuer information|$ISSUER_HOST|/.well-known/openid-credential-issuer|200" "Issuer keys|$ISSUER_HOST|/v1/certify/.well-known/jwks.json|200" \
           "Wallet settings|$ISSUER_HOST|/v1/mimoto/allProperties|200" "Card logo|$ISSUER_HOST|/branding/sig-trust-logo.png|200" \
           "Verifier page|$VERIFY_HOST|/|200" "Verifier DID|$VERIFY_HOST|/v1/verify/did.json|200"; do
    IFS='|' read -r name host path want <<<"$c"
    code=$(web "$host" "$path" -o /dev/null -w '%{http_code}' || true)
    if [[ $code == "$want" ]]; then ok "$name"; else bad "$name (HTTP $code): https://$host$path"; fails=$((fails + 1)); fi
  done
  # The old names (before 1.1.28): the API for kiosk tablets, and pages moved to the new name.
  # Only with a gateway that has the old name, and a certificate for it.
  for host in $OLD_ATTENDANCE_HOSTS; do
    grep -qE "server_name ([^;]* )?${host//./\\.}[ ;]" $RT/gateway/default.conf 2>/dev/null \
      && openssl x509 -in certs/server.crt -noout -checkhost "$host" 2>/dev/null | grep -q 'does match' || continue
    code=$(web "$host" /attendance/api/healthz -o /dev/null -w '%{http_code}' || true)
    if [[ $code == 200 ]]; then ok "Old address for kiosk tablets ($host)"; else bad "Old address for kiosk tablets $host (HTTP $code)"; fails=$((fails + 1)); fi
    code=$(web "$host" /attendance/ -o /dev/null -w '%{http_code} %{redirect_url}' || true)
    if [[ $code == "301 https://$ATTENDANCE_HOST/attendance/" ]]; then ok "$host moves browsers to $ATTENDANCE_HOST"; else bad "$host does not move browsers on ($code)"; fails=$((fails + 1)); fi
  done
  # "Get SIG Identity" (1.1.23): the APK that came with an update, unless an admin turned it off.
  # Only with a gateway that has the page (1.1.23 on).
  if grep -q 'location = /get ' $RT/gateway/attendance.inc 2>/dev/null; then
    code=$(web "$ATTENDANCE_HOST" /get -o /dev/null -w '%{http_code}' || true)
    if [[ $code == 302 ]]; then ok "Get SIG Identity page"; else bad "Get SIG Identity page (HTTP $code): https://$ATTENDANCE_HOST/get"; fails=$((fails + 1)); fi
  fi
  if [[ -f app/wallet/SIG-Identity.apk ]]; then
    local info; info=$(web "$ATTENDANCE_HOST" /attendance/api/v1/wallet-app || true)
    code=$(web "$ATTENDANCE_HOST" /attendance/api/v1/wallet-app/SIG-Identity.apk -I -o /dev/null -w '%{http_code} %{content_type}' || true)
    if grep -q '"enabled":false' <<<"$info"; then echo "  NOTE  The SIG Identity download is turned off (Kiosks & accounts)"
    elif [[ $code == "200 application/vnd.android.package-archive" ]] && grep -q '"available":true' <<<"$info"; then
      ok "SIG Identity download, version $(sed -n 's/.*"version":"\([^"]*\)".*/\1/p' <<<"$info")"
    else bad "SIG Identity download (HTTP $code): https://$ATTENDANCE_HOST/get"; fails=$((fails + 1)); fi
  else echo "  NOTE  No SIG Identity APK on this server yet: https://$ATTENDANCE_HOST/get says it is not available"; fi
  if web "$ISSUER_HOST" /.well-known/did.json | grep -q "\"did:web:$ISSUER_HOST\""; then ok "The issuer is did:web:$ISSUER_HOST"; else bad 'The issuer DID is wrong'; fails=$((fails + 1)); fi
  step 'Closed addresses (must give 404)'
  for c in "$ISSUER_HOST|/v1/certify/credential-configurations" "$ISSUER_HOST|/v1/certify/pre-authorized-data" "$ISSUER_HOST|/v1/certify/ledger-search" \
           "$ISSUER_HOST|/v1/certify/actuator/health" "$ISSUER_HOST|/issuer/" "$VERIFY_HOST|/v1/verify/actuator/health" "$VERIFY_HOST|/v1/certify/ledger-search" \
           "$ATTENDANCE_HOST|/issuer/" "$ATTENDANCE_HOST|/v1/certify/credential-configurations"; do
    IFS='|' read -r host path <<<"$c"
    code=$(web "$host" "$path" -o /dev/null -w '%{http_code}' || true)
    if [[ $code == 404 ]]; then ok "$host$path"; else bad "$host$path is open (HTTP $code)"; fails=$((fails + 1)); fi
  done
  step 'Containers'
  local all running; all=$(dc config --services | wc -l); running=$(dc ps --services --status running | wc -l)
  if [[ $all == "$running" ]]; then ok "$running of $all run"; else bad "$running of $all run. See: ./uat.sh logs"; fails=$((fails + 1)); fi
  # Docker must not use addresses of the office network (see section 5 of SIG-TRUST-UAT.md).
  local nets; nets=$({ ip -4 -o addr show docker0 2>/dev/null | awk '{print $4}'; docker network inspect "$(volume default)" "$(volume face)" -f '{{range .IPAM.Config}}{{.Subnet}}{{end}}' 2>/dev/null; } | paste -sd' ')
  if [[ -z $nets ]]; then bad 'The container addresses are not known'; fails=$((fails + 1))
  elif grep -qE '(^| )172\.(1[6-9]|2[0-9]|3[01])\.' <<<"$nets"; then bad "Container addresses: $nets. 172.16-31.x.x is in use on the office network"; fails=$((fails + 1))
  else ok "Container addresses: $nets"; fi
  # Backups on the file share (1.1.21): a reminder when the last copy is more than 2 days old.
  if [[ -n ${BACKUP_SHARE:-} ]]; then
    local last; last=$(cat backups/.last-upload 2>/dev/null || echo 0)
    if (( $(date -u +%s) - last > 2 * 86400 )); then
      echo "  NOTE  No backup was copied to the file share in the last 2 days. See: tail backups/backup.log"
    else ok "Last backup copied to the file share $(( ($(date -u +%s) - last) / 3600 )) hours ago"; fi
  fi
  echo; if ((fails)); then bad "$fails checks failed"; return 1; fi
  echo "All checks passed. Open https://$ATTENDANCE_HOST"
}
users() {
  load_settings
  echo "SIG Workforce, https://$ATTENDANCE_HOST (first passwords: they do not follow later changes)"
  echo "  admin        $ATTENDANCE_ADMIN_PASSWORD"
  [[ ${TEST_ACCOUNTS:-yes} != yes ]] || echo "  officer1, supervisor1, hr1, auditor1    $TEST_ACCOUNTS_PASSWORD"
  echo "Issuer portal, only on this server: https://localhost:${ADMIN_PORT:-9443}/issuer/"
  echo "  operator     $ISSUER_PORTAL_PASSWORD"
}
# Scheduled jobs (cron) write the time of each run to their log. One run of a job at a time, and
# none during a backup (it stops the system): they wait up to 10 minutes for it, then skip.
stamp() { echo "== $(date '+%Y-%m-%d %H:%M:%S %Z') $*"; }
job_lock() {  # $1 job name, $2 file descriptor; returns 1 (skip) when it cannot run now
  eval "exec $2>\"$RT/.job-$1.lock\""
  flock -n "$2" || { stamp "$1 skipped: the previous run is still going"; return 1; }
  [[ -z ${HAVE_BACKUP_LOCK:-} ]] || return 0  # sync runs signins: it holds the lock already
  exec 9>"$RT/.backup.lock"
  flock -s -w 600 9 || { stamp "$1 skipped: a backup is running"; return 1; }
  HAVE_BACKUP_LOCK=1
}
sync() {
  load_settings
  job_lock sync 7 || return 0
  stamp sync
  # No input (< /dev/null): a pasted next command must not be read by these.
  dc exec -T attendance-api php artisan sig:registry-sync < /dev/null
  [[ -z ${ENTRA_CLIENT_SECRET:-} ]] || dc exec -T attendance-api php artisan sig:entra-sync < /dev/null
  [[ ${ATTENDANCE_CALENDAR_DRIVER:-off} == off ]] || dc exec -T attendance-api php artisan attendance:outlook-sync < /dev/null
  signins
}
# Windows sign-ins on the office network from the Entra ID sign-in log (secondary clock-in).
signins() {
  local args=()
  if [[ ${1:-} == --days ]]; then
    [[ ${2:-} =~ ^[0-9]+$ ]] && (( $2 >= 1 && $2 <= 30 )) || die 'Use: ./uat.sh signins --days N (N from 1 to 30)'
    args=(--days "$2")
  elif [[ -n ${1:-} ]]; then
    die "Unknown option for signins: $1 (use --days N)"
  fi
  load_settings
  job_lock signins 8 || return 0
  # An Outlook outage must not stop the existing Windows sign-in job.
  if [[ -n ${ATTENDANCE_OUTLOOK_PILOT:-} ]]; then
    dc exec -T attendance-api php artisan attendance:calendar-read < /dev/null || stamp 'Outlook read failed, see Administration'
  fi
  if [[ -z ${ENTRA_CLIENT_SECRET:-} || -z ${ENTRA_SIGNIN_NETWORKS:-} ]]; then
    stamp 'signins skipped: ENTRA_CLIENT_SECRET or ENTRA_SIGNIN_NETWORKS is not set in uat.env'
    return 0
  fi
  stamp "signins${args[*]:+ ${args[*]}}"
  dc exec -T attendance-api php artisan attendance:signin-sync "${args[@]}" < /dev/null
}

# A prepared staff list from the package (database/seeders). It adds only people not there yet.
seed() {
  [[ ${1:-} =~ ^[A-Z][A-Za-z0-9]*Seeder$ && $1 != DatabaseSeeder ]] || die 'Use: ./uat.sh seed NAME, for example ./uat.sh seed SigIctsStaffSeeder'
  local preview=0
  if [[ -n ${2:-} ]]; then
    # The other lists have no preview: they would save.
    [[ $2 == preview && $1 =~ ^(IctsWorkforce|CorporateServices)Seeder$ ]] || die 'Only IctsWorkforceSeeder and CorporateServicesSeeder can be previewed.'
    preview=1
  fi
  load_settings
  dc exec -T -e SEED_PREVIEW=$preview attendance-api php artisan db:seed --class="Database\\Seeders\\$1" --force < /dev/null
}

# ---------------------------------------------------------------- backup and restore
volume() { echo "${COMPOSE_PROJECT:-sig-trust-uat}_$1"; }
helper() { docker run --rm -i --network none --pull never --entrypoint sh "$@"; }
backup() {
  need_docker; load_settings
  # Waits for a running sync or sign-in read to finish; they do not start while this runs.
  exec 9>"$RT/.backup.lock"
  flock -x -w 1800 9 || die 'A scheduled job has been running for 30 minutes: try again later.'
  stamp backup
  local dir v; dir=backups/$(date +%Y%m%d-%H%M%S); BACKUP_DIR=$dir
  for v in $VOLUMES; do docker volume inspect "$(volume "$v")" >/dev/null 2>&1 || die "Docker volume not found: $(volume "$v")"; done
  mkdir "$dir"
  step 'Backup (the system stops for a short time)'
  trap 'dc start >/dev/null 2>&1 || true' EXIT
  dc stop >/dev/null 2>&1
  for v in $VOLUMES; do
    # No input: a pasted next command must not be read by the copy.
    helper -v "$(volume "$v"):/v:ro" postgres:15-bookworm -c 'tar -C /v -czf - .' < /dev/null > "$dir/$v.tar.gz"; ok "$v"
  done
  tar -czf "$dir/settings-and-keys.tar.gz" uat.env certs $RT; ok 'settings and keys'
  cp VERSION "$dir/VERSION"
  (cd "$dir" && sha256sum -- *.tar.gz VERSION > SHA256SUMS)
  trap - EXIT
  step 'Start again'; up
  # backup-upload: a failed check after the backup is reported, but the copy is still made.
  status || [[ -n ${BACKUP_SOFT_CHECKS:-} ]]
  echo; ok "$dir ($(du -sh "$dir" | cut -f1)). It has ALL records and keys. Copy it to a safe place, not on this server."
}
# ---------------------------------------------------------------- backups on a Windows file share (1.1.21)
# Settings: BACKUP_SHARE in uat.env (//host/share/folder) and the account in backup-share.cred (only
# sigtrust can read it; not inside backups). smbclient runs from the small sig-backup-upload image.
SHARE_CRED=backup-share.cred
KEEP_HERE=7 KEEP_SHARE=30
share_settings() {
  local p=${BACKUP_SHARE:-} rest
  [[ -n $p && -f $SHARE_CRED ]] || die 'No file share set. Run "./uat.sh backup-share" first.'
  p=${p//\\//}; p=${p#//}
  SHARE_HOST=${p%%/*}; rest=${p#*/}; SHARE_NAME=${rest%%/*}; SHARE_DIR=
  [[ $rest != */* ]] || SHARE_DIR=${rest#*/}; SHARE_DIR=${SHARE_DIR%/}
  [[ $SHARE_HOST =~ ^[A-Za-z0-9._-]+$ && $SHARE_NAME =~ ^[A-Za-z0-9._\$-]+$ && $SHARE_DIR =~ ^[A-Za-z0-9._/\ -]*$ ]] \
    || die "BACKUP_SHARE in uat.env is not a share path like //192.168.5.229/sql-backup/sig-tams: $BACKUP_SHARE"
  SHARE_SHOWN="\\\\$SHARE_HOST\\$SHARE_NAME${SHARE_DIR:+\\${SHARE_DIR//\//\\}}"
  docker image inspect "sig-backup-upload:uat-$VERSION" >/dev/null 2>&1 || die 'The upload tool is not loaded: run "./uat.sh start" once after the update.'
}
# smb [-v mount ...] "commands": run smbclient commands in the share folder. No input, no password on the command line.
smb() {
  local mounts=(); while [[ ${1:-} == -v ]]; do mounts+=("$1" "$2"); shift 2; done
  docker run --rm --network host --pull never --user "$(id -u):$(id -g)" -e HOME=/tmp -v "$PWD/$SHARE_CRED:/cred:ro" "${mounts[@]}" \
    "sig-backup-upload:uat-$VERSION" "//$SHARE_HOST/$SHARE_NAME" -A /cred -c "${SHARE_DIR:+cd \"$SHARE_DIR\"; }$1" < /dev/null
}
backup_share() {
  need_docker; load_settings
  local path domain user pass def=${BACKUP_SHARE:-//192.168.5.229/sql-backup/sig-tams} new
  read -rp "File share [$def]: " path; path=${path:-$def}; path=${path//\\//}
  read -rp 'Windows domain of the account (empty if the account is on that computer): ' domain
  read -rp 'User name: ' user
  read -rsp 'Password (not shown): ' pass; echo
  [[ -n $user && -n $pass ]] || die 'User name and password are needed. Nothing changed.'
  [[ $user$domain$pass != *$'\n'* ]] || die 'Line breaks are not allowed. Nothing changed.'
  new=$SHARE_CRED.new
  { echo "username = $user"; echo "password = $pass"; [[ -z $domain ]] || echo "domain = $domain"; } > "$new"; chmod 600 "$new"
  pass=
  BACKUP_SHARE=$path; SHARE_CRED=$new; share_settings
  step "Test $SHARE_SHOWN"
  # The folder is made when it is not there; a test file is written and removed again.
  local folder=$SHARE_DIR
  if [[ -n $folder ]]; then SHARE_DIR= smb "mkdir \"$folder\"" >/dev/null 2>&1 || true; SHARE_DIR=$folder; fi
  echo "SIG Workforce backup test $(date -u)" > backups/.share-test
  smb -v "$PWD/backups/.share-test:/data/test:ro" 'put /data/test sig-tams-share-test.txt; del sig-tams-share-test.txt' \
    || { rm -f "$new" backups/.share-test; die 'The file share did not accept the account or the folder. Nothing changed. Check the path, user name and password.'; }
  rm -f backups/.share-test; mv "$new" backup-share.cred; SHARE_CRED=backup-share.cred
  sed -i '/^BACKUP_SHARE=/d' uat.env; echo "BACKUP_SHARE=$path" >> uat.env
  ok "The file share works: $SHARE_SHOWN. Next: ./uat.sh backup-upload (a first copy), then ./uat.sh backup-schedule"
}
backup_upload() {
  need_docker; load_settings; share_settings
  BACKUP_DIR=; BACKUP_SOFT_CHECKS=1 backup
  [[ -n $BACKUP_DIR && -f $BACKUP_DIR/SHA256SUMS ]] || die 'The backup was not made.'
  local base name file size there old
  base=$(basename "$BACKUP_DIR"); name=sig-tams-$base.tar; file=backups/$name
  tar -C backups -cf "$file" "$base"; size=$(stat -c %s "$file")
  stamp "copy $name to $SHARE_SHOWN"
  # Written under a temporary name first: the share never has half a backup under the real name.
  smb -v "$PWD/$file:/data/$name:ro" "put /data/$name $name.part; rename $name.part $name" >/dev/null \
    || { rm -f "$file"; die "The copy to $SHARE_SHOWN failed. The backup is still in $BACKUP_DIR."; }
  there=$(smb "ls $name" 2>/dev/null | awk -v n="$name" '$1 == n {print $3}')
  [[ $there == "$size" ]] || { rm -f "$file"; die "The copy on the share has the wrong size ($there, not $size). The backup is still in $BACKUP_DIR."; }
  rm -f "$file"; date -u +%s > backups/.last-upload
  ok "$name on $SHARE_SHOWN ($((size / 1048576)) MB)"
  # Keep the newest KEEP_SHARE on the share (only files with this name pattern) and KEEP_HERE here.
  for old in $(smb 'ls sig-tams-*.tar' 2>/dev/null | awk '{print $1}' | grep -E '^sig-tams-[0-9]{8}-[0-9]{6}\.tar$' | sort | head -n -$KEEP_SHARE); do
    smb "del $old" >/dev/null 2>&1 && ok "removed $old from the share (more than $KEEP_SHARE)"
  done
  for old in $(find backups -mindepth 1 -maxdepth 1 -type d -regextype egrep -regex 'backups/[0-9]{8}-[0-9]{6}' | sort | head -n -$KEEP_HERE); do
    rm -rf -- "$old" && ok "removed $old from this server (more than $KEEP_HERE)"
  done
}
# Reminders to clock out, before each schedule ends (ATTENDANCE_CLOCKOUT_REMINDER_MINUTES), and
# web clock-in photos cleared after ATTENDANCE_WEB_CLOCK_PHOTO_DAYS (1.1.25). From 1.1.26 also the
# other background work: late approval steps, Application access groups and the directory. From 1.1.28
# also email copies of announcements and circulars, 25 at a time.
reminders() {
  load_settings
  job_lock reminders 6 || return 0
  local job failed=0
  # Each command decides itself whether it is due. One failure must not stop the others.
  for job in attendance:clockout-reminders attendance:web-clock-photos attendance:approvals access:sync workforce:notice-mail workforce:refresh; do
    [[ $job != workforce:refresh || ${WORKFORCE_REPORTING_ENABLED:-false} == true ]] || continue
    dc exec -T attendance-api php artisan "$job" < /dev/null || { stamp "$job failed"; failed=1; }
  done
  return $failed
}
reminders_schedule() {
  { crontab -l 2>/dev/null | grep -v 'uat.sh reminders' || true
    echo "*/5 * * * * cd $PWD && ./uat.sh reminders >> backups/reminders.log 2>&1"; } | crontab -
  ok 'Every 5 minutes. Check: crontab -l, and tail backups/reminders.log'
}
backup_schedule() {
  load_settings; share_settings
  # The server clock is UTC: 02:00 Honiara (UTC+11, no summer time) is 15:00 UTC. It replaces any
  # other backup line, so there is one backup a night.
  { crontab -l 2>/dev/null | grep -v 'uat.sh backup' || true
    echo "0 15 * * * cd $PWD && ./uat.sh backup-upload >> backups/backup.log 2>&1"; } | crontab -
  ok 'Every day at 02:00 Honiara time (15:00 on the server clock). Check: crontab -l, and tail backups/backup.log'
}
restore() {
  local dir=${1:-} v answer
  [[ -d $dir && -f $dir/SHA256SUMS ]] || die 'Give the backup folder: ./uat.sh restore backups/<name>'
  dir=$(readlink -f "$dir"); need_docker
  (cd "$dir" && sha256sum -c --quiet SHA256SUMS) || die 'The backup is damaged.'
  [[ $(<"$dir/VERSION") == "$VERSION" ]] || echo "  NOTE  The backup is from version $(<"$dir/VERSION"), this package is $VERSION. The database is updated at the start."
  read -rp 'This replaces ALL data and keys on this server. Type "restore" to continue: ' answer
  [[ $answer == restore ]] || die 'Stopped. Nothing changed.'
  step 'Restore'
  if [[ -f uat.env && -f $RT/secrets.env ]]; then load_settings; dc down --remove-orphans >/dev/null 2>&1; fi
  rm -rf $RT; tar -xzf "$dir/settings-and-keys.tar.gz"; rm -f $RT/applied
  load_settings; render; permissions; load_images
  for v in $VOLUMES; do docker volume rm -f "$(volume "$v")" >/dev/null; done
  dc create >/dev/null 2>&1   # makes the empty volumes
  for v in $VOLUMES; do
    helper -v "$(volume "$v"):/v" postgres:15-bookworm -c 'find /v -mindepth 1 -delete; tar -C /v -xzf -' < "$dir/$v.tar.gz"; ok "$v"
  done
  start
}
reset() {
  need_docker; load_settings; local answer
  read -rp "This deletes ALL records, accounts and keys. Type the domain ($DOMAIN) to continue: " answer
  [[ $answer == "$DOMAIN" ]] || die 'Stopped. Nothing changed.'
  dc down -v --remove-orphans; rm -rf $RT
  ok 'Deleted. uat.env, certs/ and backups/ are still here. To install again: ./uat.sh init, then ./uat.sh start'
}

case "${1:-}" in
  init) init ;; make-test-ca) make_test_ca ;; start) start ;; status) status ;; users) users ;; sync) sync ;; signins) shift; signins "$@" ;; seed) shift; seed "$@" ;; reminders) reminders ;; reminders-schedule) reminders_schedule ;;
  logs) load_settings; shift; dc logs --tail 200 "$@" ;;
  stop) load_settings; dc stop ;;
  backup) backup ;; backup-share) backup_share ;; backup-upload) backup_upload ;; backup-schedule) backup_schedule ;; restore) shift; restore "$@" ;; reset) reset ;;
  *) sed -n '2,/^set -e/p' "$0" | grep '^#' | sed 's/^# \{0,1\}//'; [[ -z ${1:-} ]] || exit 2 ;;
esac
