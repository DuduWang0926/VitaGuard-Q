<?php
function verify($ok, $label) {
    if (!$ok) throw new Exception($label);
}
class Client {
    private $cookie = '';
    private $csrf = '';
    function call($path, $body=null, $status=200) {
        $ctx = stream_context_create(['http'=>[
            'method'=>$body===null?'GET':'POST',
            'header'=>"Cookie: $this->cookie\r\nContent-Type: application/json\r\nX-CSRF-Token: $this->csrf",
            'content'=>$body===null?'':json_encode($body),
            'ignore_errors'=>true,
        ]]);
        $raw=file_get_contents("http://nginx/api/v1/$path",false,$ctx);
        $headers=http_get_last_response_headers();
        verify(str_contains($headers[0]," $status "),"$path expected $status received ".$headers[0]);
        foreach ($headers as $header) {
            if (preg_match('/^Set-Cookie: ([^;]+)/i',$header,$m)) $this->cookie=$m[1];
        }
        $result=json_decode($raw,true,flags:JSON_THROW_ON_ERROR);
        $this->csrf=$result['csrf']??$this->csrf;
        return $result;
    }
    function login($username,$password) {
        $this->call('auth/me');
        $old=$this->cookie;
        $this->call('auth/login',compact('username','password'));
        verify($this->cookie && $this->cookie!==$old,'Session rotation');
    }
}
$a=new Client;
$a->call('patients',null,401);
$a->call('auth/login',[],403);
$a->call('auth/me');
$a->call('auth/login',['username'=>'admin','password'=>'wrong'],401);
$a->login(trim(fgets(STDIN)),trim(fgets(STDIN)));
$a->call('admin/users',['id'=>1,'action'=>'disable'],422);
$a->call('admin/users',['id'=>1,'action'=>'delete'],422);
$password=bin2hex(random_bytes(12));
foreach (['alice'=>'user','bob'=>'user','doc'=>'doctor','doc2'=>'doctor'] as $name=>$role) {
    $ids[$name]=$a->call('admin/users',compact('role','name','password')+['username'=>$name])['id'];
    $clients[$name]=new Client;
    $clients[$name]->login($name,$password);
}
$profiles=array_column($a->call('patients')['items'],'id','owner_id');
$p=$profiles[$ids['alice']];
$q=$profiles[$ids['bob']];
$d=$a->call('admin/devices',['name'=>'R'])['id'];
foreach ([$p,$q] as $pid) $a->call('admin/grants',['type'=>'device_patients','device_id'=>$d,'patient_id'=>$pid]);
foreach ($clients as $name=>$c) {
    $id=$ids[$name];
    $own=$profiles[$id]??null;
    verify(array_column($c->call('patients')['items'],'id')===($own?[$own]:[]),'own');
    $other=$own===$p?$q:$p;
    $c->call("patients?id=$other",null,404);
    $c->call('admin/users',null,403);
    $g=['type'=>'patient_access','user_id'=>$id,'patient_id'=>$other];
    $c->call('admin/grants',$g,403);
    $grant=$a->call('admin/grants',$g)['id'];
    $a->call('admin/grants',$g,409);
    $c->call("patients?id=$other");
    $c->call("devices?id=$d",null,404);
    $env=$a->call('admin/grants',['type'=>'device_viewers','user_id'=>$id,'device_id'=>$d])['id'];
    $c->call("devices?id=$d");
    $a->call('admin/grants',['action'=>'revoke','type'=>'device_viewers','id'=>$env]);
    $c->call("devices?id=$d",null,404);
    if ($name!=='doc') {
        $a->call('admin/grants',['action'=>'revoke','type'=>'patient_access','id'=>$grant]);
        $c->call("patients?id=$other",null,404);
    }
    echo "$name scope OK\n";
}
$links=$a->call('admin/grants')['items'];
foreach ($links['patient_access'] as $link) {
    if ($link['relation']==='self') $a->call('admin/grants',['type'=>'patient_access','action'=>'revoke','id'=>$link['id']],404);
}
$c=$clients['alice'];
$id=$ids['alice'];
$a->call('admin/users',['id'=>$id,'action'=>'disable']);
$a->call('admin/users',['id'=>$id,'action'=>'enable']);
$c->call('patients',null,401);
$c->call("auth/me");
$c->login('alice',$password);
foreach (['force','reset'] as $action) {
    $response=$a->call('admin/users',compact('id','action'));
    $c->call('patients',null,401);
    if ($action==='reset') {
        $c->call("auth/me");
        $c->call('auth/login',['username'=>'alice','password'=>$password],401);
        $password=$response['temporary'];
    }
    $c->login('alice',$password);
    $c->call('patients',null,403);
    $c->call('auth/password',['current'=>$password,'password'=>$password],422);
    $new=bin2hex(random_bytes(12));
    $c->call('auth/password',['current'=>$password,'password'=>$new]);
    $password=$new;
    $c->call("patients?id=$p");
    echo "$action OK\n";
}
$a->call('admin/users',['id'=>$id,'action'=>'delete']);
$c->call('patients',null,401);
$c->call("auth/me");
$c->call('auth/login',['username'=>'alice','password'=>$password],401);
$a->call('admin/users',['id'=>$id,'action'=>'enable'],404);
$a->call("patients?id=$p",null,404);
$a->call('admin/grants',['type'=>'patient_access','patient_id'=>$p,'user_id'=>$ids['bob']],404);
$bob=$clients['bob'];
$bob->call('admin/patients',['action'=>'delete','id'=>$q],403);
$bob->call('admin/devices',['action'=>'delete','id'=>$d],403);
$rename=['action'=>'rename','id'=>$q,'name'=>'家庭档案'];
$a->call('admin/patients',$rename);
verify($bob->call("patients?id=$q")['items'][0]['name']==='家庭档案','rename');
$a->call('admin/patients',['action'=>'delete','id'=>$q]);
$bob->call("patients?id=$q",null,404);
$links=$a->call('admin/grants')['items'];
verify(!$links['device_patients'] && !$links['patient_access'],'archive grants');
$grant=['type'=>'device_viewers','device_id'=>$d,'user_id'=>$ids['bob']];
$a->call('admin/grants',$grant);
$rotate=['action'=>'rotate_key','id'=>$d];
$bob->call('admin/devices',$rotate,403);
$token=$a->call('admin/devices',$rotate)['temporary'];
verify(strlen($token)===64 && $a->call('admin/devices',$rotate)['temporary']!==$token,'rotation');
$device=$a->call("devices?id=$d")['items'][0];
verify(strlen($device['device_uid'])===36 && $device['has_key'] && !isset($device['key_hash']),'identifier');
$a->call('admin/devices',['action'=>'revoke_key','id'=>$d]);
verify(!$a->call("devices?id=$d")['items'][0]['has_key'],'revoke');
$a->call('admin/devices',$rotate);
$a->call('admin/devices',['action'=>'delete','id'=>$d]);
$a->call('admin/grants',$grant,404);
$bob->call("devices?id=$d",null,404);
verify(!$a->call('admin/grants')['items']['device_viewers'],'viewer grants');
$a->call('admin/devices',['name'=>'R']);
verify($a->call('devices')['items'][0]['device_uid']!==$device['device_uid'],'new device');
echo "archive and keys OK\n";
$users=$a->call('admin/users')['items'];
verify(count($users)===4 && !str_contains(json_encode($users),'password'),'hidden credentials');
verify(!in_array($id,array_column($a->call('admin/grants')['items']['patient_access'],'user_id')),'grants removed');
echo "delete OK\n";
$a->call('admin/audit');
$a->call('auth/logout',[]);
$a->call('admin/users',null,401);
for ($i=1;$i<=9;$i++) $a->call("auth/login",["username"=>"invalid","password"=>"invalid"],$i===9?429:401);
echo "M2 OK\n";
