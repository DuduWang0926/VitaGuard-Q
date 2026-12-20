<?php
declare(strict_types=1);

const LINKS = [
    'patient_access' => ['user_id','patient_id'],
    'device_patients' => ['device_id','patient_id'],
    'device_viewers' => ['user_id','device_id'],
];

function positiveId(array $input, string $key): int
{
    $id = filter_var($input[$key] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if (!$id) throw new ApiError('请选择有效对象', 422);
    return $id;
}

function visible(PDO $db, array $user, string $resource, ?int $id = null): array
{
    [$table, $key] = match ($resource) {
        'patients' => ['patient_access','patient_id'],
        'devices' => ['device_viewers','device_id'],
    };
    $args = [];
    $select = $resource === 'patients' ? ',r.owner_id' : '';
    if ($resource === 'devices' && $user['role']==='admin') {
        $select = ',r.device_uid,r.last_seen_at,(r.key_hash IS NOT NULL) AS has_key';
    }
    $sql = "SELECT r.id,r.name$select FROM $resource r WHERE r.deleted_at IS NULL";
    if ($user['role'] !== 'admin') {
        $sql .= " AND EXISTS (SELECT 1 FROM $table a WHERE a.$key=r.id AND a.user_id=? AND a.revoked_at IS NULL)";
        $args[] = $user['id'];
    }
    if ($id !== null) {
        $sql .= ' AND r.id=?';
        $args[] = $id;
    }
    $rows = query($db, $sql.' ORDER BY r.id DESC', $args)->fetchAll();
    if ($id && !$rows) throw new ApiError('无权访问或记录不存在', 404);
    return $rows;
}

function adminList(PDO $db, string $resource): array
{
    return match ($resource) {
        'users' => $db->query('SELECT id,name,username,role,active,must_change FROM users WHERE deleted_at IS NULL ORDER BY id DESC')->fetchAll(),
        'grants' => array_map(fn($t) => $db->query("SELECT * FROM $t WHERE revoked_at IS NULL ORDER BY id DESC")->fetchAll(),
            array_combine(array_keys(LINKS),array_keys(LINKS))),
        'audit' => $db->query('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 100')->fetchAll(),
    };
}

function lockResource(PDO $db, string $table, int $id): void
{
    if (!query($db,"SELECT id FROM $table WHERE id=? AND deleted_at IS NULL FOR UPDATE",[$id])->fetchColumn()) {
        throw new ApiError('档案或设备不存在',404);
    }
}

function archiveResource(PDO $db, string $table, int $id): void
{
    $device = $table === 'devices';
    $clearKey = $device ? ',key_hash=NULL' : '';
    query($db,"UPDATE $table SET deleted_at=NOW()$clearKey WHERE id=?",[$id]);
    $column = $device ? 'device_id' : 'patient_id';
    foreach (LINKS as $link=>$columns) {
        if (in_array($column,$columns,true)) {
            query($db,"UPDATE $link SET revoked_at=NOW() WHERE $column=? AND revoked_at IS NULL",[$id]);
        }
    }
}

function adminWrite(PDO $db, int $actor, string $resource, array $data, ?string &$temporary): int
{
    $action = $data['action'] ?? 'create';
    if ($resource === 'users' && $action === 'create') {
        $id = createUser($db, $data);
    } elseif ($resource === 'users' && in_array($action,['enable','disable','delete','reset','force'],true)) {
        $id = positiveId($data,'id');
        if ($actor === $id) throw new ApiError('不能变更自己的状态',422);
        // Serialize administrator status changes to prevent concurrent mutual lockout.
        $admins = $db->query("SELECT id FROM users WHERE role='admin' AND active=1 FOR UPDATE")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array($actor,$admins,true)) throw new ApiError('权限已失效',403);
        if (!query($db,'SELECT id FROM users WHERE id=? AND deleted_at IS NULL FOR UPDATE',[$id])->fetchColumn()) {
            throw new ApiError('账号不存在',404);
        }
        if ($action === 'delete') {
            query($db,"UPDATE users SET deleted_at=NOW(), active=0,revision=revision+1,
                password_hash='',username=CONCAT('~deleted-',id),name='已删除账号' WHERE id=?",[$id]);
            $profile = query($db,'SELECT id FROM patients WHERE owner_id=? AND deleted_at IS NULL FOR UPDATE',[$id])->fetchColumn();
            if ($profile) {
                archiveResource($db,'patients',$profile);
                audit($db,$actor,'patients.archive',$profile);
            }
            foreach (['patient_access','device_viewers'] as $table) {
                query($db,"UPDATE $table SET revoked_at=NOW() WHERE user_id=? AND revoked_at IS NULL",[$id]);
            }
        } elseif ($action === 'reset') {
            $temporary = bin2hex(random_bytes(10));
            query($db,'UPDATE users SET password_hash=?,must_change=1,revision=revision+1 WHERE id=?',
                [password_hash($temporary,PASSWORD_ARGON2ID),$id]);
        } elseif ($action === 'force') {
            query($db,'UPDATE users SET must_change=1,revision=revision+1 WHERE id=?',[$id]);
        } else {
            query($db,'UPDATE users SET active=?,revision=revision+1 WHERE id=?',[(int)($action==='enable'),$id]);
        }
    } elseif (in_array($resource,['patients','devices'],true)) {
        if ($action !== 'create') {
            $id = positiveId($data,'id');
            lockResource($db,$resource,$id);
        }
        if ($action === 'delete') {
            archiveResource($db,$resource,$id);
        } elseif ($resource === 'devices' && in_array($action,['rotate_key','revoke_key'],true)) {
            $temporary = $action === 'rotate_key' ? bin2hex(random_bytes(32)) : null;
            query($db,'UPDATE devices SET key_hash=? WHERE id=?',
                [$temporary === null ? null : hash('sha256',$temporary),$id]);
        } elseif (in_array($action,['create','rename'],true)) {
            $name = field($data,'name');
            if (!preg_match('/^.{1,80}$/uD',$name)) throw new ApiError('名称最多 80 字',422);
            if ($action === 'rename') {
                query($db,"UPDATE $resource SET name=? WHERE id=?",[$name,$id]);
            } else {
                $sql = $resource === 'patients' ? 'INSERT INTO patients(name) VALUES(?)'
                    : 'INSERT INTO devices(name,device_uid) VALUES(?,UUID())';
                query($db,$sql,[$name]);
                $id = (int)$db->lastInsertId();
            }
        } else throw new ApiError('无效操作',422);
    } elseif ($resource === 'grants') {
        $table = field($data,'type');
        if (!isset(LINKS[$table])) throw new ApiError('无效关系',422);
        $resource = $table;
        if ($action === 'revoke') {
            $id = positiveId($data,'id');
            $extra = $table === 'patient_access' ? " AND relation <> 'self'" : '';
            if (!query($db,"UPDATE $table SET revoked_at=NOW() WHERE id=? AND revoked_at IS NULL$extra",[$id])->rowCount()) {
                throw new ApiError('关联已失效',404);
            }
        } elseif ($action === 'create') {
            [$left,$right] = LINKS[$table];
            $values = [positiveId($data,$left),positiveId($data,$right)];
            $columns = "$left,$right";
            if ($left === 'user_id') {
                $role = query($db,'SELECT role FROM users WHERE id=? AND active=1 FOR UPDATE',[$values[0]])->fetchColumn();
                if (!$role || $role === 'admin') throw new ApiError('请选择有效的非管理员账号',422);
                if ($table === 'patient_access') {
                    $columns .= ',relation';
                    $values[] = $role === 'user' ? 'shared' : 'doctor';
                }
            }
            if ($left === 'device_id') lockResource($db,'devices',$values[0]);
            lockResource($db,$right === 'patient_id' ? 'patients' : 'devices',$values[1]);
            $marks = implode(',',array_fill(0,count($values),'?'));
            query($db,"INSERT INTO $table($columns) VALUES($marks)",$values);
            $id = (int)$db->lastInsertId();
        } else throw new ApiError('无效操作',422);
    } else throw new ApiError('无效操作',422);
    audit($db,$actor,"$resource.$action",$id);
    return $id;
}
