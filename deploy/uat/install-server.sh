#!/usr/bin/env bash
# Prepares a new Ubuntu 24.04 server without the internet. Run it one time, as an administrator:
#
#   sudo /opt/sigtrust/sig-trust-uat/install-server.sh
#
# It sets the private addresses of Docker, installs Docker from docker/, and makes the user "sigtrust", who
# owns this folder. It is safe to run again.
set -euo pipefail
# The private addresses of the containers. They must not be in use on the office network. The standard
# addresses of Docker (172.17.x.x and more) are in use on the MoF network: a server with them does not
# answer computers with such an address, also not through SSH. The same range as the CRVS UAT server.
BRIDGE=10.250.220.1/24   # 10.250.220.0 - 10.250.220.255
POOL=10.250.224.0/20     # 10.250.224.0 - 10.250.239.255
APP_USER=sigtrust
cd "$(dirname "$(readlink -f "$0")")"
ok()  { printf '  \033[32mOK\033[0m    %s\n' "$*"; }
note(){ printf '  \033[33mNOTE\033[0m  %s\n' "$*"; }
die() { printf '\033[31mERROR\033[0m %s\n' "$*" >&2; exit 1; }

[[ $EUID == 0 ]] || die 'Run it with sudo.'
. /etc/os-release
[[ $ID == ubuntu && $VERSION_ID == 24.04 && $(dpkg --print-architecture) == amd64 ]] || die "This package is for Ubuntu 24.04 (x86-64), not $PRETTY_NAME."
[[ -f docker/Packages ]] || die 'The folder docker/ is missing. Extract the complete package again.'
sha256sum -c --quiet SHA256SUMS || die 'The package is damaged. Copy it again.'
ok 'The package is complete'

# Before Docker: it makes its first network when it starts.
conf=/etc/docker/daemon.json
if [[ ! -f $conf ]]; then
  mkdir -p /etc/docker
  printf '{\n  "bip": "%s",\n  "default-address-pools": [ { "base": "%s", "size": 24 } ]\n}\n' "$BRIDGE" "$POOL" > $conf
  if [[ -d /sys/class/net/docker0 ]]; then
    systemctl stop docker.socket docker; ip link delete docker0 2>/dev/null || true; systemctl start docker
  fi
elif ! grep -q '"bip"' $conf || ! grep -q '"default-address-pools"' $conf; then
  die "$conf exists, but it does not set the container addresses. Add: \"bip\": \"$BRIDGE\", \"default-address-pools\": [ { \"base\": \"$POOL\", \"size\": 24 } ]"
fi
ok "Container addresses: $(grep -oE '[0-9]+(\.[0-9]+){3}/[0-9]+' $conf | paste -sd' ')"

if docker compose version >/dev/null 2>&1; then
  ok "Docker is here already: $(docker --version)"
else
  # A temporary folder, because the download user of apt cannot read /opt/sigtrust.
  tmp=$(mktemp -d); trap 'rm -rf "$tmp"' EXIT
  cp -r docker "$tmp/repo"; mkdir -p "$tmp/lists/partial"; chmod -R a+rX "$tmp"
  echo "deb [trusted=yes] file:$tmp/repo ./" > "$tmp/sigtrust.list"
  apt_local() { DEBIAN_FRONTEND=noninteractive apt-get -o Dir::Etc::sourcelist="$tmp/sigtrust.list" -o Dir::Etc::sourceparts=/dev/null -o Dir::State::lists="$tmp/lists" "$@"; }
  { apt_local update && apt_local install -y --no-install-recommends docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin iptables pigz curl openssl; } \
    > /var/log/sigtrust-install.log 2>&1 || { tail -15 /var/log/sigtrust-install.log; die 'Docker was not installed. The full log is /var/log/sigtrust-install.log.'; }
  ok "Installed: $(docker --version)"
fi
if [[ -d /run/systemd/system ]]; then systemctl enable --now docker >/dev/null 2>&1 || die 'Docker does not start. See: journalctl -u docker'; ok 'Docker starts with the server'; fi
if [[ -d /sys/class/net/docker0 ]]; then
  addr=$(ip -4 -o addr show docker0 | awk '{print $4}')
  [[ $addr == "$BRIDGE" ]] && ok "docker0 uses $addr" || note "docker0 uses $addr, not $BRIDGE. Restart Docker: sudo systemctl restart docker"
fi

id $APP_USER >/dev/null 2>&1 || useradd --create-home --shell /bin/bash $APP_USER
usermod -aG docker $APP_USER
chown -R $APP_USER:$APP_USER "$PWD"; chmod 750 "$PWD"
[[ $(dirname "$PWD") == /opt/sigtrust ]] && { chown $APP_USER:$APP_USER /opt/sigtrust; chmod 750 /opt/sigtrust; }
ok "User $APP_USER"

mem=$(awk '/MemTotal/{print int($2/1048576+0.5)}' /proc/meminfo); disk=$(df -BG --output=avail "$PWD" | tail -1 | tr -dc 0-9)
((mem >= 8)) && ok "Memory: $mem GB" || note "Memory: $mem GB. The system needs 8 GB. With less, parts can stop."
((disk >= 25)) && ok "Free disk: $disk GB" || note "Free disk: $disk GB. Use 25 GB or more."
if ss -ltnH 2>/dev/null | awk '{print $4}' | grep -qE ':(80|443)$'; then note 'Port 80 or 443 is in use. See: sudo ss -ltnp'; fi
echo "
Next:  sudo -iu $APP_USER
       cd $PWD
       ./uat.sh init"
