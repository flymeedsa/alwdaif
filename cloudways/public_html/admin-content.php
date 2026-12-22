<?php

declare(strict_types=1);
require_once __DIR__ . '/input-validation.php';

/** Authenticated CRUD QA layer for core Cloudways/MariaDB content. */

$contentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$isQaContent = strpos($contentPath, '/api/_cloudways/admin/') === 0;
$contentPrefix = $isQaContent ? '/api/_cloudways/admin/' : '/api/admin/';
if (strpos($contentPath, $contentPrefix) !== 0) return false;

$resourceMap = [
    'jobs' => 'jobs',
    'organizations' => 'organizations',
    'organization-types' => 'organization_types',
    'admins' => 'admins',
    'categories' => 'categories',
    'blog' => 'blog_posts',
    'blog-categories' => 'blog_categories',
    'services' => 'services',
    'results' => 'results',
    'ads' => 'ads',
    'announcements' => 'announcements',
    'faq' => 'faq_items',
    'pages' => 'pages',
    'permissions' => 'permissions',
    'seo' => 'seo_settings',
    'service-orders' => 'service_orders',
    'employer-jobs' => 'employer_jobs',
    'job-applications' => 'job_application_requests',
    'media' => 'media',
    'faq/categories' => 'faq_categories',
    'community/categories' => 'community_categories',
    'community/posts' => 'community_posts',
    'community/members' => 'community_members',
    'community/ranks' => 'member_ranks',
    'support/tickets' => 'support_tickets',
    'community/moderator-permissions' => 'community_moderator_permissions',
    'community/moderator-requests' => 'community_moderator_requests',
    'community/moderators' => 'community_moderators',
    'community/reports' => 'community_reports',
    'job-reports' => 'job_reports',
    'employer-job-reports' => 'employer_job_reports',
    'member-credits' => 'job_application_credits',
    'job-credits' => 'job_application_credits',
    'credit-adjustments' => 'credit_adjustments',
    'weekly-summary/subscribers' => 'weekly_subscriptions',
];
$relative = substr($contentPath, strlen($contentPrefix));
$parts = array_values(array_filter(explode('/', $relative), static fn(string $part): bool => $part !== ''));
$resource = $parts[0] ?? '';
$idPartIndex = 1;
if (isset($parts[1]) && isset($resourceMap[$resource . '/' . $parts[1]])) {
    $resource .= '/' . $parts[1];
    $idPartIndex = 2;
}
if (!isset($resourceMap[$resource])) return false;
if ($resource === 'announcements' && ($parts[1] ?? '') === 'read-stats') return false;
$statusAction = $resource === 'employer-jobs'
    && isset($parts[1], $parts[2])
    && ctype_digit($parts[1])
    && $parts[2] === 'status';
$supportAction = $resource === 'support/tickets'
    && isset($parts[2], $parts[3])
    && ctype_digit($parts[2])
    && in_array($parts[3], ['reply', 'status'], true);
$staffPermissionsAction = $resource === 'admins'
    && count($parts) === 3 && ctype_digit($parts[1]) && $parts[2] === 'permissions';
$mediaTrash = $resource === 'media' && count($parts) === 2 && $parts[1] === 'trash';
$mediaAction = $resource === 'media' && count($parts) === 3 && ctype_digit($parts[1]) && in_array($parts[2], ['restore','permanent'], true);
if (count($parts) > $idPartIndex + 1 && !$statusAction && !$supportAction && !$staffPermissionsAction && !$mediaAction) return false;
if (isset($parts[$idPartIndex]) && !ctype_digit($parts[$idPartIndex]) && !$mediaTrash) return false;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$sendContentJson = static function (int $status, $payload): void {
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
};
$base64UrlDecodeContent = static function (string $value): string {
    return (string) base64_decode(strtr($value, '-_', '+/'), true);
};
$snake = static function (string $value): string {
    return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $value) ?? $value);
};
$camel = static function (string $value): string {
    return preg_replace_callback('/_([a-z])/', static fn(array $match): string => strtoupper($match[1]), $value) ?? $value;
};
$normalizeContentRow = static function (array $row) use ($camel, $resource): array {
    if ($resource === 'employer-jobs' && ($row['status'] ?? '') === 'trash') $row['status'] = 'trashed';
    if ($resource === 'admins') {
        $row['has_password'] = password_get_info((string) ($row['password'] ?? ''))['algo'] !== null;
    }
    unset($row['password'], $row['reset_token'], $row['reset_token_expires']);
    $result = [];
    foreach ($row as $key => $value) {
        $result[$camel((string) $key)] = $value;
    }
    return $result;
};

try {
    $config = require dirname(__DIR__) . '/private_html/alwdaif-migration-config.php';
    $header = $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? ($_SERVER['HTTP_AUTHORIZATION'] ?? '');
    $token = preg_replace('/^Bearer\s+/i', '', trim((string) $header));
    if (!$token || strpos($token, '.') === false) {
        $sendContentJson(401, ['message' => 'Unauthorized']); return true;
    }
    [$payloadPart, $signaturePart] = explode('.', $token, 2);
    $expected = hash_hmac('sha256', $payloadPart, $config['token'], true);
    $provided = $base64UrlDecodeContent($signaturePart);
    $payload = json_decode($base64UrlDecodeContent($payloadPart), true);
    if (!hash_equals($expected, $provided) || !is_array($payload) || (int) ($payload['expires'] ?? 0) < time()) {
        $sendContentJson(401, ['message' => 'Unauthorized']); return true;
    }

    $pdo = new PDO(
        sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['database']),
        $config['username'], $config['password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
    );
    $table = $resourceMap[$resource];
    $columns = [];
    foreach ($pdo->query('SHOW COLUMNS FROM `' . $table . '`')->fetchAll() as $column) $columns[(string) $column['Field']] = true;
    $id = isset($parts[$idPartIndex]) && ctype_digit($parts[$idPartIndex]) ? (int) $parts[$idPartIndex] : null;
    $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
    // Role and moderation grants are security-sensitive, not ordinary edits.
    if (in_array($resource,['community/moderators','community/moderator-permissions','community/moderator-requests'],true) &&
        $method!=='GET' && !alwdaifIsSuperAdmin($guardAdmin['role']??null)) {
        $sendContentJson(403,['message'=>'Forbidden']);return true;
    }
    if ($resource==='community/moderator-requests' && $id!==null && $method==='PUT') {
        $body=json_decode(file_get_contents('php://input')?:'{}',true);
        $status=$body['status']??'';
        if(!in_array($status,['approved','rejected'],true)){$sendContentJson(400,['message'=>'Invalid status']);return true;}
        $pdo->beginTransaction();
        $s=$pdo->prepare('SELECT * FROM community_moderator_requests WHERE id=? FOR UPDATE');$s->execute([$id]);$row=$s->fetch();
        if(!$row){$pdo->rollBack();$sendContentJson(404,['message'=>'Not found']);return true;}
        if($row['status']!=='pending' && $row['status']!==$status){$pdo->rollBack();$sendContentJson(409,['message'=>'Request already resolved']);return true;}
        if($row['status']==='pending'){
            $now=(int)floor(microtime(true)*1000);
            if($status==='approved'){
                $s=$pdo->prepare('SELECT id FROM community_members WHERE id=? AND is_banned=0 FOR UPDATE');$s->execute([$row['member_id']]);
                if(!$s->fetchColumn()){$pdo->rollBack();$sendContentJson(409,['message'=>'Member unavailable']);return true;}
                $s=$pdo->prepare('SELECT id FROM community_categories WHERE id=? AND is_active=1');$s->execute([$row['category_id']]);
                if(!$s->fetchColumn()){$pdo->rollBack();$sendContentJson(409,['message'=>'Category unavailable']);return true;}
                $s=$pdo->prepare('SELECT id FROM community_moderators WHERE member_id=? AND category_id=? AND is_active=1');$s->execute([$row['member_id'],$row['category_id']]);
                if(!$s->fetchColumn())$pdo->prepare('INSERT INTO community_moderators (member_id,category_id,is_active,assigned_by,created_at) VALUES (?,?,1,?,?)')->execute([$row['member_id'],$row['category_id'],$payload['adminId'],$now]);
                $pdo->prepare("UPDATE community_members SET role='moderator' WHERE id=? AND role<>'admin'")->execute([$row['member_id']]);
            }
            $pdo->prepare('UPDATE community_moderator_requests SET status=?,resolved_by=?,resolved_at=? WHERE id=?')->execute([$status,$payload['adminId'],$now,$id]);
        }
        $s=$pdo->prepare('SELECT * FROM community_moderator_requests WHERE id=?');$s->execute([$id]);$row=$s->fetch();$pdo->commit();$sendContentJson(200,$normalizeContentRow($row));return true;
    }
    if ($resource==='community/moderator-requests' && $method!=='GET') {
        $sendContentJson(405,['message'=>'Use request resolution endpoint']);return true;
    }
    if ($mediaAction) {
        if ($parts[2] === 'restore' && $method === 'POST') {
            $statement = $pdo->prepare('UPDATE `media` SET `deleted_at`=NULL WHERE `id`=? AND `deleted_at` IS NOT NULL');
        } elseif ($parts[2] === 'permanent' && $method === 'DELETE') {
            // Remove the library record only, preserving shared file references.
            $statement = $pdo->prepare('DELETE FROM `media` WHERE `id`=? AND `deleted_at` IS NOT NULL');
        } else { $sendContentJson(405, ['message'=>'Method not allowed']); return true; }
        $statement->execute([$id]);
        $sendContentJson($statement->rowCount() ? 200 : 404, ['success'=>$statement->rowCount()>0]); return true;
    }
    if ($mediaTrash && $method !== 'GET') { $sendContentJson(405, ['message'=>'Method not allowed']); return true; }

    if ($staffPermissionsAction && $method !== 'PATCH') {
        $sendContentJson(405, ['message' => 'Method not allowed']);
        return true;
    }

    // Support tickets have a nested conversation API rather than the simple
    // single-row CRUD shape used by other admin resources.
    if ($resource === 'support/tickets' && $id !== null) {
        if ($method === 'GET') {
            $statement = $pdo->prepare('SELECT * FROM `support_tickets` WHERE `id` = ? LIMIT 1');
            $statement->execute([$id]);
            $ticket = $statement->fetch();
            if (!$ticket) { $sendContentJson(404, ['message' => 'التذكرة غير موجودة']); return true; }
            $replyStatement = $pdo->prepare('SELECT * FROM `support_ticket_replies` WHERE `ticket_id` = ? ORDER BY `created_at`, `id`');
            $replyStatement->execute([$id]);
            $sendContentJson(200, [
                'ticket' => $normalizeContentRow($ticket),
                'replies' => array_map($normalizeContentRow, $replyStatement->fetchAll()),
            ]);
            return true;
        }
        if ($method === 'POST' && isset($parts[3]) && $parts[3] === 'reply') {
            $body = json_decode(file_get_contents('php://input') ?: '{}', true);
            $message = is_array($body) ? trim((string) ($body['message'] ?? '')) : '';
            if ($message === '') { $sendContentJson(400, ['message' => 'الرسالة مطلوبة']); return true; }
            $pdo->beginTransaction();
            $ticketCheck = $pdo->prepare('SELECT `id` FROM `support_tickets` WHERE `id` = ? FOR UPDATE');
            $ticketCheck->execute([$id]);
            if (!$ticketCheck->fetchColumn()) { $pdo->rollBack(); $sendContentJson(404, ['message' => 'التذكرة غير موجودة']); return true; }
            $now = (int) floor(microtime(true) * 1000);
            $replyStatement = $pdo->prepare('INSERT INTO `support_ticket_replies` (`ticket_id`, `sender_id`, `sender_type`, `message`, `created_at`) VALUES (?, ?, "admin", ?, ?)');
            $replyStatement->execute([$id, (int) ($payload['adminId'] ?? 0), $message, $now]);
            $replyId = (int) $pdo->lastInsertId();
            $pdo->prepare('UPDATE `support_tickets` SET `status` = "in_progress", `closed_at` = NULL, `last_admin_reply_at` = ?, `updated_at` = ? WHERE `id` = ?')->execute([$now, $now, $id]);
            $replyStatement = $pdo->prepare('SELECT * FROM `support_ticket_replies` WHERE `id` = ? LIMIT 1');
            $replyStatement->execute([$replyId]);
            $reply = $replyStatement->fetch();
            $pdo->commit();
            $sendContentJson(201, $normalizeContentRow($reply));
            return true;
        }
        if ($method === 'PUT' && isset($parts[3]) && $parts[3] === 'status') {
            $body = json_decode(file_get_contents('php://input') ?: '{}', true);
            $status = is_array($body) ? trim((string) ($body['status'] ?? '')) : '';
            if (!in_array($status, ['open', 'in_progress', 'pending', 'closed'], true)) { $sendContentJson(400, ['message' => 'حالة غير صحيحة']); return true; }
            $now = (int) floor(microtime(true) * 1000);
            $statement = $pdo->prepare('UPDATE `support_tickets` SET `status` = ?, `closed_at` = ?, `updated_at` = ? WHERE `id` = ?');
            $statement->execute([$status, $status === 'closed' ? $now : null, $now, $id]);
            if (!$statement->rowCount()) { $sendContentJson(404, ['message' => 'التذكرة غير موجودة']); return true; }
            $statement = $pdo->prepare('SELECT * FROM `support_tickets` WHERE `id` = ? LIMIT 1');
            $statement->execute([$id]);
            $sendContentJson(200, $normalizeContentRow($statement->fetch()));
            return true;
        }
    }

    if ($statusAction && $method === 'PATCH') {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true);
        $requestedStatus = is_array($body) ? trim((string) ($body['status'] ?? '')) : '';
        $status = $requestedStatus === 'trashed' ? 'trash' : $requestedStatus;
        if (!in_array($status, ['pending', 'published', 'draft', 'closed', 'trash'], true) || $id === null) {
            $sendContentJson(400, ['message' => 'حالة الوظيفة غير صالحة']); return true;
        }
        $updates = ['`status` = ?']; $parameters = [$status];
        $now = (int) floor(microtime(true) * 1000);
        if (isset($columns['updated_at'])) { $updates[] = '`updated_at` = ?'; $parameters[] = $now; }
        if (isset($columns['trashed_at'])) {
            $updates[] = '`trashed_at` = ?'; $parameters[] = $status === 'trash' ? $now : null;
        }
        $parameters[] = $id;
        $statement = $pdo->prepare('UPDATE `employer_jobs` SET ' . implode(', ', $updates) . ' WHERE `id` = ?');
        $statement->execute($parameters);
        if (!$statement->rowCount()) { $sendContentJson(404, ['message' => 'الوظيفة غير موجودة']); return true; }
        $statement = $pdo->prepare('SELECT * FROM `employer_jobs` WHERE `id` = ? LIMIT 1');
        $statement->execute([$id]);
        $sendContentJson(200, $normalizeContentRow($statement->fetch()));
        return true;
    }

    if ($method === 'GET') {
        if ($id !== null) {
            $statement = $pdo->prepare('SELECT * FROM `' . $table . '` WHERE `id` = ? LIMIT 1');
            $statement->execute([$id]); $row = $statement->fetch();
            $sendContentJson($row ? 200 : 404, $row ? $normalizeContentRow($row) : ['message' => 'Not found']);
        } else {
            $where = ''; $parameters = [];
            if (isset($columns['status'], $_GET['status']) && $_GET['status'] !== '' && $_GET['status'] !== 'all') {
                if (!is_string($_GET['status'])) { $sendContentJson(400, ['message'=>'Invalid status']); return true; }
                $statusFilter = $resource === 'employer-jobs' && $_GET['status'] === 'trashed' ? 'trash' : $_GET['status'];
                $where = ' WHERE `status` = ?'; $parameters[] = $statusFilter;
            }
            if ($resource === 'ads') {
                $where .= ($where === '' ? ' WHERE ' : ' AND ') . '`deleted_at` IS NULL';
            }
            if ($resource === 'media') {
                $where = ' WHERE `deleted_at` IS ' . ($mediaTrash ? 'NOT NULL' : 'NULL');
                if (!$mediaTrash && isset($_GET['category'])) {
                    if (!is_string($_GET['category']) || !in_array($_GET['category'], ['organizations','blog','general'], true)) { $sendContentJson(400, ['message'=>'Invalid media category']); return true; }
                    $where .= ' AND `category`=?'; $parameters[] = $_GET['category'];
                }
            }
            $statement = $pdo->prepare('SELECT * FROM `' . $table . '`' . $where . ' ORDER BY `id` DESC');
            $statement->execute($parameters);
            $rows = $statement->fetchAll();
            $sendContentJson(200, array_map($normalizeContentRow, $rows));
        }
        return true;
    }

    if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
        $body = json_decode(file_get_contents('php://input') ?: '{}', true);
        if (!is_array($body)) { $sendContentJson(400, ['message' => 'Invalid JSON']); return true; }
        if ($staffPermissionsAction) $body = array_intersect_key($body, ['role' => true, 'permissions' => true]);
        if ($resource === 'admins') {
            $password = $body['password'] ?? '';
            if (!is_string($password)) throw new InvalidArgumentException('كلمة المرور غير صالحة');
            if ($password !== '' || $method === 'POST') {
                if (preg_match('/^.{6,}$/us', $password) !== 1 || strlen($password) > 72 || str_contains($password, "\0")) {
                    throw new InvalidArgumentException('أدخل كلمة مرور من 6 أحرف على الأقل وبحد أقصى 72 بايت');
                }
                $body['password'] = password_hash($password, PASSWORD_BCRYPT);
            } else {
                unset($body['password']);
            }
        }
        $values = [];
        foreach ($body as $key => $value) {
            $column = $snake((string) $key);
            if ($key !== $column && $key !== $camel($column)) { $sendContentJson(400, ['message'=>'Invalid field name']); return true; }
            if ($column === 'id' || !isset($columns[$column])) continue;
            if ($column === 'deadline_date' || ($resource === 'announcements' && in_array($column, ['start_date', 'end_date'], true))) {
                $value = alwdaifDeadlineMillis($value);
            }
            if (is_bool($value)) $value = $value ? 1 : 0;
            if (is_array($value) || is_object($value)) $value = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $values[$column] = $value;
        }
        $now = (int) floor(microtime(true) * 1000);
        if (isset($columns['trashed_at'], $values['status']) && in_array($resource, ['jobs', 'blog', 'results', 'pages'], true)) {
            if ($values['status'] === 'trash') $values['trashed_at'] = $now;
            if (in_array($values['status'], ['draft', 'published'], true)) $values['trashed_at'] = null;
        }
        if ($resource === 'admins' && ($values['user_id'] ?? '') === '') {
            unset($values['user_id']);
            if ($method === 'POST') $values['user_id'] = 'admin_' . bin2hex(random_bytes(16));
        }
        if (isset($columns['updated_at'])) $values['updated_at'] = $now;
        if ($method === 'POST' && isset($columns['created_at']) && !isset($values['created_at'])) $values['created_at'] = $now;
        if (!$values) { $sendContentJson(400, ['message' => 'No valid fields']); return true; }

        if ($resource === 'announcements' && ($method === 'POST' || $id !== null)) $pdo->beginTransaction();

        if ($method === 'POST') {
            $names = array_keys($values);
            $sql = 'INSERT INTO `' . $table . '` (`' . implode('`, `', $names) . '`) VALUES (' . implode(', ', array_fill(0, count($names), '?')) . ')';
            $statement = $pdo->prepare($sql); $statement->execute(array_values($values));
            $id = (int) $pdo->lastInsertId();
        } else {
            if ($id === null) { $sendContentJson(400, ['message' => 'Missing id']); return true; }
            $assignments = implode(', ', array_map(static fn(string $name): string => '`' . $name . '` = ?', array_keys($values)));
            $statement = $pdo->prepare('UPDATE `' . $table . '` SET ' . $assignments . ' WHERE `id` = ?');
            $statement->execute([...array_values($values), $id]);
        }
        $statement = $pdo->prepare('SELECT * FROM `' . $table . '` WHERE `id` = ? LIMIT 1');
        $statement->execute([$id]); $row = $statement->fetch();
        if (!$row) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $sendContentJson(404, ['message' => 'Not found']);
            return true;
        }
        if ($resource === 'announcements') {
            if (in_array($row['status'], ['active', 'published'], true)
                && ($row['start_date'] === null || $row['start_date'] <= $now)
                && ($row['end_date'] === null || $row['end_date'] >= $now)) {
                $notify = $pdo->prepare("INSERT INTO `community_notifications` (`member_id`, `actor_id`, `type`, `post_id`, `message`, `link`, `is_read`, `created_at`)
                    SELECT m.`id`, 0, 'announcement', ?, ?, ?, 0, ? FROM `community_members` m WHERE m.`is_banned` = 0
                    AND NOT EXISTS (SELECT 1 FROM `community_notifications` n WHERE n.`member_id` = m.`id` AND n.`post_id` = ? AND n.`type` = 'announcement')");
                $notify->execute([$id, $row['title'], '/dashboard/announcements/' . $id, $now, $id]);
            }
            $pdo->commit();
        }
        $sendContentJson($method === 'POST' ? 201 : 200, $normalizeContentRow($row));
        return true;
    }

    if ($method === 'DELETE') {
        if ($id === null) { $sendContentJson(400, ['message' => 'Missing id']); return true; }
        if (isset($columns['trashed_at']) || isset($columns['deleted_at'])) {
            $softDeleteColumn = isset($columns['trashed_at']) ? 'trashed_at' : 'deleted_at';
            $assignments = ['`' . $softDeleteColumn . '` = ?'];
            $parameters = [(int) floor(microtime(true) * 1000)];
            if (isset($columns['status'])) { $assignments[] = "`status` = 'trash'"; }
            if (isset($columns['updated_at'])) { $assignments[] = '`updated_at` = ?'; $parameters[] = (int) floor(microtime(true) * 1000); }
            $parameters[] = $id;
            $statement = $pdo->prepare('UPDATE `' . $table . '` SET ' . implode(', ', $assignments) . ' WHERE `id` = ?');
            $statement->execute($parameters);
        } else {
            $statement = $pdo->prepare('DELETE FROM `' . $table . '` WHERE `id` = ?');
            $statement->execute([$id]);
        }
        $sendContentJson(200, ['success' => $statement->rowCount() > 0]);
        return true;
    }

    $sendContentJson(405, ['message' => 'Method not allowed']);
    return true;
} catch (InvalidArgumentException $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    $sendContentJson(400, ['message' => $error->getMessage()]);
    return true;
} catch (Throwable $error) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Cloudways admin content error: ' . $error->getMessage());
    $sendContentJson(500, ['message' => 'تعذر إكمال العملية']);
    return true;
}
