<?php
declare(strict_types=1);

/**
 * Kopiowanie całego projektu z wybraną zawartością (detale, operacje). Wolumeny nie są kopiowane.
 * Kopia zawsze powstaje ze statusem RFQ.
 */

function project_copy_quote_ident(string $name): string
{
    return '"' . str_replace('"', '""', $name) . '"';
}

function project_copy_insert_row(PDO $pdo, string $table, array $row): int
{
    $cols = array_keys($row);
    $quoted = array_map('project_copy_quote_ident', $cols);
    $pdo->prepare(
        'INSERT INTO ' . project_copy_quote_ident($table)
        . ' (' . implode(', ', $quoted) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')'
    )->execute(array_values($row));
    return (int) $pdo->lastInsertId();
}

function project_copy_flag(array $include, string $key, bool $default): bool
{
    if (!array_key_exists($key, $include)) {
        return $default;
    }
    return filter_var($include[$key], FILTER_VALIDATE_BOOLEAN);
}

/** null = brak filtra (kopiuj wszystko). Tablica (także pusta) = tylko podane id. */
function project_copy_id_filter(array $body, string $key): ?array
{
    if (!array_key_exists($key, $body) || !is_array($body[$key])) {
        return null;
    }
    $ids = [];
    foreach ($body[$key] as $value) {
        if (is_numeric($value) && (int) $value > 0) {
            $ids[(int) $value] = true;
        }
    }
    return $ids;
}

function project_copy_run(PDO $pdo, int $sourceId): void
{
    $auth = require_permission($pdo, 'projects.copy');
    $author = user_login_label($auth['user']);
    $body = request_json();

    $stmt = $pdo->prepare('SELECT * FROM projects WHERE id = ?');
    $stmt->execute([$sourceId]);
    $source = $stmt->fetch();
    if (!$source) {
        json_response(404, ['error' => 'Not found']);
    }

    $include = is_array($body['include'] ?? null) ? $body['include'] : [];
    $withParts = project_copy_flag($include, 'parts', true);
    $withOperations = $withParts && project_copy_flag($include, 'operations', true);

    $name = trim((string) ($body['name'] ?? ''));
    if ($name === '') {
        $name = 'copy ' . (string) $source['name'];
    }
    $client = strtoupper(trim((string) ($body['client'] ?? '')));
    if ($client === '') {
        $client = (string) $source['client'];
    }

    $sop = format_sop_eop($source['sop'] ?? '');
    $eop = format_sop_eop($source['eop'] ?? '');
    if (array_key_exists('sop', $body) && trim((string) $body['sop']) !== '') {
        $sop = format_sop_eop($body['sop']);
        if ($sop === '') {
            json_response(400, ['error' => 'Nieprawidłowy format SOP (MM.RRRR).']);
        }
    }
    if (array_key_exists('eop', $body) && trim((string) $body['eop']) !== '') {
        $eop = format_sop_eop($body['eop']);
        if ($eop === '') {
            json_response(400, ['error' => 'Nieprawidłowy format EOP (MM.RRRR).']);
        }
    }

    $counts = ['parts' => 0, 'operations' => 0];
    $newId = 0;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('INSERT INTO projects (client, name, sop, eop, status) VALUES (?, ?, ?, ?, ?)')
            ->execute([$client, $name, $sop, $eop, 'RFQ']);
        $newId = (int) $pdo->lastInsertId();

        $partFilter = $withParts ? project_copy_id_filter($body, 'part_ids') : [];
        $opFilter = $withOperations ? project_copy_id_filter($body, 'operation_ids') : [];
        if ($withOperations && $partFilter !== null) {
            $requiredOps = $pdo->prepare('SELECT id, part_id FROM operations WHERE project_id = ?');
            $requiredOps->execute([$sourceId]);
            $requiredMembers = $pdo->prepare(
                'SELECT osm.part_id FROM operation_set_members osm
                 JOIN operations o ON o.id = osm.operation_id
                 WHERE o.project_id = ? AND osm.operation_id = ?'
            );
            foreach ($requiredOps->fetchAll() as $requiredOp) {
                $requiredOpId = (int) $requiredOp['id'];
                if ($opFilter !== null && !isset($opFilter[$requiredOpId])) {
                    continue;
                }
                $partFilter[(int) $requiredOp['part_id']] = true;
                $requiredMembers->execute([$sourceId, $requiredOpId]);
                foreach ($requiredMembers->fetchAll() as $requiredMember) {
                    $partFilter[(int) $requiredMember['part_id']] = true;
                }
            }
        }

        $partMap = [];
        if ($withParts) {
            $partStmt = $pdo->prepare('SELECT * FROM parts WHERE project_id = ? ORDER BY id');
            $partStmt->execute([$sourceId]);
            foreach ($partStmt->fetchAll() as $part) {
                $oldPartId = (int) $part['id'];
                if ($partFilter !== null && !isset($partFilter[$oldPartId])) {
                    continue;
                }
                unset($part['id']);
                $part['project_id'] = $newId;
                foreach (
                    [
                        'volume_mode' => 'project',
                        'volume_share_percent' => null,
                        'default_volume_value' => null,
                        'default_volume_unit' => null,
                        'contract_volume_mode' => 'project',
                        'contract_volume_share_percent' => null,
                        'contract_default_volume_value' => null,
                        'contract_default_volume_unit' => null,
                    ] as $column => $value
                ) {
                    if (array_key_exists($column, $part)) {
                        $part[$column] = $value;
                    }
                }
                $newPartId = project_copy_insert_row($pdo, 'parts', $part);
                $partMap[$oldPartId] = $newPartId;
                $counts['parts']++;
            }
        }

        if ($withOperations) {
            $opStmt = $pdo->prepare('SELECT * FROM operations WHERE project_id = ? ORDER BY id');
            $opStmt->execute([$sourceId]);
            $operationMap = [];
            $splitPairs = [];
            foreach ($opStmt->fetchAll() as $operation) {
                $oldOperationId = (int) $operation['id'];
                $oldPartId = (int) $operation['part_id'];
                if ($opFilter !== null && !isset($opFilter[$oldOperationId])) {
                    continue;
                }
                if (!isset($partMap[$oldPartId])) {
                    continue;
                }
                $oldSplit = $operation['split_from_operation_id'] ?? null;
                unset($operation['id']);
                $operation['project_id'] = $newId;
                $operation['part_id'] = $partMap[$oldPartId];
                if (array_key_exists('split_from_operation_id', $operation)) {
                    $operation['split_from_operation_id'] = null;
                }
                if (array_key_exists('volume_value', $operation)) {
                    $operation['volume_value'] = 0;
                }
                if (array_key_exists('volume_unit', $operation)) {
                    $operation['volume_unit'] = 'annual';
                }
                $newOperationId = project_copy_insert_row($pdo, 'operations', $operation);
                $operationMap[$oldOperationId] = $newOperationId;
                $counts['operations']++;
                if ($oldSplit !== null && (int) $oldSplit > 0) {
                    $splitPairs[$newOperationId] = (int) $oldSplit;
                }

                $pdo->prepare(
                    'INSERT OR IGNORE INTO operation_tools (operation_id, tool_id) SELECT ?, tool_id FROM operation_tools WHERE operation_id = ?'
                )->execute([$newOperationId, $oldOperationId]);

                $memberStmt = $pdo->prepare('SELECT * FROM operation_set_members WHERE operation_id = ?');
                $memberStmt->execute([$oldOperationId]);
                foreach ($memberStmt->fetchAll() as $member) {
                    $memberPartId = (int) $member['part_id'];
                    if (!isset($partMap[$memberPartId])) {
                        continue;
                    }
                    $member['operation_id'] = $newOperationId;
                    $member['part_id'] = $partMap[$memberPartId];
                    project_copy_insert_row($pdo, 'operation_set_members', $member);
                }
            }
            $updateSplit = $pdo->prepare('UPDATE operations SET split_from_operation_id = ? WHERE id = ?');
            foreach ($splitPairs as $newOperationId => $oldSplit) {
                if (isset($operationMap[$oldSplit])) {
                    $updateSplit->execute([$operationMap[$oldSplit], $newOperationId]);
                }
            }
        }

        write_note(
            $pdo,
            $newId,
            'Automatyczna zmiana: utworzono kopię projektu "' . (string) $source['client'] . ' · ' . (string) $source['name']
                . '" (#' . $sourceId . '); skopiowano detali: ' . $counts['parts'] . ', operacji: ' . $counts['operations'] . '.',
            $author
        );
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        json_response(500, ['error' => 'Nie udało się skopiować projektu.']);
    }

    json_response(201, project_detail($pdo, $newId) ?? ['id' => $newId]);
}

function project_copy_handle(string $method, string $path): bool
{
    if ($method !== 'POST' || preg_match('#^/projects/(\d+)/copy$#', $path, $match) !== 1) {
        return false;
    }
    $pdo = open_database();
    bootstrap_admin($pdo);
    project_copy_run($pdo, (int) $match[1]);
    return true;
}
