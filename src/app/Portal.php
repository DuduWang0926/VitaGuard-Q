<?php
declare(strict_types=1);
require __DIR__.'/Accounts.php';
require __DIR__.'/Access.php';

function portal(string $path, bool $write): array
{
    session_start([
        'use_strict_mode'=>1, 'use_only_cookies'=>1, 'cookie_httponly'=>1,
        'cookie_samesite'=>'Lax', 'cookie_secure'=>!empty($_SERVER['HTTPS']),
        'gc_maxlifetime'=>1800,
    ]);
    $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
    $db = Database::connect();
    $user = currentUser($db);
    if ($write) {
        if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            throw new ApiError('会话已过期，请刷新页面',403);
        }
        $data = json_decode(file_get_contents('php://input'),true,16);
        if (!is_array($data)) throw new ApiError('需要 JSON 请求',400);
    }
    if ($path === 'auth/login') {
        login($db,$data);
        $user = currentUser($db);
    }
    if ($path === 'auth/logout') {
        if ($user) audit($db,$user['id'],'logout',$user['id']);
        renewSession();
        $user = null;
    }
    if ($path === 'auth/password') {
        if (!$user) throw new ApiError('请重新登录',401);
        changePassword($db,$user['id'],$data);
        $user = currentUser($db);
    }
    if (str_starts_with($path,'auth/')) return [200,['user'=>$user,'csrf'=>$_SESSION['csrf']]];
    if (!$user) throw new ApiError('请重新登录',401);
    if ($user['must_change']) throw new ApiError('请先修改密码',403);
    if (preg_match("~^(patients|devices)/~",$path)) return history($db,$user,$path);
    if (!str_starts_with($path,'admin/')) {
        $id = isset($_GET['id']) ? positiveId($_GET,'id') : null;
        $rows = visible($db,$user,$path,$id);
        audit($db,$user['id'],"$path.read",$id ?? 0);
        return [200,['items'=>$rows]];
    }
    if ($user['role'] !== 'admin') throw new ApiError('需要管理员权限',403);
    $resource = substr($path,6);
    if (!$write) return [200,['items'=>adminList($db,$resource)]];
    $db->beginTransaction();
    try {
        $id = adminWrite($db,$user['id'],$resource,$data,$temporary);
        $db->commit();
        return [200,$temporary === null ? ['id'=>$id] : ['id'=>$id,'temporary'=>$temporary]];
    } catch (PDOException $e) {
        $db->rollBack();
        if ($e->getCode() === '23000') throw new ApiError('记录重复、关联对象不存在或已拥有本人权限',409);
        throw $e;
    }
}

function registerPortal(Router $router): void
{
    $routes = [
        'GET'=>['auth/me','patients','devices','admin/users','admin/grants','admin/audit'],
        'POST'=>['auth/password','auth/login','auth/logout','admin/users','admin/patients','admin/devices','admin/grants'],
    ];
    foreach ($routes as $method=>$paths) {
        foreach ($paths as $path) {
            $router->add($method,'/api/v1/'.$path,fn()=>portal($path,$method==='POST'));
        }
    }
}
