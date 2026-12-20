<?php
declare(strict_types=1);

function limitUploads(PDO $db, string $source, int $limit): void
{
    $bucket = hash('sha256',$source.'|'.intdiv(time(),60),true);
    query($db,'INSERT INTO ingest_limits(bucket,attempts) VALUES(?,1)
        ON DUPLICATE KEY UPDATE attempts=attempts+1',[$bucket]);
    $count = query($db,'SELECT attempts FROM ingest_limits WHERE bucket=?',[$bucket])->fetchColumn();
    if ($count===1) $db->exec('DELETE FROM ingest_limits WHERE created_at<NOW()-INTERVAL 1 HOUR LIMIT 100');
    if ($count>$limit) {
        header('Retry-After: '.(60-time()%60));
        throw new ApiError('rate_limited',429);
    }
}

function upload(bool $ambient): array
{
    $db = Database::connect();
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    $hash = preg_match('/^Bearer ([0-9a-f]{64})$/D',$auth,$m) ? hash('sha256',$m[1]) : null;
    $lookup = 'SELECT id FROM devices WHERE key_hash=? AND deleted_at IS NULL';
    $device = $hash ? query($db,$lookup,[$hash])->fetchColumn() : false;
    if (!$device) {
        limitUploads($db,'ip:'.$_SERVER['REMOTE_ADDR'],60);
        throw new ApiError('invalid_device_key',401);
    }
    limitUploads($db,"device:$device",120);
    $row = Readings::parse($ambient);
    $db->beginTransaction();
    try {
        // Serialize retries and key changes on this device, including rotation during validation.
        if (query($db,$lookup.' FOR UPDATE',[$hash])->fetchColumn() !== $device) {
            throw new ApiError('invalid_device_key',401);
        }
        if (!$ambient) {
            $bound = query($db,'SELECT b.id FROM device_patients b JOIN patients p ON p.id=b.patient_id
                WHERE b.device_id=? AND b.patient_id=? AND b.revoked_at IS NULL AND p.deleted_at IS NULL FOR SHARE',
                [$device,$row['patient_id']])->fetchColumn();
            if (!$bound) throw new ApiError('patient_not_bound',403);
        }
        $table = $ambient ? 'environment_readings' : 'measurements';
        $digest = hash('sha256',json_encode($row,JSON_THROW_ON_ERROR),true);
        $old = query($db,"SELECT id,payload_hash FROM $table WHERE device_id=? AND event_id=?",
            [$device,$row['event_id']])->fetch();
        if ($old) {
            if (!hash_equals($old['payload_hash'],$digest)) throw new ApiError('event_conflict',409);
            $id = $old['id'];
        } else {
            $row['device_id']=$device;
            $row['payload_hash']=$digest;
            $columns=implode(',',array_keys($row));
            $marks=implode(',',array_fill(0,count($row),'?'));
            query($db,"INSERT INTO $table ($columns) VALUES ($marks)",array_values($row));
            $id=(int)$db->lastInsertId();
        }
        query($db,'UPDATE devices SET last_seen_at=UTC_TIMESTAMP(6) WHERE id=?',[$device]);
        $db->commit();
        return [$old?200:201,['id'=>$id,'event_id'=>$row['event_id'],'duplicate'=>(bool)$old]];
    } catch (Throwable $e) {
        $db->rollBack();
        if ($e instanceof ApiError) error_log("Upload rejected device=$device reason=".$e->getMessage());
        throw $e;
    }
}
