<?php

/**
 * Every change the API makes goes through here, and is written to the log
 * table in the same transaction: who, when, which table and row, and the old
 * and new values. Rows that the database removes along with another one
 * (ON DELETE CASCADE / SET NULL) are logged too. Passwords and other hashed
 * fields are never copied into the log.
 */
class Journal
{
    private const HIDDEN = '***';

    private Connect $db;
    private string $table;
    /** Lower case table name => columns whose values are not logged. */
    private array $secrets = array();
    private $userId = null;
    private ?string $username = null;
    private array $references = array();

    public function __construct(Connect $db, array $conf)
    {
        $this->db = $db;
        $this->table = $conf['logTable'] ?? 'logs';
        $login = $conf['login'] ?? null;
        if ($login) {
            $this->secrets[strtolower($login['table'])][] = strtolower($login['password']);
        }
        foreach ($conf['paths'] as $path) {
            foreach ((array)($path['hashed'] ?? array()) as $col) {
                $this->secrets[strtolower($path['name'])][] = strtolower($col);
            }
        }
    }

    /** Who the following changes are made by. */
    public function actor($userId, ?string $username): void
    {
        $this->userId = $userId;
        $this->username = $username;
    }

    public function insert(string $table, array $values): string
    {
        return $this->db->transaction(function () use ($table, $values) {
            $this->db->write('INSERT INTO ' . backTick($table) . ' (' .
                implode(', ', array_map('backTick', array_keys($values))) . ') VALUES (' .
                implode(', ', array_fill(0, count($values), '?')) . ')', array_values($values));
            $id = $this->db->lastInsertId();

            // Read the row back, so that defaults are logged as well.
            $key = $this->key($table);
            $where = $params = array();
            foreach ($key as $col) {
                $value = $values[$col] ?? ($id !== '0' && $id !== '' ? $id : null);
                if ($value === null) {
                    break;
                }
                $where[] = backTick($col) . ' = ?';
                $params[] = $value;
            }
            $row = $key && count($where) === count($key) ? $this->db->row(
                'SELECT * FROM ' . backTick($table) . ' WHERE ' . implode(' AND ', $where), $params) : null;
            $this->record($table, $row ?? $values, 'insert', null, $row ?? $values);
            return $id;
        });
    }

    /** Update the rows matching $where (the table is `v` there). Returns how many matched. */
    public function update(string $table, array $values, string $where, array $params): int
    {
        return $this->db->transaction(function () use ($table, $values, $where, $params) {
            $before = $this->db->rows('SELECT v.* FROM ' . backTick($table) . ' AS v' . $where . ' FOR UPDATE', $params);
            $set = implode(', ', array_map(function ($col) {
                return 'v.' . backTick($col) . ' = ?';
            }, array_keys($values)));
            $count = $this->db->write('UPDATE ' . backTick($table) . ' AS v SET ' . $set . $where,
                array_merge(array_values($values), $params));
            foreach ($before as $old) {
                $new = $this->reread($table, array_merge($old, array_intersect_key($values, $old)));
                $changed = array();
                foreach ($new as $col => $value) {
                    if ((string)$value !== (string)$old[$col] || ($value === null) !== ($old[$col] === null)) {
                        $changed[$col] = $value;
                    }
                }
                if ($changed) {
                    $this->record($table, $old, 'update', array_intersect_key($old, $changed), $changed);
                }
            }
            return $count;
        });
    }

    /** Delete the rows matching $where (the table is `v` there). */
    public function delete(string $table, string $where, array $params): int
    {
        return $this->db->transaction(function () use ($table, $where, $params) {
            $rows = $this->db->rows('SELECT v.* FROM ' . backTick($table) . ' AS v' . $where . ' FOR UPDATE', $params);
            $seen = array();
            foreach ($rows as $row) {
                $this->follow($table, $row, $seen);
            }
            $count = $this->db->write('DELETE v FROM ' . backTick($table) . ' AS v' . $where, $params);
            foreach ($rows as $row) {
                $this->record($table, $row, 'delete', $row, null);
            }
            return $count;
        });
    }

    /** Log what the database will change by itself when $row goes away. */
    private function follow(string $table, array $row, array &$seen): void
    {
        foreach ($this->referencesTo($table) as $ref) {
            $where = $params = array();
            foreach ($ref['columns'] as $col => $parent) {
                if ($row[$parent] === null) {
                    continue 2;
                }
                $where[] = backTick($col) . ' = ?';
                $params[] = $row[$parent];
            }
            foreach ($this->db->rows('SELECT * FROM ' . backTick($ref['table']) . ' WHERE ' .
                implode(' AND ', $where), $params) as $child) {
                $mark = $ref['table'] . json_encode($child) . $ref['rule'];
                if (isset($seen[$mark])) {
                    continue;
                }
                $seen[$mark] = true;
                if ($ref['rule'] === 'CASCADE') {
                    $this->follow($ref['table'], $child, $seen);
                    $this->record($ref['table'], $child, 'delete', $child, null);
                } else {
                    $old = array_intersect_key($child, $ref['columns']);
                    $this->record($ref['table'], $child, 'update', $old, array_fill_keys(array_keys($old), null));
                }
            }
        }
    }

    /** Foreign keys pointing at $table that change rows on delete. */
    private function referencesTo(string $table): array
    {
        if (!isset($this->references[$table])) {
            $found = array();
            foreach ($this->db->rows(
                'SELECT k.CONSTRAINT_NAME AS name, k.TABLE_NAME AS child, k.COLUMN_NAME AS col, ' .
                'k.REFERENCED_COLUMN_NAME AS parent, r.DELETE_RULE AS rule ' .
                'FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r ' .
                'ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME ' .
                'AND r.TABLE_NAME = k.TABLE_NAME ' .
                'WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME = ? ' .
                "AND r.DELETE_RULE IN ('CASCADE', 'SET NULL')", array($table)) as $r) {
                $id = $r['child'] . '.' . $r['name'];
                $found[$id]['table'] = $r['child'];
                $found[$id]['rule'] = $r['rule'];
                $found[$id]['columns'][$r['col']] = $r['parent'];
            }
            $this->references[$table] = array_values($found);
        }
        return $this->references[$table];
    }

    private function key(string $table): array
    {
        return array_keys(array_filter($this->db->schema($table), function ($c) {
            return $c['primary'];
        }));
    }

    /** The row as it is now, so that values appear the way the database keeps them. */
    private function reread(string $table, array $row): array
    {
        $where = $params = array();
        foreach ($this->key($table) as $col) {
            $where[] = backTick($col) . ' = ?';
            $params[] = $row[$col];
        }
        if (!$where) {
            return $row;
        }
        return $this->db->row('SELECT * FROM ' . backTick($table) . ' WHERE ' . implode(' AND ', $where),
            $params) ?? $row;
    }

    private function record(string $table, array $row, string $action, ?array $old, ?array $new): void
    {
        $key = array();
        foreach ($this->key($table) as $col) {
            if (isset($row[$col])) {
                $key[] = $row[$col];
            }
        }
        $secret = $this->secrets[strtolower($table)] ?? array();
        $json = function (?array $values) use ($secret) {
            if ($values === null) {
                return null;
            }
            foreach ($values as $col => $value) {
                if (in_array(strtolower((string)$col), $secret, true)) {
                    $values[$col] = self::HIDDEN;
                }
            }
            return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        };
        $this->db->write('INSERT INTO ' . backTick($this->table) .
            ' (user_id, username, table_name, row_key, action, old_values, new_values) VALUES (?, ?, ?, ?, ?, ?, ?)',
            array($this->userId, $this->username, $table, implode(',', $key), $action, $json($old), $json($new)));
    }
}
