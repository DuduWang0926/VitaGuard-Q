#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
# Unique project, loopback only, no persistent test data.
config=$(mktemp)
project="m3test$(openssl rand -hex 6)"
dc() { docker compose --project-directory "$PWD" -p "$project" -f "$config" "$@"; }
trap 'dc down; unlink "$config"' EXIT
sed -e '/container_name:/d' -e 's/8080:80/127.0.0.1::80/' -e 's/build: .\/php/image: web-lab-php/' \
    -e 's@- mysql_data:/var/lib/mysql@- type: tmpfs\n        target: /var/lib/mysql@' -e '/^volumes:$/,$d' docker-compose.yml > "$config"
export MYSQL_ROOT_PASSWORD=$(openssl rand -hex 20)
export MYSQL_PASSWORD=$(openssl rand -hex 20)
dc up -d --wait --pull never
dc exec -T php php bin/migrate.php
port=$(dc port nginx 80 | cut -d: -f2)
dc exec -T php php bin/init-admin.php | tools/python.sh tests/m3.py "http://127.0.0.1:$port"
