<?php

declare(strict_types=1);

namespace SimpleKuma\Honeycomb;

use mysqli;
use SimpleKuma\Database\SchemaProbe;

/**
 * Persistence for honeycomb_addon_jobs.
 */
final class AddonJobStore
{
    public function __construct(private mysqli $db)
    {
    }

    public function tableReady(): bool
    {
        return SchemaProbe::tableExists($this->db, 'honeycomb_addon_jobs');
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function enqueue(string $addonSlug, string $jobType, array $payload = []): ?int
    {
        if (!$this->tableReady()) {
            return null;
        }
        $slug = substr(trim($addonSlug), 0, 64);
        $type = substr(trim($jobType), 0, 64);
        if ($slug === '' || $type === '') {
            return null;
        }
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = '{}';
        }
        $stmt = $this->db->prepare(
            'INSERT INTO honeycomb_addon_jobs (addon_slug, job_type, status, progress_pct, progress_message, payload_json)
             VALUES (?, ?, \'pending\', 0, ?, ?)'
        );
        if ($stmt === false) {
            return null;
        }
        $msg = 'Queued';
        $stmt->bind_param('ssss', $slug, $type, $msg, $json);
        if (!$stmt->execute()) {
            $stmt->close();
            return null;
        }
        $id = (int) $stmt->insert_id;
        $stmt->close();

        return $id > 0 ? $id : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(int $id): ?array
    {
        if (!$this->tableReady() || $id < 1) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT id, addon_slug, job_type, status, progress_pct, progress_message,
                    payload_json, result_json, created_at, updated_at, started_at, finished_at
             FROM honeycomb_addon_jobs WHERE id = ? LIMIT 1'
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();
        if (!is_array($row)) {
            return null;
        }

        return $this->normalize($row);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRecent(string $addonSlug, int $limit = 20): array
    {
        if (!$this->tableReady()) {
            return [];
        }
        $limit = max(1, min(100, $limit));
        $slug = substr(trim($addonSlug), 0, 64);
        $stmt = $this->db->prepare(
            'SELECT id, addon_slug, job_type, status, progress_pct, progress_message,
                    payload_json, result_json, created_at, updated_at, started_at, finished_at
             FROM honeycomb_addon_jobs
             WHERE addon_slug = ?
             ORDER BY id DESC
             LIMIT ' . $limit
        );
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('s', $slug);
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        if ($res) {
            while ($row = $res->fetch_assoc()) {
                if (is_array($row)) {
                    $out[] = $this->normalize($row);
                }
            }
        }
        $stmt->close();

        return $out;
    }

    /**
     * Claim next pending/running job for a tick (any slug, or filtered).
     *
     * @return array<string, mixed>|null
     */
    public function claimNext(?string $addonSlug = null): ?array
    {
        if (!$this->tableReady()) {
            return null;
        }
        if ($addonSlug !== null && $addonSlug !== '') {
            $slug = substr(trim($addonSlug), 0, 64);
            $stmt = $this->db->prepare(
                "SELECT id FROM honeycomb_addon_jobs
                 WHERE addon_slug = ? AND status IN ('pending','running')
                 ORDER BY FIELD(status,'running','pending'), id ASC
                 LIMIT 1"
            );
            if ($stmt === false) {
                return null;
            }
            $stmt->bind_param('s', $slug);
        } else {
            $stmt = $this->db->prepare(
                "SELECT id FROM honeycomb_addon_jobs
                 WHERE status IN ('pending','running')
                 ORDER BY FIELD(status,'running','pending'), id ASC
                 LIMIT 1"
            );
            if ($stmt === false) {
                return null;
            }
        }
        $stmt->execute();
        $res = $stmt->get_result();
        $row = $res ? $res->fetch_assoc() : null;
        $stmt->close();
        if (!is_array($row) || empty($row['id'])) {
            return null;
        }
        $id = (int) $row['id'];
        $this->db->query(
            "UPDATE honeycomb_addon_jobs
             SET status = 'running',
                 started_at = COALESCE(started_at, UTC_TIMESTAMP()),
                 updated_at = UTC_TIMESTAMP()
             WHERE id = {$id} AND status IN ('pending','running')"
        );

        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $result
     */
    public function updateProgress(
        int $id,
        string $status,
        int $progressPct,
        ?string $message = null,
        ?array $result = null
    ): bool {
        if (!$this->tableReady() || $id < 1) {
            return false;
        }
        $progressPct = max(0, min(100, $progressPct));
        $status = strtolower(trim($status));
        if (!in_array($status, ['pending', 'running', 'completed', 'failed', 'cancelled'], true)) {
            return false;
        }
        $resultJson = null;
        if ($result !== null) {
            $encoded = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $resultJson = $encoded === false ? '{}' : $encoded;
        }
        $finished = in_array($status, ['completed', 'failed', 'cancelled'], true);
        if ($resultJson !== null && $finished) {
            $stmt = $this->db->prepare(
                'UPDATE honeycomb_addon_jobs
                 SET status = ?, progress_pct = ?, progress_message = ?, result_json = ?,
                     finished_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            );
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('sissi', $status, $progressPct, $message, $resultJson, $id);
        } elseif ($resultJson !== null) {
            $stmt = $this->db->prepare(
                'UPDATE honeycomb_addon_jobs
                 SET status = ?, progress_pct = ?, progress_message = ?, result_json = ?,
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            );
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('sissi', $status, $progressPct, $message, $resultJson, $id);
        } elseif ($finished) {
            $stmt = $this->db->prepare(
                'UPDATE honeycomb_addon_jobs
                 SET status = ?, progress_pct = ?, progress_message = ?,
                     finished_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            );
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('sisi', $status, $progressPct, $message, $id);
        } else {
            $stmt = $this->db->prepare(
                'UPDATE honeycomb_addon_jobs
                 SET status = ?, progress_pct = ?, progress_message = ?,
                     updated_at = UTC_TIMESTAMP()
                 WHERE id = ?'
            );
            if ($stmt === false) {
                return false;
            }
            $stmt->bind_param('sisi', $status, $progressPct, $message, $id);
        }
        $ok = $stmt->execute();
        $stmt->close();

        return (bool) $ok;
    }

    public function cancel(int $id, string $addonSlug): bool
    {
        $job = $this->get($id);
        if ($job === null || ($job['addon_slug'] ?? '') !== $addonSlug) {
            return false;
        }
        if (in_array((string) ($job['status'] ?? ''), ['completed', 'failed', 'cancelled'], true)) {
            return true;
        }

        return $this->updateProgress($id, 'cancelled', (int) ($job['progress_pct'] ?? 0), 'Cancelled by operator');
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalize(array $row): array
    {
        $payload = [];
        if (!empty($row['payload_json']) && is_string($row['payload_json'])) {
            $decoded = json_decode($row['payload_json'], true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }
        $result = [];
        if (!empty($row['result_json']) && is_string($row['result_json'])) {
            $decoded = json_decode($row['result_json'], true);
            if (is_array($decoded)) {
                $result = $decoded;
            }
        }

        return [
            'id' => (int) ($row['id'] ?? 0),
            'addon_slug' => (string) ($row['addon_slug'] ?? ''),
            'job_type' => (string) ($row['job_type'] ?? ''),
            'status' => (string) ($row['status'] ?? ''),
            'progress_pct' => (int) ($row['progress_pct'] ?? 0),
            'progress_message' => isset($row['progress_message']) ? (string) $row['progress_message'] : null,
            'payload' => $payload,
            'result' => $result,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'started_at' => $row['started_at'] ?? null,
            'finished_at' => $row['finished_at'] ?? null,
        ];
    }
}
