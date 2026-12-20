<?php
declare(strict_types=1);
require dirname(__DIR__).'/app/Accounts.php';
require dirname(__DIR__).'/app/Database.php';
$db = Database::connect();
if (!$db->query("SELECT GET_LOCK('init_admin',5)")->fetchColumn()
    || $db->query("SELECT COUNT(*) FROM users WHERE role='admin'")->fetchColumn()) {
    fwrite(STDERR, "管理员已存在或初始化正在执行\n");
    exit(1);
}
$password = bin2hex(random_bytes(12));
$db->beginTransaction();
$id = createUser($db, ['username'=>'admin','name'=>'系统管理员','role'=>'admin','password'=>$password]);
audit($db, $id, 'bootstrap', $id);
$db->commit();
echo "admin\n$password\n";
