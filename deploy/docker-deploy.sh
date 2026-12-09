#!/usr/bin/env bash
# Manual/Forge-equivalent deploy for coopos.ng (Docker). Touches only the coopos-* containers.
# Mirrors the Forge deploy script: build image -> recreate containers -> wait for /up.
# Database migrations run automatically on coopos-app start (docker/entrypoint.sh,
# unless RUN_MIGRATIONS=false).
set -euo pipefail
ROOT="${FORGE_SITE_PATH:-$(cd "$(dirname "$0")/.." && pwd)}"
cd "$ROOT"
TAG=$(git rev-parse --short HEAD)
# --network host: Docker on MP-Main runs with iptables off, so bridge-network builds have no internet.
docker build --network host -t coopos-app:"$TAG" -t coopos-app:latest .
export IMAGE_TAG="$TAG"
docker compose -p coopos -f docker-compose.yml -f docker-compose.prod.yml up -d --remove-orphans --force-recreate
ok=0
for i in $(seq 1 40); do
  if curl -fsS -o /dev/null -H 'Host: coopos.ng' http://127.0.0.1:8088/up; then ok=1; break; fi
  sleep 3
done
[ "$ok" = 1 ] || { echo "coopos-app not healthy"; docker logs --tail 80 coopos-app || true; exit 1; }
echo "Deployed coopos-app:$TAG"
