<?php

declare(strict_types=1);

/** Public queries must never expose unpublished content, even by known ID. */
function alwdaifPublicBlogPost(PDO $pdo, int $id): array|false
{
    $statement = $pdo->prepare("SELECT * FROM `blog_posts` WHERE `id` = ? AND `trashed_at` IS NULL AND `status` = 'published' LIMIT 1");
    $statement->execute([$id]);
    return $statement->fetch(PDO::FETCH_ASSOC);
}

function alwdaifPublicEmployerJobs(PDO $pdo): array
{
    return $pdo->query("SELECT * FROM `employer_jobs` WHERE `status` = 'published' AND `trashed_at` IS NULL ORDER BY `created_at` DESC, `id` DESC")->fetchAll(PDO::FETCH_ASSOC);
}

function alwdaifAttachJobOrganizations(PDO $pdo, array $jobs): array
{
    $ids = array_values(array_unique(array_filter(array_column($jobs, 'organization_id'))));
    if (!$ids) return $jobs;

    $placeholders = implode(', ', array_fill(0, count($ids), '?'));
    $statement = $pdo->prepare("SELECT o.`id`, o.`name`, o.`logo`, o.`type`, o.`website`, o.`description`,
        (SELECT COUNT(*) FROM `organization_follows` f WHERE f.`organization_id` = o.`id`) AS `followerCount`
        FROM `organizations` o WHERE o.`id` IN ($placeholders)");
    $statement->execute($ids);
    $organizations = array_column($statement->fetchAll(PDO::FETCH_ASSOC), null, 'id');
    foreach ($jobs as &$job) {
        $job['organization'] = $organizations[$job['organization_id'] ?? 0] ?? null;
    }
    return $jobs;
}

function alwdaifVisibleAnnouncements(PDO $pdo, bool $isMember, ?int $id = null): array
{
    $now = (int) floor(microtime(true) * 1000);
    $sql = "SELECT * FROM `announcements` WHERE `status` IN ('active', 'published') AND (`start_date` IS NULL OR `start_date` <= ?) AND (`end_date` IS NULL OR `end_date` >= ?)";
    $parameters = [$now, $now];
    if (!$isMember) $sql .= " AND `target_audience` = 'all'";
    if ($id !== null) {
        $sql .= ' AND `id` = ?';
        $parameters[] = $id;
    }
    $statement = $pdo->prepare($sql . ' ORDER BY `created_at` DESC, `id` DESC');
    $statement->execute($parameters);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}
