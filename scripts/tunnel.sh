#!/usr/bin/env bash
# Start/stop/status for the dedicated SIG Cloudflare Tunnel (does not touch the
# OpenCRVS tunnel). Usage: scripts/tunnel.sh start|stop|status
set -euo pipefail
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)"
config="$root/deploy/cloudflared/config.yml"
creds="$root/.local/cloudflared/tunnel.json"
pidfile="$root/.local/cloudflared/tunnel.pid"
log="$root/.local/cloudflared/tunnel.log"
running() { [[ -f "$pidfile" ]] && kill -0 "$(cat "$pidfile")" 2>/dev/null; }
case "${1:-status}" in
  start)
    running && { echo "already running (pid $(cat "$pidfile"))"; exit 0; }
    cloudflared tunnel --config "$config" ingress validate
    nohup cloudflared tunnel --no-autoupdate --config "$config" run \
      --credentials-file "$creds" sig-digital-trust >>"$log" 2>&1 &
    echo $! >"$pidfile"; echo "started (pid $!), log: $log" ;;
  stop)
    running && kill "$(cat "$pidfile")" && echo stopped || echo "not running"
    rm -f "$pidfile" ;;
  status)
    running && echo "running (pid $(cat "$pidfile"))" || echo "not running"
    cloudflared tunnel --config "$config" info 4cae6451-ad27-407a-b679-d1be10069d55 2>&1 | grep -v -i outdated || true ;;
  *) echo "usage: $0 start|stop|status" >&2; exit 2 ;;
esac
