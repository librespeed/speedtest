#!/usr/bin/env bash
set -euo pipefail

namespace=librespeed-smoke
helm upgrade --install librespeed "$@" --namespace "$namespace" --create-namespace --wait --timeout 5m
kubectl --namespace "$namespace" rollout status deployment/librespeed --timeout=60s
port_forward_log=$(mktemp)
kubectl --namespace "$namespace" port-forward --address 127.0.0.1 service/librespeed :8080 > "$port_forward_log" 2>&1 &
port_forward_pid=$!
trap 'kill "$port_forward_pid" 2>/dev/null || true
      wait "$port_forward_pid" 2>/dev/null || true
      rm -f "$port_forward_log"' EXIT

local_port=
deadline=$((SECONDS + 15))
while kill -0 "$port_forward_pid" 2>/dev/null && (( SECONDS < deadline )); do
  local_port=$(sed -nE 's/^Forwarding from 127\.0\.0\.1:([0-9]+) -> 8080$/\1/p' "$port_forward_log")
  [[ -z "$local_port" ]] || break
  sleep 0.2
done
if [[ -z "$local_port" ]] || ! kill -0 "$port_forward_pid" 2>/dev/null; then
  echo "kubectl port-forward did not establish a listener" >&2
  cat "$port_forward_log" >&2
  exit 1
fi

base_url="http://127.0.0.1:$local_port"
curl -fsS --max-time 10 "$base_url/" | grep -F '<title>LibreSpeed</title>'
curl -fsS --max-time 10 "$base_url/index-classic.html" | grep -F '<h1>LibreSpeed</h1>'
ping_status=$(curl -fsS --max-time 10 -o /dev/null -w '%{http_code}' "$base_url/backend/empty.php")
test "$ping_status" = 200
download_bytes=$(curl -fsS --max-time 10 "$base_url/backend/garbage.php?ckSize=1" | wc -c)
test "$download_bytes" -eq 1048576
upload_status=$(curl -fsS --max-time 10 -o /dev/null -w '%{http_code}' \
  --data-binary 'librespeed-smoke' "$base_url/backend/empty.php")
test "$upload_status" = 200
