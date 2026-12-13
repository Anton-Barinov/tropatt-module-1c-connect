<?php
declare(strict_types=1);

namespace Module\Crm\OneCConnect\Repository;

use PDO;

final class PreferencesRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /** @return array{tasks:bool,comments:bool,projects:bool,revision:int} */
    public function get(int $organizationId, int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT tasks, comments, projects, revision FROM mod_crm_one_c_connect_channel_preferences
            WHERE organization_id = :org AND user_id = :user LIMIT 1');
        $stmt->execute(['org' => $organizationId, 'user' => $userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return ['tasks' => true, 'comments' => true, 'projects' => true, 'revision' => 0];
        }
        return [
            'tasks' => (bool)$row['tasks'],
            'comments' => (bool)$row['comments'],
            'projects' => (bool)$row['projects'],
            'revision' => (int)$row['revision'],
        ];
    }

    public function save(int $organizationId, int $userId, array $rows, int $expectedRevision): bool
    {
        $current = $this->get($organizationId, $userId);
        if ($current['revision'] !== $expectedRevision) {
            return false;
        }
        $now = gmdate('Y-m-d H:i:s');
        $values = ['tasks' => $current['tasks'], 'comments' => $current['comments'], 'projects' => $current['projects']];
        foreach ($rows as $row) {
            $category = (string)($row['category'] ?? '');
            if (!array_key_exists($category, $values) || !array_key_exists('enabled', $row)) {
                continue;
            }
            if (!is_bool($row['enabled'])) {
                return false;
            }
            $values[$category] = $row['enabled'];
        }
        if ($expectedRevision === 0) {
            try {
                $stmt = $this->pdo->prepare('INSERT INTO mod_crm_one_c_connect_channel_preferences
                    (organization_id, user_id, tasks, comments, projects, revision, created_at, updated_at)
                    VALUES (:org, :user, :tasks, :comments, :projects, 1, :created, :updated)');
                $stmt->execute([
                    'org' => $organizationId,
                    'user' => $userId,
                    'tasks' => $values['tasks'] ? 1 : 0,
                    'comments' => $values['comments'] ? 1 : 0,
                    'projects' => $values['projects'] ? 1 : 0,
                    'created' => $now,
                    'updated' => $now,
                ]);
                return true;
            } catch (\PDOException $e) {
                if ((string)$e->getCode() !== '23000') {
                    throw $e;
                }
                return false;
            }
        }
        $stmt = $this->pdo->prepare('UPDATE mod_crm_one_c_connect_channel_preferences
            SET tasks = :tasks, comments = :comments, projects = :projects, revision = revision + 1, updated_at = :now
            WHERE organization_id = :org AND user_id = :user AND revision = :rev');
        $stmt->execute([
            'tasks' => $values['tasks'] ? 1 : 0,
            'comments' => $values['comments'] ? 1 : 0,
            'projects' => $values['projects'] ? 1 : 0,
            'now' => $now,
            'org' => $organizationId,
            'user' => $userId,
            'rev' => $expectedRevision,
        ]);
        return $stmt->rowCount() > 0;
    }
}
