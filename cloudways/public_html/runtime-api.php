<?php

declare(strict_types=1);
require_once __DIR__ . '/public-content-queries.php';
require_once __DIR__ . '/input-validation.php';
require_once __DIR__ . '/cv-analysis.php';

/**
 * Cloudways-native routes that do not fit the small CRUD handlers.
 *
 * This file deliberately returns false for routes owned by the earlier
 * handlers. index.php invokes it immediately before the final local 404.
 */

$runtimePath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (strpos($runtimePath, '/api/') !== 0) return false;
$runtimeMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

$runtimeJson = static function (int $status, $payload): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};
$runtimeCamel = static function (array $row): array {
    $out = [];
    foreach ($row as $key => $value) {
        $name = preg_replace_callback('/_([a-z])/', static fn(array $match): string => strtoupper($match[1]), (string) $key) ?? $key;
        $out[$name] = $value;
    }
    return $out;
};
$runtimeDecode = static function ($value) {
    if (!is_string($value) || $value === '') return $value;
    $decoded = json_decode($value, true);
    return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
};

try {
    $runtimeConfig = require dirname(__DIR__) . '/private_html/alwdaif-migration-config.php';
    $runtimePdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $runtimeConfig['host'], $runtimeConfig['port'], $runtimeConfig['database']),
        $runtimeConfig['username'],
        $runtimeConfig['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $now = (int) floor(microtime(true) * 1000);
    $body = in_array($runtimeMethod, ['POST', 'PUT', 'PATCH'], true)
        ? json_decode(file_get_contents('php://input') ?: '{}', true)
        : [];
    if (!is_array($body)) $body = [];

    if ($runtimePath === '/api/admin/settings/integrations' && $runtimeMethod === 'GET') {
        $runtimeJson(200, [
            'cvAnalysis' => alwdaifCvAvailable($runtimeConfig),
            'cvKeyConfigured' => trim((string)($runtimeConfig['openai_api_key']??getenv('OPENAI_API_KEY')?:''))!=='',
            'emailConfigured' => !empty($runtimeConfig['resend_api_key']??getenv('RESEND_API_KEY')) && !empty($runtimeConfig['resend_from']??getenv('RESEND_FROM')) && function_exists('curl_init'),
            'twitterConfigured' => ($runtimeConfig['twitter_manual_enabled']??false)===true && !empty($runtimeConfig['twitter_user_access_token']??getenv('TWITTER_USER_ACCESS_TOKEN')) && function_exists('curl_init'),
        ]); return true;
    }

    if (in_array($runtimePath, ['/api/homepage-settings', '/api/admin/homepage-settings', '/api/admin/site-settings'], true)) {
        $homepageSettings = $runtimePath !== '/api/admin/site-settings';
        $readSetting = $runtimePdo->prepare('SELECT `value` FROM `site_settings` WHERE `key` = ?');
        if ($runtimeMethod === 'GET') {
            if ($homepageSettings) {
                $readSetting->execute(['HOMEPAGE_SETTINGS']);
                $value = $readSetting->fetchColumn();
                if ($value === false && $runtimePath === '/api/homepage-settings') return false;
                $runtimeJson(200, $value === false ? null : json_decode((string) $value, true));
            } else {
                $readSetting->execute(['maintenanceMode']);
                $mode = $readSetting->fetchColumn() === 'true';
                $readSetting->execute(['maintenanceMessage']);
                $runtimeJson(200, ['maintenanceMode' => $mode, 'maintenanceMessage' => (string) $readSetting->fetchColumn()]);
            }
            return true;
        }
        if ($runtimePath === '/api/admin/homepage-settings' && $runtimeMethod === 'POST') {
            foreach (['sections', 'hero', 'latest_jobs', 'featured'] as $section) {
                if (!is_array($body[$section] ?? null)) {
                    $runtimeJson(400, ['message' => 'إعدادات الصفحة الرئيسية غير صالحة']);
                    return true;
                }
            }
            $settings = ['HOMEPAGE_SETTINGS' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        } elseif ($runtimePath === '/api/admin/site-settings' && $runtimeMethod === 'PUT') {
            if (!is_bool($body['maintenanceMode'] ?? null) || !is_string($body['maintenanceMessage'] ?? null)) {
                $runtimeJson(400, ['message' => 'إعدادات الصيانة غير صالحة']);
                return true;
            }
            $settings = ['maintenanceMode' => $body['maintenanceMode'] ? 'true' : 'false', 'maintenanceMessage' => trim($body['maintenanceMessage'])];
        } else {
            $runtimeJson(405, ['message' => 'Method not allowed']);
            return true;
        }
        $saveSetting = $runtimePdo->prepare('INSERT INTO `site_settings` (`key`, `value`, `updated_at`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = VALUES(`updated_at`)');
        $runtimePdo->beginTransaction();
        foreach ($settings as $key => $value) $saveSetting->execute([$key, $value, $now]);
        $runtimePdo->commit();
        $runtimeJson(200, ['success' => true]);
        return true;
    }

    if ($runtimePath === '/api/admin/support/open-count' && $runtimeMethod === 'GET') {
        $counts = $runtimePdo->query("SELECT COUNT(CASE WHEN `type` = 'complaint' AND `status` <> 'closed' THEN 1 END) AS openComplaints, COUNT(CASE WHEN `status` = 'open' THEN 1 END) AS totalOpen FROM `support_tickets`")->fetch();
        $runtimeJson(200, array_map('intval', $counts));
        return true;
    }

    if ($runtimePath === '/api/admin/announcements/read-stats' && $runtimeMethod === 'GET') {
        $total = (int) $runtimePdo->query('SELECT COUNT(*) FROM `community_members` WHERE `is_banned` = 0')->fetchColumn();
        $reads = $runtimePdo->query("SELECT `post_id`, COUNT(*) FROM `community_notifications` WHERE `type` = 'announcement' AND `is_read` = 1 GROUP BY `post_id`")->fetchAll(PDO::FETCH_KEY_PAIR);
        $stats = [];
        foreach ($runtimePdo->query('SELECT `id` FROM `announcements`')->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $stats[$id] = ['total' => $total, 'readCount' => (int) ($reads[$id] ?? 0)];
        }
        $runtimeJson(200, (object) $stats);
        return true;
    }

    if ($runtimeMethod === 'POST' && preg_match('#^/api/admin/trash/blogs/(\d+)/restore$#', $runtimePath, $match)) {
        $statement = $runtimePdo->prepare("UPDATE `blog_posts` SET `status` = 'draft', `trashed_at` = NULL, `updated_at` = ? WHERE `id` = ? AND (`status` = 'trash' OR `trashed_at` IS NOT NULL)");
        $statement->execute([$now, (int) $match[1]]);
        $restored = $statement->rowCount() === 1;
        $runtimeJson($restored ? 200 : 404, $restored ? ['success' => true] : ['message' => 'المقالة غير موجودة في المهملات']);
        return true;
    }

    if ($runtimePath === '/api/admin/store/goal' && in_array($runtimeMethod,['POST','PUT'],true)) {
        $goal=filter_var($body['goal'] ?? $body['monthlyGoal'] ?? null, FILTER_VALIDATE_INT);
        if ($goal===false || $goal<0) { $runtimeJson(400,['message'=>'Invalid monthly goal']); return true; }
        $runtimePdo->prepare('INSERT INTO `site_settings` (`key`,`value`,`updated_at`) VALUES (?,?,?) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`),`updated_at`=VALUES(`updated_at`)')->execute(['MONTHLY_REVENUE_GOAL',(string)$goal,$now]);
        $runtimeJson(200,['success'=>true,'monthlyGoal'=>$goal]); return true;
    }
    if (in_array($runtimePath, ['/api/admin/store/report','/api/admin/store/report/detailed'],true) && $runtimeMethod === 'GET') {
        $orders=$runtimePdo->query('SELECT `status`,`amount`,`service_slug`,`service_name`,`created_at` FROM `service_orders` ORDER BY `created_at`')->fetchAll();
        $stats=static function(array $list): array {
            $r=['revenue'=>0,'total'=>count($list),'completed'=>0,'pending'=>0,'inProgress'=>0,'cancelled'=>0];
            foreach($list as $o) {
                $key=match($o['status']){'completed'=>'completed','pending'=>'pending','in_progress'=>'inProgress','cancelled'=>'cancelled',default=>null};
                if($key!==null) $r[$key]++;
                if($key==='completed') $r['revenue']+=(int)$o['amount'];
            }
            return $r;
        };
        $top=static function(array $list): array {
            $r=[];
            foreach($list as $o) {
                $key=(string)$o['service_slug'];
                if(!isset($r[$key])) $r[$key]=['name'=>$o['service_name'],'count'=>0,'revenue'=>0];
                $r[$key]['count']++;
                if($o['status']==='completed') $r[$key]['revenue']+=(int)$o['amount'];
            }
            usort($r,static fn($a,$b)=>$b['count']<=>$a['count']);
            return array_slice($r,0,5);
        };
        $tz=new DateTimeZone('Asia/Riyadh');
        $today=new DateTimeImmutable('today',$tz);
        $month=$today->modify('first day of this month');
        $filter=static fn(array $list,DateTimeImmutable $from,DateTimeImmutable $to): array=>array_values(array_filter($list, static fn($o)=>(int)$o['created_at'] >= $from->getTimestamp()*1000 && (int)$o['created_at'] < $to->getTimestamp()*1000));
        if ($runtimePath==='/api/admin/store/report') {
            $goal=$runtimePdo->prepare('SELECT `value` FROM `site_settings` WHERE `key`=?');$goal->execute(['MONTHLY_REVENUE_GOAL']);
            $runtimeJson(200,['thisMonth'=>$stats($filter($orders,$month,$month->modify('+1 month'))),'lastMonth'=>$stats($filter($orders,$month->modify('-1 month'),$month)),'allTime'=>$stats($orders),'topServices'=>$top($orders),'monthlyGoal'=>(int)$goal->fetchColumn()]); return true;
        }
        $period=$_GET['period']??'month';
        if(!is_string($period)||!in_array($period,['today','week','month','year','all'],true)) { $runtimeJson(400,['message'=>'Invalid period']); return true; }
        $from=match($period){'today'=>$today,'week'=>$today->modify('-6 days'),'month'=>$month,'year'=>$today->modify('first day of January'),'all'=>new DateTimeImmutable('2000-01-01',$tz)};
        $until=$period==='month'?$month->modify('+1 month'):$today->modify('+1 day');
        $list=$period==='all'?$orders:$filter($orders,$from,$until);
        $groups=[];
        foreach($list as $o) {
            $date=(new DateTimeImmutable('@'.intdiv((int)$o['created_at'],1000)))->setTimezone($tz);
            $label=$date->format(match($period){'today'=>'H:00','week'=>'m-d','month'=>'d','year'=>'m',default=>'Y-m'});
            $groups[$label][]=$o;
        }
        ksort($groups);$breakdown=[];
        foreach($groups as $label=>$group) $breakdown[]=['label'=>(string)$label]+$stats($group);
        $runtimeJson(200,['period'=>$period,'stats'=>$stats($list),'breakdown'=>$breakdown,'topServices'=>$top($list)]); return true;
    }
    if ($runtimePath === '/api/admin/community/stats' && $runtimeMethod === 'GET') {
        $count = static fn(string $table, string $where=''): int => (int) $runtimePdo->query('SELECT COUNT(*) FROM `'.$table.'` '.$where)->fetchColumn();
        $members=$count('community_members');
        $posts=$count('community_posts', "WHERE `status`='published'");
        $comments=$count('community_comments', "WHERE `status`='published'");
        $online=$runtimePdo->prepare('SELECT COUNT(*) FROM `community_members` WHERE `last_active`>?');
        $online->execute([$now-900000]);
        $runtimeJson(200, [
            'membersCount'=>$members, 'postsCount'=>$posts, 'commentsCount'=>$comments,
            'onlineCount'=>(int)$online->fetchColumn(), 'totalPosts'=>$posts, 'totalMembers'=>$members,
            'totalCategories'=>$count('community_categories'), 'totalModerators'=>$count('community_moderators','WHERE `is_active`=1'),
            'totalPermissions'=>$count('community_moderator_permissions'), 'totalReports'=>$count('community_reports'),
            'pendingReports'=>$count('community_reports',"WHERE `status`='pending'"),
            'totalModeratorRequests'=>$count('community_moderator_requests'),
            'pendingModeratorRequests'=>$count('community_moderator_requests',"WHERE `status`='pending'"),
        ]); return true;
    }
    if ($runtimePath === '/api/admin/analytics' && $runtimeMethod === 'GET') {
        $day = $now - 86400000;
        $week = $now - 604800000;
        $metrics = [
            'totalJobs' => ["SELECT COUNT(*) FROM `jobs` WHERE `status` = 'published' AND `trashed_at` IS NULL", []],
            'totalBlogs' => ["SELECT COUNT(*) FROM `blog_posts` WHERE `status` = 'published' AND `trashed_at` IS NULL", []],
            'totalOrganizations' => ['SELECT COUNT(*) FROM `organizations`', []],
            'jobs24h' => ["SELECT COUNT(*) FROM `jobs` WHERE `status` = 'published' AND `trashed_at` IS NULL AND `created_at` >= ?", [$day]],
            'blogs24h' => ['SELECT COUNT(*) FROM `blog_posts` WHERE `created_at` >= ?', [$day]],
            'communityPosts24h' => ['SELECT COUNT(*) FROM `community_posts` WHERE `created_at` >= ?', [$day]],
            'communityComments24h' => ['SELECT COUNT(*) FROM `community_comments` WHERE `created_at` >= ?', [$day]],
            'newMembers24h' => ['SELECT COUNT(*) FROM `community_members` WHERE `created_at` >= ?', [$day]],
            'communityPosts7d' => ['SELECT COUNT(*) FROM `community_posts` WHERE `created_at` >= ?', [$week]],
            'announcements24h' => ['SELECT COUNT(*) FROM `announcements` WHERE `created_at` >= ?', [$day]],
            'totalMembers' => ['SELECT COUNT(*) FROM `community_members`', []],
            'totalCvAnalyses' => ['SELECT COUNT(*) FROM `cv_analysis_history`', []],
            'onlineNow' => ['SELECT COUNT(*) FROM `community_members` WHERE `is_banned` = 0 AND `last_active` >= ?', [$now - 300000]],
        ];
        $result = [];
        foreach ($metrics as $key => [$sql, $parameters]) {
            $statement = $runtimePdo->prepare($sql);
            $statement->execute($parameters);
            $result[$key] = (int) $statement->fetchColumn();
        }
        $result['topJobs'] = $runtimePdo->query("SELECT `id`,`title`,`company`,`view_count` AS viewCount,`category` FROM `jobs` WHERE `status` = 'published' AND `trashed_at` IS NULL ORDER BY `view_count` DESC, `id` DESC LIMIT 5")->fetchAll();
        $result['categoryBreakdown'] = (object) $runtimePdo->query("SELECT `category`, COUNT(*) FROM `jobs` WHERE `status` = 'published' AND `trashed_at` IS NULL GROUP BY `category`")->fetchAll(PDO::FETCH_KEY_PAIR);
        $runtimeJson(200, $result);
        return true;
    }

    if ($runtimePath === '/api/admin/weekly-summary/generate' && $runtimeMethod === 'POST') {
        $reportLock = $runtimePdo->prepare('SELECT GET_LOCK(?, 5)');
        $lockName = 'alwdaif-weekly-' . substr(hash('sha256', $runtimeConfig['database']), 0, 20);
        $reportLock->execute([$lockName]);
        if ((int) $reportLock->fetchColumn() !== 1) {
            $runtimeJson(503, ['message' => 'يجري توليد ملخص آخر. حاول مجدداً']);
            return true;
        }
        try {
            $recent = $runtimePdo->query('SELECT `id`, `generated_at` FROM `weekly_summaries` ORDER BY `generated_at` DESC, `id` DESC LIMIT 2')->fetchAll();
            $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Riyadh'));
            $sameDay = isset($recent[0]) && $recent[0]['generated_at'] >= $today->getTimestamp() * 1000;
            if ($sameDay && ($body['replace'] ?? false) !== true) {
                $runtimeJson(409, ['conflict' => true, 'message' => 'يوجد ملخص مولّد اليوم بالفعل']);
                return true;
            }
            $start = (int) ($recent[$sameDay ? 1 : 0]['generated_at'] ?? ($now - 604800000));
            $jobFilter = "`status` = 'published' AND `trashed_at` IS NULL AND `is_active` = 1";
            $jobs = $runtimePdo->prepare("SELECT `id`, `title`, `company`, `view_count` AS viewCount, `category`, `location` FROM `jobs` WHERE $jobFilter AND `created_at` >= ? ORDER BY `view_count` DESC, `id` DESC LIMIT 15");
            $jobs->execute([$start]);
            $topJobs = $jobs->fetchAll();
            $countJobs = $runtimePdo->prepare("SELECT COUNT(*) FROM `jobs` WHERE $jobFilter AND `created_at` >= ?");
            $countJobs->execute([$start]);
            $jobCount = (int) $countJobs->fetchColumn();
            $members = $runtimePdo->prepare('SELECT COUNT(*) FROM `community_members` WHERE `created_at` >= ? AND `is_banned` = 0');
            $members->execute([$start]);
            $memberCount = (int) $members->fetchColumn();
            $periodStart = (new DateTimeImmutable('@' . intdiv($start, 1000)))->setTimezone(new DateTimeZone('Asia/Riyadh'));
            $label = $periodStart->format('Y-m-d') . ' — ' . $today->format('Y-m-d');
            $narrative = "نُشرت {$jobCount} وظيفة جديدة وانضم {$memberCount} عضو خلال الفترة.";
            $stats = "الوظائف الجديدة: {$jobCount}\nالأعضاء الجدد: {$memberCount}";
            $values = [$label, $now, $narrative, '', '', $stats, '', json_encode($topJobs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
            if ($sameDay) {
                $save = $runtimePdo->prepare('UPDATE `weekly_summaries` SET `week_label`=?, `generated_at`=?, `narrative`=?, `top_jobs_section`=?, `top_posts_section`=?, `stats_snapshot`=?, `ai_advice`=?, `top_jobs_data`=?, `top_posts_data`=NULL, `stats_data`=NULL WHERE `id`=?');
                $values[] = $recent[0]['id'];
            } else {
                $save = $runtimePdo->prepare('INSERT INTO `weekly_summaries` (`week_label`,`generated_at`,`narrative`,`top_jobs_section`,`top_posts_section`,`stats_snapshot`,`ai_advice`,`top_jobs_data`) VALUES (?,?,?,?,?,?,?,?)');
            }
            $save->execute($values);
            $runtimeJson($sameDay ? 200 : 201, ['success' => true, 'id' => $sameDay ? (int) $recent[0]['id'] : (int) $runtimePdo->lastInsertId()]);
            return true;
        } finally {
            $releaseLock = $runtimePdo->prepare('SELECT RELEASE_LOCK(?)');
            $releaseLock->execute([$lockName]);
        }
    }

    $memberId = null;
    $communityToken = trim((string) ($_SERVER['HTTP_X_COMMUNITY_TOKEN'] ?? ''));
    if ($communityToken !== '') {
        $statement = $runtimePdo->prepare('SELECT t.`member_id` FROM `community_auth_tokens` t JOIN `community_members` m ON m.`id`=t.`member_id` WHERE m.`is_banned`=0 AND `token_hash`=? AND `expires_at`>? LIMIT 1');
        $statement->execute([hash('sha256', $communityToken), $now]);
        $value = $statement->fetchColumn();
        if ($value !== false) $memberId = (int) $value;
    }
    $requireMember = static function () use (&$memberId, $runtimeJson): int {
        if (!$memberId) {
            $runtimeJson(401, ['message' => 'يجب تسجيل الدخول أولاً']);
            exit;
        }
        return $memberId;
    };

    if ($runtimePath === '/api/pages' && $runtimeMethod === 'GET') {
        $rows = $runtimePdo->query("SELECT * FROM `pages` WHERE `status`='published' AND `trashed_at` IS NULL ORDER BY `id`")->fetchAll();
        $runtimeJson(200, array_map($runtimeCamel, $rows)); return true;
    }
    if (preg_match('#^/api/services/([^/]+)$#', $runtimePath, $match) === 1 && $runtimeMethod === 'GET') {
        $statement = $runtimePdo->prepare('SELECT * FROM `services` WHERE `slug`=? AND `is_active`=1 LIMIT 1');
        $statement->execute([urldecode($match[1])]); $row = $statement->fetch();
        if ($row && isset($row['variants'])) $row['variants'] = $runtimeDecode($row['variants']);
        if ($row && $row['slug']==='cv-analysis-credits') $row['available']=alwdaifCvAvailable($runtimeConfig);
        $runtimeJson($row ? 200 : 404, $row ? $runtimeCamel($row) : ['message' => 'الخدمة غير موجودة']); return true;
    }
    if (preg_match('#^/api/organizations/(\d+)/jobs$#', $runtimePath, $match) === 1 && $runtimeMethod === 'GET') {
        $statement = $runtimePdo->prepare("SELECT * FROM `jobs` WHERE `organization_id`=? AND `status`='published' AND `trashed_at` IS NULL ORDER BY `created_at` DESC");
        $statement->execute([(int) $match[1]]); $runtimeJson(200, array_map($runtimeCamel, alwdaifAttachJobOrganizations($runtimePdo, $statement->fetchAll()))); return true;
    }
    if (($runtimePath === '/api/jobs/related' || preg_match('#^/api/jobs/(\d+)/related$#', $runtimePath) === 1) && $runtimeMethod === 'GET') {
        $id = (int) ($_GET['id'] ?? ($_GET['excludeId'] ?? 0));
        if (!$id && preg_match('#^/api/jobs/(\d+)/related$#', $runtimePath, $match)) $id = (int) $match[1];
        $statement = $runtimePdo->prepare("SELECT j2.* FROM `jobs` j1 JOIN `jobs` j2 ON j2.`category`=j1.`category` WHERE j1.`id`=? AND j2.`id`<>j1.`id` AND j2.`status`='published' AND j2.`trashed_at` IS NULL ORDER BY j2.`created_at` DESC LIMIT 6");
        $statement->execute([$id]); $runtimeJson(200, array_map($runtimeCamel, alwdaifAttachJobOrganizations($runtimePdo, $statement->fetchAll()))); return true;
    }
    if ($runtimePath === '/api/blog/related' && $runtimeMethod === 'GET') {
        $id = (int) ($_GET['id'] ?? 0);
        $statement = $runtimePdo->prepare("SELECT b2.* FROM `blog_posts` b1 JOIN `blog_posts` b2 ON b2.`category`=b1.`category` WHERE b1.`id`=? AND b2.`id`<>b1.`id` AND b2.`status`='published' AND b2.`trashed_at` IS NULL ORDER BY b2.`created_at` DESC LIMIT 4");
        $statement->execute([$id]); $runtimeJson(200, array_map($runtimeCamel, $statement->fetchAll())); return true;
    }
    if ($runtimePath === '/api/employer-jobs-all' && $runtimeMethod === 'GET') {
        $rows = alwdaifPublicEmployerJobs($runtimePdo);
        $runtimeJson(200, array_map($runtimeCamel, $rows)); return true;
    }
    if ($runtimePath === '/api/employer-jobs/closed' && $runtimeMethod === 'GET') {
        $statement = $runtimePdo->prepare("SELECT * FROM `employer_jobs` WHERE `trashed_at` IS NULL AND (`status`='closed' OR (`status`='published' AND `deadline_date` IS NOT NULL AND `deadline_date`<=?)) ORDER BY `created_at` DESC");
        $statement->execute([$now]); $runtimeJson(200, array_map($runtimeCamel, $statement->fetchAll())); return true;
    }
    if (preg_match('#^/api/employer-jobs/(\d+)$#', $runtimePath, $match) === 1 && $runtimeMethod === 'GET') {
        $statement = $runtimePdo->prepare("SELECT * FROM `employer_jobs` WHERE `id`=? AND `trashed_at` IS NULL AND `status` IN ('published','closed') LIMIT 1");
        $statement->execute([(int) $match[1]]); $row = $statement->fetch();
        if ($row) $runtimePdo->prepare('UPDATE `employer_jobs` SET `view_count`=`view_count`+1 WHERE `id`=?')->execute([(int) $match[1]]);
        $runtimeJson($row ? 200 : 404, $row ? $runtimeCamel($row) : ['message' => 'الوظيفة غير موجودة']); return true;
    }
    if (preg_match('#^/api/employer-jobs/(\d+)/similar$#', $runtimePath, $match) === 1 && $runtimeMethod === 'GET') {
        $statement = $runtimePdo->prepare("SELECT e2.* FROM `employer_jobs` e1 JOIN `employer_jobs` e2 ON e2.`region`=e1.`region` WHERE e1.`id`=? AND e2.`id`<>e1.`id` AND e2.`status`='published' AND e2.`trashed_at` IS NULL ORDER BY e2.`created_at` DESC LIMIT 6");
        $statement->execute([(int) $match[1]]); $runtimeJson(200, array_map($runtimeCamel, $statement->fetchAll())); return true;
    }
    if ($runtimePath === '/api/employer-jobs' && $runtimeMethod === 'POST') {
        foreach (['title', 'company', 'description', 'contactValue', 'submitterName', 'submitterEmail'] as $required) {
            if (trim((string) ($body[$required] ?? '')) === '') { $runtimeJson(400, ['message' => 'بيانات الوظيفة ناقصة']); return true; }
        }
        $contactMethod = $body['contactMethod'] ?? 'email';
        $contactValue = trim((string) $body['contactValue']);
        if (!filter_var($body['submitterEmail'], FILTER_VALIDATE_EMAIL)
            || !in_array($contactMethod, ['email','phone','url'], true)
            || ($contactMethod === 'email' && !filter_var($contactValue, FILTER_VALIDATE_EMAIL))
            || ($contactMethod === 'url' && (!filter_var($contactValue, FILTER_VALIDATE_URL) || !in_array(strtolower(parse_url($contactValue, PHP_URL_SCHEME) ?? ''), ['http','https'], true)))
            || ($contactMethod === 'phone' && preg_match('/^\+?[0-9 ()-]{7,20}$/', $contactValue) !== 1)) {
            $runtimeJson(400, ['message'=>'بيانات التواصل غير صحيحة']); return true;
        }
        $deadline = alwdaifDeadlineMillis($body['deadlineDate'] ?? null);
        $statement = $runtimePdo->prepare('INSERT INTO `employer_jobs` (`title`,`company`,`region`,`city`,`work_schedule`,`work_mode`,`description`,`requirements`,`target_gender`,`target_nationality`,`contact_method`,`contact_value`,`submitter_name`,`submitter_email`,`status`,`deadline_date`,`view_count`,`created_at`,`updated_at`) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,\'pending\',?,0,?,?)');
        $statement->execute([
            $body['title'], $body['company'], $body['region'] ?? null, $body['city'] ?? null,
            $body['workSchedule'] ?? null, $body['workMode'] ?? null, $body['description'], $body['requirements'] ?? null,
            $body['targetGender'] ?? 'all', $body['targetNationality'] ?? 'all', $body['contactMethod'] ?? 'email',
            $contactValue, $body['submitterName'], $body['submitterEmail'], $deadline, $now, $now,
        ]);
        $runtimeJson(201, ['success' => true, 'id' => (int) $runtimePdo->lastInsertId()]); return true;
    }
    if (preg_match('#^/api/(?:employer-jobs/(\d+)/report|job-reports)$#', $runtimePath, $match) === 1 && $runtimeMethod === 'POST') {
        $jobId = isset($match[1]) ? (int) $match[1] : (int) ($body['jobId'] ?? 0);
        $table = strpos($runtimePath, 'employer-jobs') !== false ? 'employer_job_reports' : 'job_reports';
        $column = $table === 'employer_job_reports' ? 'employer_job_id' : 'job_id';
        if ($jobId < 1 || trim((string) ($body['reason'] ?? '')) === '') { $runtimeJson(400, ['message' => 'بيانات البلاغ ناقصة']); return true; }
        $statement = $runtimePdo->prepare("INSERT INTO `$table` (`$column`,`reporter_name`,`reporter_email`,`reason`,`details`,`status`,`created_at`) VALUES (?,?,?,?,?,'pending',?)");
        $statement->execute([$jobId, $body['reporterName'] ?? null, $body['reporterEmail'] ?? null, $body['reason'], $body['details'] ?? null, $now]);
        $runtimeJson(201, ['success' => true]); return true;
    }
    if ($runtimePath === '/api/market-indicators' && $runtimeMethod === 'GET') {
        $row = $runtimePdo->query('SELECT `snapshot_data`,`generated_at` FROM `daily_market_snapshots` ORDER BY `generated_at` DESC LIMIT 1')->fetch();
        $payload = $row ? $runtimeDecode($row['snapshot_data']) : [];
        if (!is_array($payload)) $payload = [];
        $payload['generatedAt'] = $row ? (int) $row['generated_at'] : null;
        $runtimeJson(200, $payload); return true;
    }
    if ($runtimePath === '/api/seo/page' && $runtimeMethod === 'GET') {
        $page = (string) ($_GET['path'] ?? '/');
        $statement = $runtimePdo->prepare('SELECT * FROM `seo_settings` WHERE `page_path`=? LIMIT 1');
        $statement->execute([$page]); $row = $statement->fetch();
        $runtimeJson(200, $row ? $runtimeCamel($row) : []); return true;
    }
    if (strpos($runtimePath, '/api/seo-settings') === 0 && $runtimeMethod === 'GET') {
        $rows = $runtimePdo->query('SELECT * FROM `seo_settings` ORDER BY `id`')->fetchAll();
        $runtimeJson(200, array_map($runtimeCamel, $rows)); return true;
    }
    if ($runtimePath === '/api/ads/smart' && $runtimeMethod === 'GET') {
        $ad = $runtimePdo->query('SELECT * FROM `ads` WHERE `is_active`=1 AND `deleted_at` IS NULL ORDER BY `priority` DESC, RAND() LIMIT 1')->fetch();
        if ($ad) {
            $url=trim((string)($ad['link_url']??''));
            if ($url===''||$url==='#'||preg_match('/[\x00-\x20\\\\]/',$url)||(!str_starts_with($url,'/')&&!preg_match('#^https?://#i',$url))||str_starts_with($url,'//')) $ad['link_url']=null;
            elseif(preg_match('#^/store/services/([^/?\#]+)$#',$url,$m)){
                $q=$runtimePdo->prepare('SELECT 1 FROM services WHERE slug=? AND is_active=1');$q->execute([urldecode($m[1])]);
                if(!$q->fetchColumn()||($m[1]==='cv-analysis-credits'&&!alwdaifCvAvailable($runtimeConfig)))$ad['link_url']=null;
            }
        }
        $runtimeJson(200, $ad === false ? null : $runtimeCamel($ad)); return true;
    }
    if (preg_match('#^/api/announcements/(\d+)$#', $runtimePath, $match) === 1 && $runtimeMethod === 'GET') {
        $row = alwdaifVisibleAnnouncements($runtimePdo, $memberId !== null, (int) $match[1])[0] ?? null;
        $runtimeJson($row ? 200 : 404, $row ? $runtimeCamel($row) : ['message' => 'الإعلان غير موجود']); return true;
    }
    if ($runtimePath === '/api/weekly-summary/latest' && $runtimeMethod === 'GET') {
        $row = $runtimePdo->query('SELECT * FROM `weekly_summaries` ORDER BY `generated_at` DESC LIMIT 1')->fetch();
        $runtimeJson(200, $row ? $runtimeCamel($row) : null); return true;
    }
    if ($runtimePath === '/api/weekly-summary/all' && $runtimeMethod === 'GET') {
        $rows = $runtimePdo->query('SELECT * FROM `weekly_summaries` ORDER BY `generated_at` DESC')->fetchAll();
        $runtimeJson(200, array_map($runtimeCamel, $rows)); return true;
    }
    if ($runtimePath === '/api/weekly-summary/subscribers-count' && $runtimeMethod === 'GET') {
        $count = (int) $runtimePdo->query('SELECT COUNT(*) FROM `weekly_subscriptions` WHERE `is_active`=1')->fetchColumn();
        $runtimeJson(200, ['count' => $count]); return true;
    }
    if ($runtimePath === '/api/weekly-summary/subscription-status' && $runtimeMethod === 'GET') {
        $mid = $requireMember();
        $statement = $runtimePdo->prepare('SELECT * FROM `weekly_subscriptions` WHERE `user_id`=? LIMIT 1');
        $statement->execute([(string) $mid]); $row = $statement->fetch();
        $runtimeJson(200, ['subscribed' => $row && (int) $row['is_active'] === 1, 'subscription' => $row ? $runtimeCamel($row) : null]); return true;
    }
    if (in_array($runtimePath, ['/api/weekly-summary/subscribe', '/api/weekly-summary/unsubscribe'], true) && $runtimeMethod === 'POST') {
        $mid = $requireMember();
        $active = $runtimePath === '/api/weekly-summary/subscribe' ? 1 : 0;
        $email = trim((string) ($body['email'] ?? ''));
        if ($active && !filter_var($email, FILTER_VALIDATE_EMAIL)) { $runtimeJson(400, ['message' => 'البريد غير صالح']); return true; }
        $statement = $runtimePdo->prepare('INSERT INTO `weekly_subscriptions` (`user_id`,`email`,`display_name`,`subscribed_at`,`is_active`) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE `email`=VALUES(`email`),`display_name`=VALUES(`display_name`),`is_active`=VALUES(`is_active`)');
        $statement->execute([(string) $mid, $email, $body['displayName'] ?? null, $now, $active]);
        $runtimeJson(200, ['success' => true, 'subscribed' => (bool) $active]); return true;
    }
    if ($runtimePath === '/api/weekly-summary/top-employer-jobs' && $runtimeMethod === 'GET') {
        $rows = $runtimePdo->query("SELECT * FROM `employer_jobs` WHERE `status`='published' AND `trashed_at` IS NULL ORDER BY `view_count` DESC LIMIT 10")->fetchAll();
        $runtimeJson(200, array_map($runtimeCamel, $rows)); return true;
    }
    if ($runtimePath === '/api/weekly-summary/top-blog-posts' && $runtimeMethod === 'GET') {
        $rows = $runtimePdo->query("SELECT * FROM `blog_posts` WHERE `status`='published' AND `trashed_at` IS NULL ORDER BY `view_count` DESC LIMIT 10")->fetchAll();
        $runtimeJson(200, array_map($runtimeCamel, $rows)); return true;
    }
    if ($runtimePath === '/api/weekly-summary/weekly-market-indicators' && $runtimeMethod === 'GET') {
        $rows = $runtimePdo->query('SELECT * FROM `daily_market_snapshots` ORDER BY `generated_at` DESC LIMIT 7')->fetchAll();
        $runtimeJson(200, array_map($runtimeCamel, $rows)); return true;
    }
    if ($runtimePath === '/api/contact' && $runtimeMethod === 'POST') {
        $name = trim((string) ($body['name'] ?? '')); $email = trim((string) ($body['email'] ?? '')); $message = trim((string) ($body['message'] ?? ''));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || $message === '') { $runtimeJson(400, ['message' => 'بيانات التواصل غير مكتملة']); return true; }
        $runtimePdo->exec('CREATE TABLE IF NOT EXISTS `contact_messages` (`id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, `name` TEXT NOT NULL, `email` TEXT NOT NULL, `subject` TEXT NULL, `message` LONGTEXT NOT NULL, `status` VARCHAR(32) NOT NULL DEFAULT \'new\', `created_at` BIGINT NOT NULL) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $statement = $runtimePdo->prepare('INSERT INTO `contact_messages` (`name`,`email`,`subject`,`message`,`created_at`) VALUES (?,?,?,?,?)');
        $statement->execute([$name, $email, $body['subject'] ?? null, $message, $now]);
        $runtimeJson(201, ['success' => true]); return true;
    }
    if ($runtimePath === '/api/online/heartbeat' && $runtimeMethod === 'POST') {
        $runtimePdo->exec('CREATE TABLE IF NOT EXISTS `online_visitors` (`visitor_id` VARCHAR(128) PRIMARY KEY, `last_seen` BIGINT NOT NULL, INDEX `online_last_seen_idx` (`last_seen`)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $visitor = substr(hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . (string) ($_SERVER['HTTP_USER_AGENT'] ?? '')), 0, 64);
        $statement = $runtimePdo->prepare('INSERT INTO `online_visitors` (`visitor_id`,`last_seen`) VALUES (?,?) ON DUPLICATE KEY UPDATE `last_seen`=VALUES(`last_seen`)');
        $statement->execute([$visitor, $now]); $runtimeJson(200, ['success' => true]); return true;
    }
    if ($runtimePath === '/api/online/count' && $runtimeMethod === 'GET') {
        $runtimePdo->exec('CREATE TABLE IF NOT EXISTS `online_visitors` (`visitor_id` VARCHAR(128) PRIMARY KEY, `last_seen` BIGINT NOT NULL, INDEX `online_last_seen_idx` (`last_seen`)) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        $statement = $runtimePdo->prepare('SELECT COUNT(*) FROM `online_visitors` WHERE `last_seen`>?'); $statement->execute([$now - 300000]);
        $runtimeJson(200, ['count' => (int) $statement->fetchColumn()]); return true;
    }
    if ($runtimePath === '/api/community/job-alerts' && in_array($runtimeMethod, ['GET', 'PUT', 'POST'], true)) {
        $mid = $requireMember();
        if ($runtimeMethod === 'GET') {
            $statement = $runtimePdo->prepare('SELECT * FROM `job_alert_preferences` WHERE `member_id`=? LIMIT 1'); $statement->execute([$mid]); $row = $statement->fetch();
            $runtimeJson(200, $row ? $runtimeCamel($row) : ['memberId' => $mid, 'categories' => [], 'isEnabled' => false]); return true;
        }
        $categories = json_encode($body['categories'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $enabled = !empty($body['isEnabled']) ? 1 : 0;
        $statement = $runtimePdo->prepare('INSERT INTO `job_alert_preferences` (`member_id`,`categories`,`is_enabled`,`created_at`,`updated_at`) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE `categories`=VALUES(`categories`),`is_enabled`=VALUES(`is_enabled`),`updated_at`=VALUES(`updated_at`)');
        $statement->execute([$mid, $categories, $enabled, $now, $now]); $runtimeJson(200, ['success' => true]); return true;
    }
    if ($runtimePath === '/api/community/job-credits' && $runtimeMethod === 'GET') {
        $mid = $requireMember(); $statement = $runtimePdo->prepare('SELECT `balance`,`expires_at` FROM `job_application_credits` WHERE `member_id`=? LIMIT 1'); $statement->execute([$mid]); $row = $statement->fetch();
        if($row && $row['expires_at']!==null && (int)$row['expires_at']<=$now)$row['balance']=0;
        $runtimeJson(200, $row ? $runtimeCamel($row) : ['balance' => 0, 'expiresAt' => null]); return true;
    }
    if ($runtimePath === '/api/community/my-job-applications' && $runtimeMethod === 'GET') {
        $mid = $requireMember(); $statement = $runtimePdo->prepare('SELECT * FROM `job_application_requests` WHERE `member_id`=? ORDER BY `created_at` DESC'); $statement->execute([$mid]);
        $runtimeJson(200, array_map($runtimeCamel, $statement->fetchAll())); return true;
    }
    if ($runtimePath === '/api/cv-analysis/history' && $runtimeMethod === 'GET') {
        $mid = $requireMember(); $statement = $runtimePdo->prepare('SELECT * FROM `cv_analysis_history` WHERE `member_id`=? ORDER BY `created_at` DESC'); $statement->execute([$mid]);
        $runtimeJson(200, array_map($runtimeCamel, $statement->fetchAll())); return true;
    }
    if ($runtimePath === '/api/cv-analysis/usage' && $runtimeMethod === 'GET') {
        $mid = $requireMember(); $statement = $runtimePdo->prepare('SELECT cv_analysis_used,cv_analysis_paid_credits,cv_analysis_paid_credits_expires_at FROM community_members WHERE id=?');$statement->execute([$mid]);$r=$statement->fetch();
        $runtimeJson(200,alwdaifCvUsage($r,$now,alwdaifCvAvailable($runtimeConfig)));return true;
    }
    if(preg_match('#^/api/(jobs|employer-jobs)/(\d+)/analyze-cv$#',$runtimePath,$m)&&$runtimeMethod==='POST'){
        return alwdaifCvAnalyze($runtimePdo,$runtimeConfig,$requireMember(),$m[1],(int)$m[2],$runtimeJson);
    }

    return false;
} catch (InvalidArgumentException $error) {
    $runtimeJson(400, ['message'=>$error->getMessage()]); return true;
} catch (Throwable $error) {
    error_log('Cloudways runtime API error: ' . $error->getMessage());
    $runtimeJson(500, ['message' => 'تعذر إكمال الطلب']);
    return true;
}
