<?php

declare(strict_types=1);

namespace Cms\Api;

use Cms\Database\Connection;
use Cms\Media\MediaService;
use Cms\Media\MediaValue;
use InvalidArgumentException;

/**
 * Serializes entry rows (incl. media expansion) for REST responses.
 * Single entries retain the injected M2M loader. List callers supply a batch loader.
 */
final class EntrySerializer
{
    /** @var (callable(string, string, int): list<int>)|null */
    private $loadManyToManyIds;

    /**
     * @param (callable(string, string, int): list<int>)|null $loadManyToManyIds
     */
    public function __construct(
        private readonly Connection $db,
        private readonly string $appUrl = 'http://localhost',
        ?callable $loadManyToManyIds = null,
    ) {
        $this->loadManyToManyIds = $loadManyToManyIds;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array<string, mixed>> $fieldMap
     * @return array<string, mixed>
     */
    public function serialize(array $row, array $fieldMap, string $slug = ''): array
    {
        return $this->serializePage([$row], $fieldMap, $slug)[0];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, array<string, mixed>> $fieldMap
     * @return list<array<string, mixed>>
     */
    public function serializePage(array $rows, array $fieldMap, string $slug, ?ManyToManySync $relations = null): array
    {
        $items = array_map($this->metadata(...), $rows);

        return $this->fillFields($items, $rows, $this->visibleFields($fieldMap, true), $slug, $relations);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function metadata(array $row): array
    {
        $out = [
            'id' => (int) $row['id'],
            'createdAt' => $row['created_at'] ?? null,
            'updatedAt' => $row['updated_at'] ?? null,
            'createdById' => isset($row['created_by']) ? (int) $row['created_by'] : null,
            'updatedById' => isset($row['updated_by']) ? (int) $row['updated_by'] : null,
        ];
        if (\array_key_exists('locale', $row)) {
            $out['locale'] = $row['locale'];
        }
        if (\array_key_exists('translation_group_id', $row)) {
            $out['translationGroupId'] = $row['translation_group_id'];
        }
        if (\array_key_exists('status', $row)) {
            $out['status'] = $row['status'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array<string, mixed>> $fieldMap
     * @param array<string, mixed> $api
     * @return array<string, mixed>
     */
    public function serializeCustom(array $row, array $fieldMap, array $api): array
    {
        return $this->serializeRelated($row, $fieldMap, $api['fields']);
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, array<string, mixed>> $fieldMap
     * @param list<string>|null $fields
     * @return array<string, mixed>
     */
    public function serializeRelated(array $row, array $fieldMap, ?array $fields): array
    {
        return $this->serializeProjection([$row], $fieldMap, $fields)[0];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array<string, array<string, mixed>> $fieldMap
     * @param list<string>|null $fields
     * @return list<array<string, mixed>>
     */
    public function serializeProjection(array $rows, array $fieldMap, ?array $fields): array
    {
        $items = [];
        foreach ($rows as $row) {
            $item = ['id' => (int) $row['id']];
            if ($fields === null) {
                $item['createdAt'] = $row['created_at'] ?? null;
                $item['updatedAt'] = $row['updated_at'] ?? null;
            }
            $items[] = $item;
        }
        $selected = [];
        if ($fields === null) {
            $selected = $this->visibleFields($fieldMap, false);
        } else {
            foreach ($fields as $name) {
                if (isset($fieldMap[$name])) {
                    $selected[$name] = $fieldMap[$name];
                }
            }
        }

        return $this->fillFields($items, $rows, $selected);
    }

    /**
     * @param array<string, array<string, mixed>> $fieldMap
     * @return array<string, array<string, mixed>>
     */
    private function visibleFields(array $fieldMap, bool $includeManyToMany): array
    {
        return array_filter($fieldMap, static function (array $meta) use ($includeManyToMany): bool {
            if (!($meta['spec']['readable'] ?? true) || ($meta['spec']['hidden'] ?? false)) {
                return false;
            }
            if (($meta['type'] ?? '') !== 'relation') {
                return true;
            }
            $cardinality = $meta['spec']['config']['cardinality'] ?? 'manyToOne';

            return $cardinality !== 'oneToMany' && ($includeManyToMany || $cardinality !== 'manyToMany');
        });
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $rows
     * @param array<string, array<string, mixed>> $fields
     * @return list<array<string, mixed>>
     */
    private function fillFields(
        array $items,
        array $rows,
        array $fields,
        ?string $slug = null,
        ?ManyToManySync $relations = null,
    ): array {
        $leftIds = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $mediaIds = [];
        $mediaFields = [];
        foreach ($fields as $name => $meta) {
            $type = $meta['type'] ?? '';
            $config = $meta['spec']['config'] ?? [];
            if ($slug !== null && $type === 'relation' && ($config['cardinality'] ?? '') === 'manyToMany') {
                $loader = $this->loadManyToManyIds;
                $ids = $relations?->loadIdsByLeftId($slug, $name, $leftIds);
                foreach ($rows as $i => $row) {
                    $id = (int) $row['id'];
                    $items[$i][$name] = $ids === null && $slug !== '' && $loader !== null
                        ? $loader($slug, $name, $id)
                        : ($ids[$id] ?? []);
                }
                continue;
            }
            $media = $type === 'image' || $type === 'file';
            if ($media) {
                $mediaFields[] = $name;
            }
            foreach ($rows as $i => $row) {
                $value = $row[$name] ?? null;
                if ($type === 'relation' && $value !== null) {
                    $value = (int) $value;
                } elseif ($media && $value !== null && $value !== '') {
                    try {
                        $value = MediaValue::normalize($value, (bool) ($config['multiple'] ?? false));
                    } catch (InvalidArgumentException) {
                        // Legacy malformed media (e.g. BIGINT 0) is exposed as null.
                        $value = null;
                    }
                    foreach (MediaValue::collectIds($value) as $id) {
                        $mediaIds[$id] = true;
                    }
                }
                $items[$i][$name] = $value;
            }
        }

        // This map is complete for the page. Missing IDs use fallback URLs without another query.
        $mediaCache = $this->loadMediaRows(array_keys($mediaIds));
        foreach ($mediaFields as $name) {
            foreach ($rows as $i => $_) {
                if (\is_array($items[$i][$name])) {
                    $items[$i][$name] = $this->expandMedia($items[$i][$name], $mediaCache);
                }
            }
        }

        return $items;
    }

    /**
     * @param array<mixed> $normalized
     * @param array<int, array<string, mixed>> $mediaCache
     * @return array<mixed>
     */
    private function expandMedia(array $normalized, array $mediaCache): array
    {
        $expandItem = function (array $item) use ($mediaCache): array {
            $variants = [];
            foreach ($item['variants'] as $key => $vid) {
                $vid = (int) $vid;
                $variants[$key] = $mediaCache[$vid] ?? array_merge(
                    ['id' => $vid],
                    MediaService::publicUrls($this->appUrl, $vid),
                );
            }

            $mediaId = (int) $item['id'];

            return [
                'id' => $mediaId,
                'sourceId' => $item['sourceId'] === null ? null : (int) $item['sourceId'],
                'rotation' => (int) $item['rotation'],
                'edit' => $item['edit'],
                'positions' => $item['positions'],
                'overrides' => $item['overrides'],
                'variants' => $variants,
                'media' => $mediaCache[$mediaId] ?? array_merge(
                    ['id' => $mediaId],
                    MediaService::publicUrls($this->appUrl, $mediaId),
                ),
            ];
        };

        if (array_is_list($normalized)) {
            /** @var list<array{id: int, sourceId: int|null, rotation: int, edit: array<string, mixed>|null, positions: array<string, string>, overrides: array<string, array<string, mixed>>, variants: array<string, int>}> $list */
            $list = $normalized;
            $out = [];
            foreach ($list as $item) {
                $out[] = $expandItem($item);
            }

            return $out;
        }

        return $expandItem($normalized);
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function loadMediaRows(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $placeholders = [];
        $params = [];
        foreach ($ids as $i => $id) {
            $key = 'm' . $i;
            $placeholders[] = ':' . $key;
            $params[$key] = $id;
        }
        $rows = $this->db->select(
            'SELECT id, original_name, mime, size, width, height, created_at FROM cms_media WHERE id IN ('
            . implode(', ', $placeholders) . ')',
            $params,
        );
        $out = [];
        foreach ($rows as $row) {
            $id = (int) $row['id'];
            $originalName = \is_string($row['original_name'] ?? null) ? (string) $row['original_name'] : null;
            $mime = \is_string($row['mime'] ?? null) ? (string) $row['mime'] : null;
            $urls = MediaService::publicUrls($this->appUrl, $id, $originalName, $mime);
            $out[$id] = [
                'id' => $id,
                'originalName' => $row['original_name'],
                'mime' => $row['mime'],
                'size' => (int) $row['size'],
                'width' => $row['width'] === null ? null : (int) $row['width'],
                'height' => $row['height'] === null ? null : (int) $row['height'],
                'url' => $urls['url'],
                'fullUrl' => $urls['fullUrl'],
                'createdAt' => $row['created_at'],
            ];
        }

        return $out;
    }
}
