#!/usr/bin/env bash
set -euo pipefail

namespace=librespeed-smoke
helm upgrade --install librespeed "$@" --namespace "$namespace" --create-namespace --wait --timeout 5m
kubectl --namespace "$namespace" rollout status deployment/librespeed --timeout=60s
kubectl --namespace "$namespace" port-forward service/librespeed 18080:8080 &
port_forward_pid=$!
trap 'kill "$port_forward_pid" 2>/dev/null || true' EXIT

base_url=http://127.0.0.1:18080
curl -fsS --retry 10 --retry-connrefused --retry-max-time 30 --max-time 10 "$base_url/" | grep -F '<title>LibreSpeed</title>'
curl -fsS --max-time 10 "$base_url/index-classic.html" | grep -F '<h1>LibreSpeed</h1>'
ping_status=$(curl -fsS --max-time 10 -o /dev/null -w '%{http_code}' "$base_url/backend/empty.php")
test "$ping_status" = 200
download_bytes=$(curl -fsS --max-time 10 "$base_url/backend/garbage.php?ckSize=1" | wc -c)
test "$download_bytes" -eq 1048576
upload_status=$(curl -fsS --max-time 10 -o /dev/null -w '%{http_code}' \
  --data-binary 'librespeed-smoke' "$base_url/backend/empty.php")
test "$upload_status" = 200
