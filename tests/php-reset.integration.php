<?php
declare(strict_types=1);
$config=require $argv[1];
if($config['host']!=='127.0.0.1'||$config['port']!==33317||$config['database']!=='alwdaif_readiness'||$config['site_url']!=='http://127.0.0.1:22861')throw new RuntimeException('Unsafe QA target');
$base=$config['site_url'];
$request=static function(string $method,string $path,?array $body=null,?string $token=null)use($base):array{
    $headers="Content-Type: application/json\r\n".($token?"X-Community-Token: $token\r\n":'');
    $ctx=stream_context_create(['http'=>['method'=>$method,'header'=>$headers,'content'=>$body===null?'':json_encode($body),'ignore_errors'=>true,'timeout'=>10]]);
    $raw=file_get_contents($base.$path,false,$ctx);preg_match('/\s(\d{3})\s/',$http_response_header[0]??'',$m);
    return [(int)($m[1]??0),json_decode((string)$raw,true)];
};
$assert=static function(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);};
$password=bin2hex(random_bytes(24));$newPassword=bin2hex(random_bytes(24));$username='rst'.bin2hex(random_bytes(4));$email=$username.'@qa.invalid';
[$status,$reg]=$request('POST','/api/community/register',['username'=>$username,'email'=>$email,'displayName'=>'QA reset','phone'=>'0500000000','password'=>$password]);
$assert($status===201,'Member registration failed');
$pdo=new PDO('mysql:host=127.0.0.1;port=33317;dbname=alwdaif_readiness;charset=utf8mb4',$config['username'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$q=$pdo->prepare('SELECT id,password FROM community_members WHERE email=?');$q->execute([$email]);$member=$q->fetch(PDO::FETCH_ASSOC);
$assert(is_array($member),'Fixture member missing');
$dir=$config['auth_state_dir'].'/password-reset';if(!is_dir($dir))mkdir($dir,0700,true);
$make=static function(int $expiry)use($dir,$config,$member):array{
    $token=bin2hex(random_bytes(32));$file=$dir.'/'.hash_hmac('sha256',$token,$config['token']).'.json';
    file_put_contents($file,json_encode(['id'=>(int)$member['id'],'expires'=>$expiry,'passwordVersion'=>hash('sha256',$member['password'])]),LOCK_EX);
    return [$token,$file];
};
[$expired,$expiredFile]=$make(time()-10);[$token,$file]=$make(time()+3600);[$other,$otherFile]=$make(time()+3600);
try{
    $assert($request('POST','/api/community/reset-password',['token'=>$expired,'password'=>$newPassword])[0]===400,'Expired reset accepted');
    $assert($request('POST','/api/community/reset-password',['token'=>$token,'password'=>$newPassword])[0]===200,'Valid reset failed');
    $assert($request('POST','/api/community/reset-password',['token'=>$token,'password'=>$password])[0]===400,'Reused reset accepted');
    $assert($request('POST','/api/community/reset-password',['token'=>$other,'password'=>$password])[0]===400,'Old password version accepted');
    $assert(($request('GET','/api/community/me',null,$reg['token'])[1]['authenticated']??true)===false,'Old session remained active');
    $assert($request('POST','/api/community/login',['emailOrUsername'=>$email,'password'=>$password])[0]===401,'Old password accepted');
    $assert($request('POST','/api/community/login',['emailOrUsername'=>$email,'password'=>$newPassword])[0]===200,'New password rejected');
    echo "PASS expired reset, valid reset, replay prevention, password version, session revocation and new password\n";
}finally{foreach([$file,$expiredFile,$otherFile] as $path)if(is_file($path))unlink($path);}
