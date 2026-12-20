#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
# Unique project, no published ports, no persistent test data.
config=$(mktemp)
project="m2test$(openssl rand -hex 6)"
dc() { docker compose --project-directory "$PWD" -p "$project" -f "$config" "$@"; }
trap 'dc down; unlink "$config"' EXIT
sed -e '/container_name:/d' -e '/    ports:/,+1d' -e 's/build: .\/php/image: web-lab-php/' \
    -e 's@- mysql_data:/var/lib/mysql@- type: tmpfs\n        target: /var/lib/mysql@' -e '/^volumes:$/,$d' docker-compose.yml > "$config"
export MYSQL_ROOT_PASSWORD=$(openssl rand -hex 20)
export MYSQL_PASSWORD=$(openssl rand -hex 20)
dc up -d --wait --pull never
dc exec -T php php bin/migrate.php
dc exec -T php php bin/init-admin.php | dc exec -T php php -r "$(tail -n +2 tests/m2.php)"
