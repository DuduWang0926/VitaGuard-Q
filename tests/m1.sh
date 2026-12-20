#!/bin/sh
set -eu
cd "$(dirname "$0")/.."
docker compose config -q
docker compose exec -T nginx nginx -t
docker compose exec -T php sh -c "php -l app/*.php bin/*.php public/*.php"
docker compose exec -T php php bin/migrate.php
docker compose exec -T php php bin/migrate.php
docker compose exec -T php php <<'PHP'
<?php
require 'app/Database.php';
$db = Database::connect();
$roles = $db->query('SELECT code, label FROM roles ORDER BY code')->fetchAll(PDO::FETCH_KEY_PAIR);
if ($roles !== ['admin'=>'网站管理员','doctor'=>'医生','user'=>'使用者']) exit(1);
echo "Roles OK\n";
PHP
check() {
    actual=$(curl -sS --max-time 6 -o /dev/null -w '%{http_code}' -X "$1" "http://localhost:8080$2")
    echo "$1 $2 $actual"
    test "$actual" = "$3"
}
check GET / 200
check GET /api/v1/health 200
check POST /api/v1/health 405
for path in /.env /app/Database.php /bin/migrate.php /index.php /missing; do
    check GET "$path" 404
done
curl -fsS http://localhost:8080/api/v1/health | grep -Fx '{"status":"ok"}'
