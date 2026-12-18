#!/usr/bin/env bash
# Runs in a clean ubuntu:24.04 container (see build-package.py). Downloads Docker and everything that it
# needs, and makes a small apt repository in /out. apt checks the signatures of Docker and Ubuntu.
set -euo pipefail
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq --no-install-recommends ca-certificates curl dpkg-dev gpg >/dev/null
curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
gpg --show-keys --with-colons /etc/apt/keyrings/docker.asc | grep -q '^fpr:*9DC858229FC7DD38854AE2D88D81803C0EBFCD88:' || { echo 'Wrong Docker key'; exit 1; }
echo 'deb [arch=amd64 signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu noble stable' > /etc/apt/sources.list.d/docker.list
apt-get update -qq
cd /out
names='docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin iptables pigz curl openssl ca-certificates'
all=$(apt-cache depends --recurse --no-recommends --no-suggests --no-conflicts --no-breaks --no-replaces --no-enhances $names | grep -E '^[a-z0-9]' | grep -v ':i386' | sort -u)
for p in $all; do
  # Skip the base packages that each Ubuntu has, but keep the libraries that can have a newer version.
  case $p in dpkg|bash|coreutils|init-system-helpers|base-files|perl*|libperl*|debconf*|cdebconf*|apt|libc6|libc-bin|gcc-*|libgcc*|libstdc*|systemd*|libsystemd*|udev) continue ;; esac
  apt-get download -qq "$p" 2>/dev/null || true
done
dpkg-scanpackages -m . > Packages 2>/dev/null
ls docker-ce_* containerd.io_* docker-ce-cli_* docker-buildx-plugin_* docker-compose-plugin_* iptables_* >/dev/null
chown -R "$OWNER" /out
