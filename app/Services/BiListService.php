<?php

namespace App\Services;

use App\Exceptions\BiApiException;

final class BiListService
{
    public function browse(int $organisationId): array
    {
        $result = app(BiApiClient::class)->request($organisationId, 'lists', 'GET', query: ['status' => 'approved', 'limit' => 100]);
        $rows = $result['data'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new BiApiException('list_response_invalid');
        }

        return array_values(array_filter(array_map(function ($row) {
            if (! is_array($row) || ! is_string($row['id'] ?? null) || ! is_string($row['name'] ?? null) || ($row['approved'] ?? false) !== true) {
                return null;
            }

            return ['id' => substr($row['id'], 0, 191), 'name' => substr($row['name'], 0, 191), 'description' => substr((string) ($row['description'] ?? ''), 0, 500), 'count' => max(0, (int) ($row['count'] ?? 0))];
        }, $rows)));
    }

    public function snapshotPage(int $organisationId, string $listId, ?string $cursor): array
    {
        $result = app(BiApiClient::class)->request($organisationId, 'list_snapshot', 'GET', query: ['cursor' => $cursor, 'limit' => 200], path: ['list' => $listId]);
        $rows = $result['data'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new BiApiException('snapshot_response_invalid');
        }
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['contact_id'] ?? null) || ! is_string($row['email'] ?? null) || ! filter_var($row['email'], FILTER_VALIDATE_EMAIL)) {
                throw new BiApiException('snapshot_row_invalid');
            }
        }
        $next = $result['next_cursor'] ?? null;
        if ($next !== null && (! is_string($next) || strlen($next) > 2000)) {
            throw new BiApiException('snapshot_cursor_invalid');
        }

        return ['data' => $rows, 'next_cursor' => $next];
    }
}
