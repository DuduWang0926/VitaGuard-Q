<?php
declare(strict_types=1);

function history(PDO $db,array $user,string $path): array
{
    [$resource,$rawId,$mode]=explode('/',$path);
    $id=positiveId(['id'=>$rawId],'id');
    visible($db,$user,$resource,$id);
    $ambient=$resource==='devices';
    $table=$ambient?'environment_readings':'measurements';
    $column=$ambient?'device_id':'patient_id';
    $metrics=array_keys($ambient?Readings::AMBIENT:Readings::VITALS);
    $where="$column=?";
    $params=[$id];
    $order=' ORDER BY measured_at DESC,id DESC';
    audit($db,$user['id'],"$resource.$mode",$id);
    if ($mode==='latest') {
        $latest=[];
        foreach ($metrics as $metric) {
            $row=query($db,"SELECT id,device_id,measured_at,$metric FROM $table
                WHERE $where AND $metric IS NOT NULL $order LIMIT 1",$params)->fetch();
            $latest[$metric]=$row?[
                'value'=>$row[$metric]+0,'id'=>$row['id'],'device_id'=>$row['device_id'],
                'measured_at'=>Readings::iso($row['measured_at'])
            ]:null;
        }
        return [200,['latest'=>$latest]];
    }
    foreach (['from'=>'>=','to'=>'<'] as $key=>$op) {
        if (isset($_GET[$key])) {
            $where.=" AND measured_at $op ?";
            $params[]=Readings::timestamp($_GET[$key]);
        }
    }
    if (isset($_GET['metric'])) {
        $metric=$_GET['metric'];
        if (!in_array($metric,$metrics,true)) throw new ApiError('invalid_metric',422);
        $where.=" AND $metric IS NOT NULL";
    }
    if (isset($_GET['before'])) {
        $cursor=query($db,"SELECT measured_at,id FROM $table WHERE $column=? AND id=?",
            [$id,positiveId($_GET,'before')])->fetch();
        if (!$cursor) throw new ApiError('invalid_cursor',422);
        $where.=' AND (measured_at,id)<(?,?)';
        $params[]=$cursor['measured_at'];
        $params[]=$cursor['id'];
    }
    $limit=isset($_GET['limit'])?positiveId($_GET,'limit'):50;
    if ($limit>200) throw new ApiError('invalid_limit',422);
    $fields=implode(',',$metrics);
    $items=query($db,"SELECT id,device_id,measured_at,received_at,$fields FROM $table
        WHERE $where $order LIMIT ".($limit+1),$params)->fetchAll();
    $next=null;
    if (count($items)>$limit) {
        array_pop($items);
        $next=end($items)['id'];
    }
    foreach ($items as &$row) {
        foreach ($metrics as $key) if (isset($row[$key])) $row[$key]+=0;
        foreach (['measured_at','received_at'] as $key) $row[$key]=Readings::iso($row[$key]);
    }
    return [200,['items'=>$items,'next_before'=>$next]];
}
