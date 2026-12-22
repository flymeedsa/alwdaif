<?php

declare(strict_types=1);

/** Cloudways-native community authentication, kept under QA until verified. */

$communityPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$communityPrefix = strpos($communityPath, '/api/_cloudways/community') === 0
    ? '/api/_cloudways/community'
    : '/api/community';
if (strpos($communityPath, $communityPrefix) !== 0) return false;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$communityJson = static function (int $status, array $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};
$communityMember = static function (array $member): array {
    unset($member['password']);
    $result = [];
    foreach ($member as $key => $value) {
        $camel = preg_replace_callback('/_([a-z])/', static fn(array $match): string => strtoupper($match[1]), (string) $key) ?? $key;
        $result[$camel] = $value;
    }
    return $result;
};

try {
    $config = require dirname(__DIR__) . '/private_html/alwdaif-migration-config.php';
    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['database']),
        $config['username'], $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $pdo->exec('CREATE TABLE IF NOT EXISTS `community_auth_tokens` (`id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, `token_hash` CHAR(64) NOT NULL UNIQUE, `member_id` BIGINT NOT NULL, `expires_at` BIGINT NOT NULL, `created_at` BIGINT NOT NULL, INDEX `community_auth_member_idx` (`member_id`), INDEX `community_auth_expires_idx` (`expires_at`)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
    $route = substr($communityPath, strlen($communityPrefix)) ?: '/';
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    $body = in_array($method, ['POST', 'PUT', 'PATCH'], true) ? json_decode(file_get_contents('php://input') ?: '{}', true) : [];

    $getToken = static function (): string {
        return trim((string) ($_SERVER['HTTP_X_COMMUNITY_TOKEN'] ?? ''));
    };
    $issueToken = static function (PDO $pdo, int $memberId): string {
        $token = bin2hex(random_bytes(32));
        $statement = $pdo->prepare('INSERT INTO `community_auth_tokens` (`token_hash`, `member_id`, `expires_at`, `created_at`) VALUES (?, ?, ?, ?)');
        $now = (int) floor(microtime(true) * 1000);
        $statement->execute([hash('sha256', $token), $memberId, $now + 2592000000, $now]);
        return $token;
    };

    if (in_array($route,['/forgot-password','/reset-password'],true) && $method==='POST') {
        $directory=($config['auth_state_dir']??dirname(__DIR__).'/private_html/auth-state').'/password-reset';
        if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory))throw new RuntimeException('Reset storage unavailable');
        $now=time();
        if($route==='/forgot-password'){
            $email=strtolower(trim((string)($body['email']??'')));
            if(!filter_var($email,FILTER_VALIDATE_EMAIL)){$communityJson(400,['message'=>'بريد إلكتروني غير صالح']);return true;}
            $key=$config['resend_api_key']??getenv('RESEND_API_KEY');$from=$config['resend_from']??getenv('RESEND_FROM');
            if(!$key||!$from||!function_exists('curl_init')){$communityJson(503,['message'=>'استعادة كلمة المرور عبر البريد غير متاحة حالياً. تواصل مع الدعم الفني.']);return true;}
            // Limit requests without revealing which addresses are registered.
            $rate=$directory.'/rate-'.hash_hmac('sha256',$email,$config['token']);
            $lock=fopen($rate,'c+');if(!$lock||!flock($lock,LOCK_EX))throw new RuntimeException('Reset rate limit unavailable');
            $last=(int)stream_get_contents($lock);
            if($last>$now-120){fclose($lock);$communityJson(200,['success'=>true]);return true;}
            rewind($lock);ftruncate($lock,0);fwrite($lock,(string)$now);fclose($lock);
            $s=$pdo->prepare('SELECT id,email,password FROM community_members WHERE email=? AND is_banned=0 LIMIT 1');$s->execute([$email]);$member=$s->fetch();
            if(!$member){$communityJson(200,['success'=>true]);return true;}
            $token=bin2hex(random_bytes(32));$file=$directory.'/'.hash_hmac('sha256',$token,$config['token']).'.json';
            $record=['id'=>(int)$member['id'],'expires'=>$now+3600,'passwordVersion'=>hash('sha256',(string)$member['password'])];
            if(file_put_contents($file,json_encode($record),LOCK_EX)===false)throw new RuntimeException('Reset storage unavailable');
            chmod($file,0600);
            $url=rtrim($config['site_url'],'/').'/community/reset-password?token='.$token;
            $ch=curl_init('https://api.resend.com/emails');
            curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Content-Type: application/json'],CURLOPT_POSTFIELDS=>json_encode(['from'=>$from,'to'=>[$email],'subject'=>'استعادة كلمة المرور','text'=>"رابط استعادة كلمة المرور صالح لمدة ساعة: ".$url],JSON_UNESCAPED_UNICODE)]);
            curl_exec($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);curl_close($ch);
            if($code<200||$code>=300){unlink($file);$communityJson(503,['message'=>'تعذر إرسال البريد مؤقتاً']);return true;}
            $communityJson(200,['success'=>true]);return true;
        }
        $token=$body['token']??'';$password=$body['password']??'';
        if(!is_string($token)||!preg_match('/^[a-f0-9]{64}$/D',$token)||!is_string($password)||strlen($password)<8||strlen($password)>72){$communityJson(400,['message'=>'رابط أو كلمة مرور غير صالحة']);return true;}
        $file=$directory.'/'.hash_hmac('sha256',$token,$config['token']).'.json';
        $lock=is_file($file)?fopen($file,'r+'):false;
        if(!$lock||!flock($lock,LOCK_EX)){$communityJson(400,['message'=>'الرابط غير صالح أو منتهي']);return true;}
        $record=json_decode(stream_get_contents($lock),true);
        if(!is_array($record)||($record['expires']??0)<$now){fclose($lock);$communityJson(400,['message'=>'الرابط غير صالح أو منتهي']);return true;}
        $pdo->beginTransaction();$s=$pdo->prepare('SELECT password FROM community_members WHERE id=? AND is_banned=0 FOR UPDATE');$s->execute([$record['id']]);$old=$s->fetchColumn();
        if($old===false||!hash_equals($record['passwordVersion'],hash('sha256',(string)$old))){$pdo->rollBack();fclose($lock);$communityJson(400,['message'=>'الرابط غير صالح أو مستخدم']);return true;}
        $pdo->prepare('UPDATE community_members SET password=? WHERE id=?')->execute([password_hash($password,PASSWORD_BCRYPT),$record['id']]);
        $pdo->prepare('DELETE FROM community_auth_tokens WHERE member_id=?')->execute([$record['id']]);$pdo->commit();
        ftruncate($lock,0);fclose($lock);unlink($file);$communityJson(200,['success'=>true]);return true;
    }

    if (preg_match('#^/check-username/([A-Za-z0-9]{1,40})$#', $route, $match) === 1 && $method === 'GET') {
        $username = $match[1];
        if (preg_match('/^[A-Za-z0-9]{5,12}$/', $username) !== 1) {
            $communityJson(200, ['available' => false, 'reason' => 'invalid']); return true;
        }
        $statement = $pdo->prepare('SELECT 1 FROM `community_members` WHERE `username` = ? LIMIT 1'); $statement->execute([$username]);
        $communityJson(200, ['available' => !$statement->fetchColumn()]); return true;
    }

    if ($route === '/register' && $method === 'POST') {
        if (!empty($body['website'])) { $communityJson(400, ['message' => 'فشل في إنشاء الحساب']); return true; }
        $username = trim((string) ($body['username'] ?? ''));
        $displayName = trim((string) ($body['displayName'] ?? ''));
        $email = strtolower(trim((string) ($body['email'] ?? '')));
        $phone = trim((string) ($body['phone'] ?? ''));
        $password = (string) ($body['password'] ?? '');
        if (preg_match('/^[A-Za-z0-9]{5,12}$/', $username) !== 1 || !filter_var($email, FILTER_VALIDATE_EMAIL) || preg_match('/^05[0-9]{8}$/', $phone) !== 1 || mb_strlen($displayName, 'UTF-8') < 2 || strlen($password) < 6) {
            $communityJson(400, ['message' => 'بيانات التسجيل غير صالحة']); return true;
        }
        $statement = $pdo->prepare('SELECT 1 FROM `community_members` WHERE `username` = ? OR `email` = ? LIMIT 1'); $statement->execute([$username, $email]);
        if ($statement->fetchColumn()) { $communityJson(400, ['message' => 'اسم المستخدم أو البريد مستخدم بالفعل']); return true; }
        $now = (int) floor(microtime(true) * 1000);
        $statement = $pdo->prepare("INSERT INTO `community_members` (`user_id`,`username`,`display_name`,`email`,`phone`,`password`,`provider`,`role`,`is_banned`,`is_verified`,`last_active`,`created_at`) VALUES (?,?,?,?,?,?, 'email','new_member',0,0,?,?)");
        $statement->execute(['email_' . $now . '_' . bin2hex(random_bytes(5)), $username, $displayName, $email, $phone, password_hash($password, PASSWORD_BCRYPT), $now, $now]);
        $memberId = (int) $pdo->lastInsertId();
        $statement = $pdo->prepare('SELECT * FROM `community_members` WHERE `id` = ?'); $statement->execute([$memberId]); $member = $statement->fetch();
        $communityJson(201, ['success' => true, 'member' => $communityMember($member), 'token' => $issueToken($pdo, $memberId)]); return true;
    }

    if ($route === '/login' && $method === 'POST') {
        $identity = trim((string) ($body['emailOrUsername'] ?? '')); $password = (string) ($body['password'] ?? '');
        $statement = $pdo->prepare('SELECT * FROM `community_members` WHERE `email` = ? OR `username` = ? LIMIT 1'); $statement->execute([strtolower($identity), $identity]); $member = $statement->fetch();
        $valid = $member && !empty($member['password']) && (strpos((string) $member['password'], '$2') === 0 ? password_verify($password, (string) $member['password']) : hash_equals((string) $member['password'], $password));
        if (!$valid) { $communityJson(401, ['message' => 'البيانات غير صحيحة']); return true; }
        if ((int) $member['is_banned'] === 1) { $communityJson(403, ['message' => 'هذا الحساب محظور']); return true; }
        $communityJson(200, ['success' => true, 'member' => $communityMember($member), 'token' => $issueToken($pdo, (int) $member['id'])]); return true;
    }

    if ($route === '/me' && $method === 'GET') {
        $token = $getToken();
        if ($token === '') { $communityJson(200, ['authenticated' => false]); return true; }
        $statement = $pdo->prepare('SELECT m.* FROM `community_auth_tokens` t JOIN `community_members` m ON m.`id` = t.`member_id` WHERE t.`token_hash` = ? AND t.`expires_at` > ? AND m.`is_banned` = 0 LIMIT 1');
        $statement->execute([hash('sha256', $token), (int) floor(microtime(true) * 1000)]); $member = $statement->fetch();
        $communityJson(200, $member ? ['authenticated' => true, 'member' => $communityMember($member)] : ['authenticated' => false]); return true;
    }

    if (in_array($route, ['/profile', '/change-password'], true) && $method === 'PUT') {
        if (!is_array($body)) { $communityJson(400, ['message'=>'Invalid request']); return true; }
        $token = $getToken();
        $statement = $pdo->prepare('SELECT m.* FROM `community_auth_tokens` t JOIN `community_members` m ON m.`id`=t.`member_id` WHERE t.`token_hash`=? AND t.`expires_at`>? AND m.`is_banned`=0 LIMIT 1');
        $statement->execute([hash('sha256', $token), (int) floor(microtime(true)*1000)]);
        $member = $statement->fetch();
        if (!$member) { $communityJson(401, ['message'=>'Unauthorized']); return true; }
        $memberId = (int) $member['id'];
        if ($route === '/change-password') {
            $current = $body['currentPassword'] ?? null;
            $new = $body['newPassword'] ?? null;
            $stored = (string) ($member['password'] ?? '');
            if (!is_string($current) || $stored === '' || !(str_starts_with($stored, '$2') ? password_verify($current, $stored) : hash_equals($stored, $current))) {
                $communityJson(400, ['message'=>'Current password is incorrect']); return true;
            }
            if (!is_string($new) || strlen($new)<6 || strlen($new)>72 || str_contains($new, "\0")) {
                $communityJson(400, ['message'=>'Invalid new password']); return true;
            }
            $pdo->prepare('UPDATE `community_members` SET `password`=? WHERE `id`=?')->execute([password_hash($new, PASSWORD_BCRYPT), $memberId]);
            $pdo->prepare('DELETE FROM `community_auth_tokens` WHERE `member_id`=? AND `token_hash`<>?')->execute([$memberId, hash('sha256', $token)]);
            $communityJson(200, ['success'=>true]); return true;
        }
        $fields = [];
        foreach (['displayName'=>'display_name', 'bio'=>'bio', 'avatar'=>'avatar', 'phone'=>'phone'] as $key=>$column) {
            if (!array_key_exists($key, $body)) continue;
            if (!is_string($body[$key])) { $communityJson(400, ['message'=>'Invalid profile field']); return true; }
            $value = trim($body[$key]);
            if (($key==='displayName' && (mb_strlen($value)<2 || mb_strlen($value)>100))
                || ($key==='bio' && mb_strlen($value)>2000)
                || ($key==='phone' && $value!=='' && !preg_match('/^05[0-9]{8}$/', $value))) {
                $communityJson(400, ['message'=>'Invalid profile field']); return true;
            }
            if ($key==='avatar' && $value!=='' && !preg_match('#^(?:https?://|/(?!/))#i', $value)) {
                if (strlen($value)>2800000 || !preg_match('#^data:image/(png|jpeg|gif|webp);base64,([A-Za-z0-9+/=]+)$#D', $value, $image)) {
                    $communityJson(400, ['message'=>'Invalid avatar']); return true;
                }
                $bytes=base64_decode($image[2], true);
                $info=$bytes!==false ? @getimagesizefromstring($bytes) : false;
                if (!$info || strlen($bytes)>2097152 || $info['mime']!=='image/'.$image[1]) {
                    $communityJson(400, ['message'=>'Invalid avatar']); return true;
                }
            }
            $fields[$column]=$value;
        }
        if ($fields) {
            $assignments=implode(',', array_map(static fn($key)=>'`'.$key.'`=?', array_keys($fields)));
            $pdo->prepare('UPDATE `community_members` SET '.$assignments.' WHERE `id`=?')->execute([...array_values($fields),$memberId]);
        }
        $statement=$pdo->prepare('SELECT * FROM `community_members` WHERE `id`=?');
        $statement->execute([$memberId]);
        $communityJson(200, ['success'=>true,'member'=>$communityMember($statement->fetch())]); return true;
    }

    if ($route === '/logout' && $method === 'POST') {
        $token = $getToken();
        if ($token !== '') { $statement = $pdo->prepare('DELETE FROM `community_auth_tokens` WHERE `token_hash` = ?'); $statement->execute([hash('sha256', $token)]); }
        $communityJson(200, ['success' => true]); return true;
    }

    return false;
} catch (Throwable $error) {
    error_log('Cloudways community auth error: ' . $error->getMessage());
    $communityJson(500, ['message' => 'تعذر إكمال العملية']);
    return true;
}
