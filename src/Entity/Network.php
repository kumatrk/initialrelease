<?php

declare(strict_types=1);

namespace SimpleKuma\Entity;

use mysqli;

/**
 * Network Entity
 * Handles CRUD operations for affiliate networks
 */
class Network
{
    private mysqli $db;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    public function getAll(): array
    {
        $result = $this->db->query(
            "SELECT * FROM networks ORDER BY created_at DESC"
        );

        return $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
    }

    public function getById(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM networks WHERE id = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_assoc() ?: null;
    }

    public function create(array $data): int
    {
        if ($this->hasUrlSuffixColumn()) {
            $stmt = $this->db->prepare(
                "INSERT INTO networks (name, postback_template, notes, url_suffix, created_at)
                 VALUES (?, ?, ?, ?, NOW())"
            );

            $urlSuffix = \SimpleKuma\Tracking\OfferUrlSuffix::normalize($data['url_suffix'] ?? null);
            $stmt->bind_param('ssss', $data['name'], $data['postback_template'], $data['notes'], $urlSuffix);
        } else {
            $stmt = $this->db->prepare(
                "INSERT INTO networks (name, postback_template, notes, created_at)
                 VALUES (?, ?, ?, NOW())"
            );

            $stmt->bind_param('sss', $data['name'], $data['postback_template'], $data['notes']);
        }
        $stmt->execute();
        return $stmt->insert_id;
    }

    public function update(int $id, array $data): bool
    {
        if ($this->hasUrlSuffixColumn()) {
            $stmt = $this->db->prepare(
                "UPDATE networks
                SET name = ?, postback_template = ?, notes = ?, url_suffix = ?, updated_at = NOW()
                WHERE id = ?"
            );

            $urlSuffix = \SimpleKuma\Tracking\OfferUrlSuffix::normalize($data['url_suffix'] ?? null);
            $stmt->bind_param('ssssi', $data['name'], $data['postback_template'], $data['notes'], $urlSuffix, $id);
        } else {
            $stmt = $this->db->prepare(
                "UPDATE networks
                SET name = ?, postback_template = ?, notes = ?, updated_at = NOW()
                WHERE id = ?"
            );

            $stmt->bind_param('sssi', $data['name'], $data['postback_template'], $data['notes'], $id);
        }
        return $stmt->execute();
    }

    private function hasUrlSuffixColumn(): bool
    {
        static $cached = null;
        if ($cached !== null) {
            return $cached;
        }
        $result = $this->db->query("SHOW COLUMNS FROM networks LIKE 'url_suffix'");
        $cached = $result !== false && $result->num_rows > 0;
        return $cached;
    }

    public function delete(int $id): bool
    {
        $stmt = $this->db->prepare("DELETE FROM networks WHERE id = ?");
        $stmt->bind_param('i', $id);
        return $stmt->execute();
    }

    public function validate(array $data): array
    {
        $errors = [];

        if (empty($data['name'])) {
            $errors['name'] = 'Network name is required';
        } elseif (strlen((string)$data['name']) > 100) {
            $errors['name'] = 'Network name must be 100 characters or less';
        }

        if (!empty($data['url_suffix']) && strlen((string)$data['url_suffix']) > 2048) {
            $errors['url_suffix'] = 'URL suffix must be 2048 characters or less';
        }

        return $errors;
    }
}


