<?php
declare(strict_types=1);
require_once __DIR__.'/auth-policy.php';
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH)?:'/';
if(!preg_match('#^/api/(?:admin/)?twitter/(status|settings|posts|preview|publish)$#',$path,$match))return false;
$action=$match[1];$method=strtoupper($_SERVER['REQUEST_METHOD']??'GET');
$respond=static function(int $code,array $data):bool{http_response_code($code);header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');echo json_encode($data,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);return true;};
try{
    $config=require dirname(__DIR__).'/private_html/alwdaif-migration-config.php';
    $db=new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',$config['host'],$config['port'],$config['database']),$config['username'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $admin=alwdaifAdminIdentity($db,$config,(string)($_SERVER['HTTP_X_ADMIN_TOKEN']??''));
    if(!$admin||!alwdaifIsSuperAdmin($admin['role']??null))return $respond($admin?403:401,['message'=>'Forbidden']);
    $now=(int)floor(microtime(true)*1000);
    $token=trim((string)($config['twitter_user_access_token']??getenv('TWITTER_USER_ACCESS_TOKEN')?:''));
    $configured=($config['twitter_manual_enabled']??false)===true&&$token!==''&&function_exists('curl_init');
    $settings=$db->query('SELECT * FROM twitter_settings ORDER BY id LIMIT 1')->fetch();
    $defaults=['enabled'=>0,'auto_jobs_general'=>0,'auto_jobs_civil'=>0,'auto_jobs_military'=>0,'auto_jobs_companies'=>0,'auto_jobs_organizations'=>0,'auto_jobs_results'=>0,'auto_blog'=>0,'default_hashtags'=>'#وظائف_السعودية #وظائف','image_source'=>'logo','template_job'=>'','template_civil'=>'','template_military'=>'','template_companies'=>'','template_organizations'=>'','template_results'=>'','template_blog'=>'','rate_limit_per_hour'=>5];
    $settings=$settings?:$defaults;
    $camel=static function(array $row):array{$out=[];foreach($row as $k=>$v)$out[preg_replace_callback('/_([a-z])/',static fn($m)=>strtoupper($m[1]),$k)]=$v;return $out;};
    $settingsResponse=static function(array $row)use($camel):array{foreach($row as $k=>$v)if($k==='enabled'||str_starts_with($k,'auto_'))$row[$k]=(bool)$v;return $camel($row);};
    if($action==='status'&&$method==='GET'){
        $start=(new DateTimeImmutable('today',new DateTimeZone('Asia/Riyadh')))->getTimestamp()*1000;
        $s=$db->prepare("SELECT COUNT(*) FROM twitter_posts WHERE status='published' AND published_at>=?");$s->execute([$start]);
        return $respond(200,['configured'=>$configured,'enabled'=>$configured&&(bool)$settings['enabled'],'automaticAvailable'=>false,'todayCount'=>(int)$s->fetchColumn()]);
    }
    if($action==='settings'&&$method==='GET')return $respond(200,$settingsResponse($settings));
    if($action==='settings'&&$method==='PUT'){
        $body=json_decode(file_get_contents('php://input')?:'{}',true);if(!is_array($body))return $respond(400,['message'=>'Invalid settings']);
        $safe=[];foreach($defaults as $k=>$v){$key=preg_replace_callback('/_([a-z])/',static fn($m)=>strtoupper($m[1]),$k);if(!array_key_exists($key,$body))continue;$value=$body[$key];
            if($k==='enabled'||str_starts_with($k,'auto_')){if(!is_bool($value))return $respond(400,['message'=>'Invalid setting']);if($value&&str_starts_with($k,'auto_'))return $respond(409,['message'=>'النشر التلقائي غير مفعّل بعد']);if($value&&$k==='enabled'&&!$configured)return $respond(409,['message'=>'اعتمد ربط X أولاً']);$safe[$k]=(int)$value;}
            elseif($k==='rate_limit_per_hour'){if(!is_int($value)||$value<1||$value>30)return $respond(400,['message'=>'Invalid rate limit']);$safe[$k]=$value;}
            elseif(is_string($value)&&strlen($value)<=($k==='default_hashtags'?191:4000)&&($k!=='image_source'||in_array($value,['logo','featured','company','default'],true)))$safe[$k]=$value;
            else return $respond(400,['message'=>'Invalid setting']);
        }
        if($safe){$safe['updated_at']=$now;if(isset($settings['id'])){$sql='UPDATE twitter_settings SET '.implode(',',array_map(static fn($k)=>"`$k`=?",array_keys($safe))).' WHERE id=?';$db->prepare($sql)->execute([...array_values($safe),$settings['id']]);}
            else{$values=array_replace($defaults,$safe);$db->prepare('INSERT INTO twitter_settings ('.implode(',',array_keys($values)).') VALUES ('.implode(',',array_fill(0,count($values),'?')).')')->execute(array_values($values));}
            $settings=$db->query('SELECT * FROM twitter_settings ORDER BY id LIMIT 1')->fetch();}
        return $respond(200,$settingsResponse($settings));
    }
    if($action==='posts'&&$method==='GET')return $respond(200,array_map($camel,$db->query('SELECT * FROM twitter_posts ORDER BY id DESC LIMIT 200')->fetchAll()));
    if(($action==='preview'&&$method==='GET')||($action==='publish'&&$method==='POST')){
        $body=$action==='preview'?$_GET:json_decode(file_get_contents('php://input')?:'{}',true);
        $type=$body['contentType']??'';$id=filter_var($body['contentId']??null,FILTER_VALIDATE_INT);
        $tables=['job'=>['jobs','/jobs/post/'],'blog'=>['blog_posts','/blog/'],'result'=>['results','/results/']];
        if(!isset($tables[$type])||!$id||$id<1)return $respond(400,['message'=>'معرف محتوى غير صالح']);
        [$table,$route]=$tables[$type];$q=$db->prepare("SELECT * FROM $table WHERE id=? AND status='published' AND trashed_at IS NULL".($type==='blog'?'':' AND is_active=1'));$q->execute([$id]);$row=$q->fetch();
        if(!$row)return $respond(404,['message'=>'المحتوى غير موجود أو غير منشور']);
        $key=$type==='blog'?'template_blog':($type==='result'?'template_results':'template_'.(['civil'=>'civil','military'=>'military','companies'=>'companies'][$row['category']??'']??'job'));
        $template=trim((string)($settings[$key]??''))?:trim((string)($settings['template_job']??''))?:"{{title}}\n{{company}}\n{{url}}\n{{hashtags}}";
        $text=strtr($template,['{{title}}'=>strip_tags($row['title']),'{{company}}'=>(string)($row['company']??$row['org']??''),'{{city}}'=>(string)($row['location']??''),'{{url}}'=>rtrim($config['site_url'],'/').($type==='result'?'/results':$route.$id),'{{hashtags}}'=>(string)$settings['default_hashtags']]);
        if($action==='preview')return $respond(200,['text'=>$text,'imageUrl'=>null]);
        if(!$configured||!$settings['enabled'])return $respond(503,['success'=>false,'error'=>'النشر في X غير مفعّل']);
        // Only an explicit operator click can publish; no real post is sent by QA.
        $text=$body['customText']??$text;if(!is_string($text)||trim($text)===''||mb_strlen($text)>280)return $respond(400,['success'=>false,'error'=>'النص غير صالح أو طويل']);
        $lock=$db->prepare('SELECT GET_LOCK(?,0)');$lock->execute(['alwdaif-twitter-publish']);if((int)$lock->fetchColumn()!==1)return $respond(429,['success'=>false,'error'=>'هناك عملية نشر جارية']);
        try{
            $q=$db->prepare("SELECT COUNT(*) FROM twitter_posts WHERE content_type=? AND content_id=? AND status IN ('pending','published')");$q->execute([$type,$id]);if($q->fetchColumn())return $respond(409,['success'=>false,'error'=>'المحتوى منشور أو ينتظر التحقق']);
            $q=$db->prepare('SELECT COUNT(*) FROM twitter_posts WHERE created_at>?');$q->execute([$now-3600000]);if((int)$q->fetchColumn()>=(int)$settings['rate_limit_per_hour'])return $respond(429,['success'=>false,'error'=>'بلغت حد النشر في الساعة']);
            $db->prepare("INSERT INTO twitter_posts(content_type,content_id,tweet_text,status,is_auto,published_by,attempts,created_at) VALUES (?,?,?,'pending',0,?,1,?)")->execute([$type,$id,$text,$admin['id'],$now]);$logId=(int)$db->lastInsertId();
            $ch=curl_init('https://api.x.com/2/tweets');curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode(['text'=>$text],JSON_THROW_ON_ERROR)]);
            $raw=curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);$result=is_string($raw)?json_decode($raw,true):null;$tweetId=$result['data']['id']??null;
            if($code===201&&is_string($tweetId)&&ctype_digit($tweetId)){$url='https://x.com/i/web/status/'.$tweetId;$db->prepare("UPDATE twitter_posts SET status='published',tweet_id=?,tweet_url=?,published_at=? WHERE id=?")->execute([$tweetId,$url,$now,$logId]);return $respond(200,['success'=>true,'tweetUrl'=>$url]);}
            // A timeout/5xx could have created the post; do not retry automatically.
            $status=$code>=400&&$code<500?'failed':'pending';$db->prepare('UPDATE twitter_posts SET status=?,error_message=? WHERE id=?')->execute([$status,'Provider status '.$code,$logId]);return $respond(502,['success'=>false,'error'=>'تعذر تأكيد النشر. راجع السجل قبل إعادة المحاولة.']);
        }finally{$db->prepare('SELECT RELEASE_LOCK(?)')->execute(['alwdaif-twitter-publish']);}
    }
    return $respond(405,['message'=>'Method not allowed']);
}catch(Throwable $e){error_log('Twitter operation failed');return $respond(500,['message'=>'تعذر إكمال العملية']);}
