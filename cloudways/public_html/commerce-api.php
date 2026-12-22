<?php
declare(strict_types=1);
require_once __DIR__ . '/auth-policy.php';

// Explicit transactional endpoints. The generic CRUD handler must never alter
// a financial balance, fulfilment status, or application independently.
$commercePath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$commerceMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$commercePath = preg_replace('#^/api/_cloudways/admin/#','/api/admin/',$commercePath);
$commerceMember = $commercePath === '/api/community/job-apply';
if (!$commerceMember && !preg_match('#^/api/admin/(service-orders|job-applications|member-credits|job-credits|cv-credits|credit-adjustments)(?:/|$)#',$commercePath)) return false;
$commerceJson = static function(int $code, $value): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};
$camel = static function(array $r): array {
    $out=[];
    foreach($r as $k=>$v) $out[preg_replace_callback('/_([a-z])/',static fn($m)=>strtoupper($m[1]),$k)]=$v;
    return $out;
};
try {
    $config=require dirname(__DIR__).'/private_html/alwdaif-migration-config.php';
    $db=new PDO(sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',$config['host'],$config['port'],$config['database']),$config['username'],$config['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $now=(int)floor(microtime(true)*1000);
    $expires=(int)(new DateTimeImmutable('+1 year'))->getTimestamp()*1000;
    $body=json_decode(file_get_contents('php://input')?:'{}',true);
    if (!is_array($body)) { $commerceJson(400,['message'=>'Invalid JSON']);return true; }
    $one=static function(string $sql,array $args=[])use($db){$s=$db->prepare($sql);$s->execute($args);return $s->fetch();};
    $run=static function(string $sql,array $args=[])use($db){$s=$db->prepare($sql);$s->execute($args);return $s;};
    $fail=static function(int $code,string $msg)use($db,$commerceJson):bool{if($db->inTransaction())$db->rollBack();$commerceJson($code,['message'=>$msg]);return true;};
    $notify=static function(int $mid,string $msg,string $link='/dashboard/orders')use($run,$now):void{
        $run("INSERT INTO community_notifications (member_id,actor_id,type,message,link,is_read,created_at) VALUES (?,0,'order_status_change',?,?,0,?)",[$mid,$msg,$link,$now]);
    };
    $balance=static function(int $mid,string $type,int $delta,bool $renew=true) use($one,$run,$now,$expires):int {
        $member=$one('SELECT * FROM community_members WHERE id=? FOR UPDATE',[$mid]);
        if(!$member)throw new DomainException('Member not found');
        if($type==='job'){
            $row=$one('SELECT * FROM job_application_credits WHERE member_id=? FOR UPDATE',[$mid]);
            $old=$row && ($row['expires_at']===null || (int)$row['expires_at']>$now) ? (int)$row['balance']:0;
            $end=$renew?$expires:($row['expires_at']??$expires);
            $new=$old+$delta;
            if($new<0)throw new DomainException('Insufficient credits');
            $run('INSERT INTO job_application_credits (member_id,balance,expires_at,updated_at) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE balance=VALUES(balance),expires_at=VALUES(expires_at),updated_at=VALUES(updated_at)',[$mid,$new,$end,$now]);
        }elseif($type==='cv'){
            $old=$member['cv_analysis_paid_credits_expires_at']!==null&&(int)$member['cv_analysis_paid_credits_expires_at']<=$now?0:(int)$member['cv_analysis_paid_credits'];
            $new=$old+$delta;
            if($new<0)throw new DomainException('Insufficient credits');
            $run('UPDATE community_members SET cv_analysis_paid_credits=?,cv_analysis_paid_credits_expires_at=? WHERE id=?',[$new,$renew?$expires:$member['cv_analysis_paid_credits_expires_at'],$mid]);
        }else{
            $new=(int)$member['job_alert_paid_points']+$delta;
            if($new<0)throw new DomainException('Insufficient points');
            $run('UPDATE community_members SET job_alert_paid_points=? WHERE id=?',[$new,$mid]);
        }
        return $new;
    };
    if($commerceMember){
        $mid=alwdaifMemberIdentity($db,trim((string)($_SERVER['HTTP_X_COMMUNITY_TOKEN']??'')));
        if(!$mid)return $fail(401,'Unauthorized');
        if($commerceMethod!=='POST')return $fail(405,'Method not allowed');
        $jid=filter_var($body['jobId']??null,FILTER_VALIDATE_INT);
        if(!$jid||$jid<1)return $fail(400,'Invalid job');
        $db->beginTransaction();
        $one('SELECT id FROM community_members WHERE id=? FOR UPDATE',[$mid]);
        $job=$one("SELECT * FROM jobs WHERE id=? AND status='published' AND is_active=1 AND (deadline_date IS NULL OR deadline_date=0 OR deadline_date>?)",[$jid,$now]);
        if(!$job||!filter_var($job['apply_url'],FILTER_VALIDATE_URL)||!in_array(parse_url($job['apply_url'],PHP_URL_SCHEME),['http','https'],true))return $fail(404,'Job is unavailable');
        $existing=$one("SELECT * FROM job_application_requests WHERE member_id=? AND job_id=? AND status IN ('pending','in_progress','done') LIMIT 1",[$mid,$jid]);
        if($existing){$db->commit();$commerceJson(200,$camel($existing));return true;}
        $credits=$one('SELECT balance,expires_at FROM job_application_credits WHERE member_id=? FOR UPDATE',[$mid]);
        if(!$credits||(int)$credits['balance']<1||($credits['expires_at']!==null&&(int)$credits['expires_at']<=$now))
            return $fail(402,'Insufficient credits');
        $balance($mid,'job',-1,false);
        $number='JOB-'.strtoupper(bin2hex(random_bytes(12)));
        $run("INSERT INTO job_application_requests (member_id,job_id,job_title,job_company,job_apply_url,request_number,status,created_at,updated_at) VALUES (?,?,?,?,?,?,'pending',?,?)",[$mid,$jid,$job['title'],$job['company'],$job['apply_url'],$number,$now,$now]);
        $id=(int)$db->lastInsertId();$notify($mid,'تم استلام طلب التقديم: '.$number);
        $row=$one('SELECT * FROM job_application_requests WHERE id=?',[$id]);$db->commit();
        $commerceJson(201,$camel($row));return true;
    }
    $admin=alwdaifAdminIdentity($db,$config,(string)($_SERVER['HTTP_X_ADMIN_TOKEN']??$_SERVER['HTTP_AUTHORIZATION']??''));
    if(!$admin)return $fail(401,'Unauthorized');
    $route=substr($commercePath,strlen('/api/admin/'));
    if(!alwdaifAdminAllowed($admin,$route,$commerceMethod,$body))return $fail(403,'Forbidden');
    if($route==='member-credits'&&$commerceMethod==='GET'){
        $rows=$db->query('SELECT m.id member_id,m.display_name,m.phone,m.email,COALESCE(CASE WHEN j.expires_at IS NULL OR j.expires_at>'.$now.' THEN j.balance ELSE 0 END,0) job_credits,j.expires_at job_credits_expires_at,CASE WHEN m.cv_analysis_paid_credits_expires_at IS NULL OR m.cv_analysis_paid_credits_expires_at>'.$now.' THEN COALESCE(m.cv_analysis_paid_credits,0) ELSE 0 END cv_credits FROM community_members m LEFT JOIN job_application_credits j ON j.member_id=m.id ORDER BY m.id DESC')->fetchAll();
        $commerceJson(200,array_map($camel,$rows));return true;
    }
    if(preg_match('#^credit-adjustments(?:/(\d+))?$#',$route,$m)&&$commerceMethod==='GET'){
        $rows=isset($m[1])?$run('SELECT * FROM credit_adjustments WHERE member_id=? ORDER BY id DESC',[(int)$m[1]])->fetchAll():$db->query('SELECT * FROM credit_adjustments ORDER BY id DESC LIMIT 500')->fetchAll();
        $commerceJson(200,array_map($camel,$rows));return true;
    }
    if(preg_match('#^(job|cv)-credits/(add|deduct)$#',$route,$m)&&$commerceMethod==='POST'){
        $mid=filter_var($body['memberId']??null,FILTER_VALIDATE_INT);$amount=filter_var($body['amount']??null,FILTER_VALIDATE_INT);
        if(!$mid||!$amount||$mid<1||$amount<1||$amount>100000||!is_string($body['reason']??''))return $fail(400,'Invalid credit adjustment');
        $db->beginTransaction();
        $new=$balance($mid,$m[1],$m[2]==='add'?$amount:-$amount,$m[2]==='add');
        $run('INSERT INTO credit_adjustments (member_id,type,operation,amount,reason,created_at) VALUES (?,?,?,?,?,?)',[$mid,$m[1],$m[2],$amount,substr($body['reason']??'',0,2000),$now]);
        $notify($mid,'تم تحديث رصيد حسابك.');$db->commit();
        $commerceJson(200,['memberId'=>$mid,'balance'=>$new,'cvCredits'=>$m[1]==='cv'?$new:null]);return true;
    }
    if($route==='job-applications'&&$commerceMethod==='GET'){
        $rows=$db->query('SELECT a.*,m.display_name,m.phone,m.email FROM job_application_requests a LEFT JOIN community_members m ON m.id=a.member_id ORDER BY a.id DESC')->fetchAll();
        $out=[];foreach($rows as $r){$v=$camel($r);$v['member']=['displayName'=>$r['display_name'],'phone'=>$r['phone'],'email'=>$r['email']];$out[]=$v;}
        $commerceJson(200,$out);return true;
    }
    if(preg_match('#^job-applications/(\d+)/status$#',$route,$m)&&$commerceMethod==='PATCH'){
        $status=$body['status']??'';if(!in_array($status,['pending','in_progress','done','failed','cancelled'],true))return $fail(400,'Invalid status');
        $db->beginTransaction();$id=(int)$m[1];$r=$one('SELECT * FROM job_application_requests WHERE id=? FOR UPDATE',[$id]);if(!$r)return $fail(404,'Not found');
        if(in_array($r['status'],['done','failed','cancelled'],true)&&$status!==$r['status'])return $fail(409,'Final application cannot be reopened');
        if($status!==$r['status']){
            if(in_array($status,['failed','cancelled'],true))$balance((int)$r['member_id'],'job',1);
            $run('UPDATE job_application_requests SET status=?,notes=?,updated_at=? WHERE id=?',[$status,is_string($body['adminNotes']??null)?$body['adminNotes']:$r['notes'],$now,$id]);
            $notify((int)$r['member_id'],'تم تحديث حالة طلب التقديم: '.$r['request_number']);
        }
        $row=$one('SELECT * FROM job_application_requests WHERE id=?',[$id]);$db->commit();$commerceJson(200,$camel($row));return true;
    }
    if($route==='service-orders'&&$commerceMethod==='GET'){
        $commerceJson(200,array_map($camel,$db->query('SELECT * FROM service_orders ORDER BY id DESC')->fetchAll()));return true;
    }
    $fulfil=static function(array $r)use($balance,$run,$now):void{
        $types=['job-credits'=>'job','job-alert-points'=>'alert','cv-analysis-credits'=>'cv'];
        if(!isset($types[$r['service_slug']]))return;
        if(!$r['member_id']||!preg_match('/\d+/u',(string)$r['service_variant'],$m)||($n=(int)$m[0])<1||$n>100000)throw new DomainException('Invalid credit package or member');
        $type=$types[$r['service_slug']];$balance((int)$r['member_id'],$type,$n);
        $run('INSERT INTO credit_adjustments (member_id,type,operation,amount,reason,created_at) VALUES (?,?,?,?,?,?)',[$r['member_id'],$type,'add',$n,'Order '.$r['order_number'],$now]);
    };
    if($route==='service-orders'&&$commerceMethod==='POST'){
        foreach(['serviceName','serviceSlug','customerName','customerPhone'] as $key)if(!is_string($body[$key]??null)||trim($body[$key])==='')return $fail(400,'Missing order field');
        $amount=filter_var($body['amount']??null,FILTER_VALIDATE_INT);$status=$body['status']??'pending';$mid=isset($body['memberId'])?filter_var($body['memberId'],FILTER_VALIDATE_INT):null;
        if($amount===false||$amount<0||!in_array($status,['pending','in_progress','deferred','completed','cancelled'],true)||($mid!==null&&(!$mid||!$one('SELECT id FROM community_members WHERE id=?',[$mid]))))return $fail(400,'Invalid order');
        $db->beginTransaction();$num='ORD-'.strtoupper(bin2hex(random_bytes(12)));
        $run("INSERT INTO service_orders (member_id,order_number,service_slug,service_name,service_variant,amount,customer_name,customer_phone,customer_email,receipt_url,payment_method,status,notes,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,'manual',?,?,?,?)",[$mid,$num,$body['serviceSlug'],$body['serviceName'],(string)($body['serviceVariant']??''),$amount,$body['customerName'],$body['customerPhone'],(string)($body['customerEmail']??''),(string)($body['receiptUrl']??'manual-order'),$status,(string)($body['notes']??''),$now,$now]);
        $id=(int)$db->lastInsertId();$r=$one('SELECT * FROM service_orders WHERE id=?',[$id]);
        if($status==='completed')$fulfil($r);
        if($mid)$notify($mid,'تم إنشاء طلب الخدمة: '.$num);
        $db->commit();$commerceJson(201,$camel($r));return true;
    }
    if(preg_match('#^service-orders/(\d+)/status$#',$route,$m)&&$commerceMethod==='PATCH'){
        $status=$body['status']??'';if(!in_array($status,['pending','in_progress','deferred','completed','cancelled'],true))return $fail(400,'Invalid status');
        $db->beginTransaction();$id=(int)$m[1];$r=$one('SELECT * FROM service_orders WHERE id=? FOR UPDATE',[$id]);if(!$r)return $fail(404,'Not found');
        if(in_array($r['status'],['completed','cancelled'],true)&&$r['status']!==$status)return $fail(409,'Final order cannot be reopened');
        if($r['status']!==$status){
            if($status==='completed')$fulfil($r);
            $run('UPDATE service_orders SET status=?,cancellation_reason=?,updated_at=? WHERE id=?',[$status,$status==='cancelled'?(string)($body['cancellationReason']??''):null,$now,$id]);
            if($r['member_id'])$notify((int)$r['member_id'],'تم تحديث حالة طلب الخدمة: '.$r['order_number']);
        }
        $row=$one('SELECT * FROM service_orders WHERE id=?',[$id]);$db->commit();$commerceJson(200,$camel($row));return true;
    }
    if(preg_match('#^(service-orders|job-applications)/(\d+)$#',$route,$m)){
        $table=$m[1]==='service-orders'?'service_orders':'job_application_requests';
        if($commerceMethod==='GET'){$r=$one("SELECT * FROM $table WHERE id=?",[(int)$m[2]]);if(!$r)return $fail(404,'Not found');$commerceJson(200,$camel($r));return true;}
        if($commerceMethod==='DELETE')return $fail(409,'Financial records must be retained; cancel the request instead');
    }
    return $fail(405,'Method not allowed');
}catch(DomainException $e){if(isset($db)&&$db->inTransaction())$db->rollBack();$commerceJson(409,['message'=>$e->getMessage()]);return true;}
catch(Throwable $e){if(isset($db)&&$db->inTransaction())$db->rollBack();error_log('Commerce error: '.$e->getMessage());$commerceJson(500,['message'=>'Unable to process request']);return true;}
