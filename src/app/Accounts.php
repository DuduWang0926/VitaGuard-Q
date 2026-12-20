<?php
declare(strict_types=1);

final class ApiError extends RuntimeException {}

function query(PDO $db, string $sql, array $params = []): PDOStatement
{
    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function field(array $data, string $key): string
{
    $value = $data[$key] ?? null;
    if (!is_string($value) || trim($value) === '') {
        throw new ApiError('请填写完整信息', 422);
    }
    return $key === 'password' ? $value : trim($value);
}

function createUser(PDO $db, array $data): int
{
    $username = field($data, 'username');
    $password = field($data, 'password');
    $name = field($data, 'name');
    $role = field($data, 'role');
    if (!preg_match('/^[a-zA-Z0-9_.-]{3,48}$/D', $username)
        || !preg_match('/^.{10,128}$/usD', $password)
        || !preg_match('/^.{1,80}$/uD', $name)
        || !in_array($role, ['admin','doctor','user'], true)) {
        throw new ApiError('请检查账号格式、姓名、角色和密码长度', 422);
    }
    query($db, 'INSERT INTO users(username,name,role,password_hash) VALUES(?,?,?,?)',
        [$username, $name, $role, password_hash($password, PASSWORD_ARGON2ID)]);
    $id = (int)$db->lastInsertId();
    if ($role === 'user') {
        query($db,'INSERT INTO patients(name,owner_id) VALUES(?,?)',[$name,$id]);
        query($db,"INSERT INTO patient_access(user_id,patient_id,relation) VALUES(?,?,'self')",
            [$id,$db->lastInsertId()]);
    }
    return $id;
}

function audit(PDO $db, int $actor, string $event, int $target): void
{
    query($db, 'INSERT INTO audit_logs(actor_id,action,target_id) VALUES(?,?,?)', [$actor,$event,$target]);
}

function renewSession(array $data = []): void
{
    session_regenerate_id(true);
    $_SESSION = $data + ['csrf'=>bin2hex(random_bytes(32)), 'last'=>time()];
}

function login(PDO $db, array $data): void
{
    $username = field($data, 'username');
    $password = field($data, 'password');
    $bucket = hash('sha256', $_SERVER['REMOTE_ADDR'].'|'.strtolower($username).'|'.intdiv(time(), 600));
    $db->exec('DELETE FROM login_limits WHERE created_at < NOW() - INTERVAL 1 DAY LIMIT 100');
    query($db, 'INSERT INTO login_limits(bucket,attempts) VALUES(?,1) ON DUPLICATE KEY UPDATE attempts=attempts+1', [$bucket]);
    if (query($db, 'SELECT attempts FROM login_limits WHERE bucket=?', [$bucket])->fetchColumn() > 8) {
        throw new ApiError('尝试次数过多，请稍后再试', 429);
    }
    $user = query($db, 'SELECT * FROM users WHERE username=?', [$username])->fetch();
    if (!$user) {
        password_hash('invalid', PASSWORD_ARGON2ID);
    }
    if (!$user || !password_verify($password, $user['password_hash']) || !$user['active']) {
        throw new ApiError('账号或密码错误', 401);
    }
    query($db, 'DELETE FROM login_limits WHERE bucket=?', [$bucket]);
    audit($db, $user['id'], 'login', $user['id']);
    renewSession(['uid'=>$user['id'], 'revision'=>$user['revision']]);
}

function currentUser(PDO $db): ?array
{
    if (!isset($_SESSION['uid'])) return null;
    $user = query($db, 'SELECT id,username,name,role,must_change FROM users WHERE id=? AND active=1 AND revision=?',
        [$_SESSION['uid'], $_SESSION['revision']])->fetch();
    if (!$user || time() - $_SESSION['last'] > 1800) {
        renewSession();
        return null;
    }
    if (($_SERVER['HTTP_X_AUTO_REFRESH'] ?? '') !== '1') $_SESSION['last'] = time();
    return $user;
}

function changePassword(PDO $db, int $id, array $data): void
{
    $password = field($data,'password');
    $old = $data['current'] ?? '';
    $hash = query($db,'SELECT password_hash FROM users WHERE id=?',[$id])->fetchColumn();
    if (!is_string($old) || !password_verify($old,$hash)) throw new ApiError('当前密码错误',422);
    if ($old === $password || !preg_match('/^.{10,128}$/usD',$password)) {
        throw new ApiError('请设置不同于当前密码的 10–128 位新密码',422);
    }
    $db->beginTransaction();
    $updated = query($db,'UPDATE users SET password_hash=?,revision=revision+1,must_change=0
        WHERE id=? AND active=1 AND revision=?',
        [password_hash($password,PASSWORD_ARGON2ID),$id,$_SESSION['revision']]);
    if (!$updated->rowCount()) throw new ApiError('请重新登录',401);
    audit($db,$id,'password.change',$id);
    $db->commit();
    renewSession(['uid'=>$id,'revision'=>$_SESSION['revision']+1]);
}
