<?php

declare(strict_types=1);

namespace Cms\Core;

use Cms\Database\Connection;

final class Settings
{
    /** @var array<string, mixed> */
    private array $projection = [];

    public function __construct(private readonly Connection $db)
    {
    }

    /** @param list<string> $keys */
    public function preload(array $keys): void
    {
        $this->projection = [];
        if ($keys === []) {
            return;
        }

        $placeholders = implode(', ', array_fill(0, \count($keys), '?'));
        $rows = $this->db->select(
            'SELECT `key`, value_json FROM cms_settings WHERE `key` IN (' . $placeholders . ')',
            $keys,
        );
        $this->projection = array_fill_keys($keys, null);
        foreach ($rows as $row) {
            $this->projection[(string) $row['key']] = json_decode((string) $row['value_json'], true);
        }
    }

    public function int(string $key, int $default): int
    {
        $value = $this->get($key);

        return \is_int($value) ? $value : $default;
    }

    public function string(string $key, string $default): string
    {
        $value = $this->get($key);

        return \is_string($value) ? $value : $default;
    }

    public function get(string $key): mixed
    {
        if (\array_key_exists($key, $this->projection)) {
            return $this->projection[$key];
        }

        $row = $this->db->selectOne(
            'SELECT value_json FROM cms_settings WHERE `key` = :key',
            ['key' => $key],
        );
        if ($row === null) {
            return null;
        }

        return json_decode((string) $row['value_json'], true);
    }

    public function set(string $key, mixed $value): void
    {
        $now = date('Y-m-d H:i:s');
        $encoded = json_encode($value, JSON_UNESCAPED_SLASHES);
        $existing = $this->db->selectOne(
            'SELECT `key` FROM cms_settings WHERE `key` = :key',
            ['key' => $key],
        );
        if ($existing === null) {
            $this->db->execute(
                'INSERT INTO cms_settings (`key`, value_json, updated_at) VALUES (?, ?, ?)',
                [$key, $encoded, $now],
            );
        } else {
            $this->db->execute(
                'UPDATE cms_settings SET value_json = ?, updated_at = ? WHERE `key` = ?',
                [$encoded, $now, $key],
            );
        }

        if (\array_key_exists($key, $this->projection)) {
            $this->projection[$key] = json_decode((string) $encoded, true);
        }
    }
}
