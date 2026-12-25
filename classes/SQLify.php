<?php

/** Builds and runs the statements for one request against one Resource. */
class SQLify
{
    private Resource $res;
    private DataHandler $req;
    private Connect $db;
    private int $maxLimit;
    private Journal $journal;
    /** Body fields that were not written, reported back to the caller. */
    private array $ignored = array();

    public function __construct(Resource $res, DataHandler $req, Connect $db, int $maxLimit, Journal $journal)
    {
        $this->journal = $journal;
        $this->res = $res;
        $this->req = $req;
        $this->db = $db;
        $this->maxLimit = max(1, $maxLimit);
    }

    // -- reading ------------------------------------------------------------

    public function select(): array
    {
        $this->res->requirePermission('select');
        list($where, $params) = $this->where('select', null, $this->res->readOwnOnly);
        $from = ' FROM ' . $this->res->source() . $where;

        $limit = isset($this->req->params['limit']) ? (int)$this->req->params['limit'] : $this->maxLimit;
        $limit = min($limit ?: $this->maxLimit, $this->maxLimit);
        $page = max(1, (int)($this->req->params['page'] ?? 1));
        $offset = isset($this->req->params['offset'])
            ? (int)$this->req->params['offset'] : ($page - 1) * $limit;

        $tail = $from;
        $order = orderOrganizer($this->req->params['order'] ?? $this->res->defaultOrder(), $this->res->columns, $this->visibleId());
        if ($order !== '') {
            $tail .= ' ORDER BY ' . $order;
        }
        list($rows, $own) = $this->read($this->wanted(), $tail . " LIMIT $limit OFFSET $offset", $params);
        if ($this->req->pathId !== null && !$rows) {
            throw new ApiException('Not found', 404);
        }

        $count = $this->db->count('SELECT COUNT(*)' . $from, $params);
        $info = array(
            'rowCount' => $count,
            'tableRows' => array_merge($this->res->columns, $this->res->masked),
            'page' => $page,
            'limit' => $limit,
            'numberOfPages' => (int)ceil($count / $limit),
            'id' => $this->res->idCol,
        );
        if ($own !== null) {
            $info['ownIds'] = $own;
        }
        return array('info' => $info, 'data' => $rows);
    }

    /**
     * Fetch rows. Fields the caller may only see on their own rows are left
     * out of everybody else's rows. Returns [rows, ids of own rows or null].
     */
    private function read(array $cols, string $tail, array $params): array
    {
        $res = $this->res;
        $lists = array_intersect($cols, $res->lists());
        $select = array_map('backTick', $cols);
        if ($res->idCol !== null) {
            $select[] = 'v.' . backTick($res->idCol) . ' AS `jsonify:id`';
        }
        $marks = $res->owner !== null && $res->userId() !== null;
        if ($marks) {
            $select[] = '(' . $res->ownCondition() . ') AS `jsonify:own`';
            array_unshift($params, $res->userId());
        }
        $rows = $this->db->rows('SELECT ' . implode(', ', $select) . $tail, $params);

        $ids = $res->idCol === null ? array() : array_column($rows, 'jsonify:id');
        $names = array();
        foreach ($lists as $field) {
            $names[$field] = $this->linked($res->relations[$field], $ids);
        }
        $own = $marks ? array() : null;
        foreach ($rows as &$row) {
            $id = $row['jsonify:id'] ?? null;
            foreach ($lists as $field) {
                $row[$field] = $names[$field][$id] ?? array();
            }
            if ($marks && $row['jsonify:own'] && $id !== null) {
                $own[] = $id;
            }
            if ($marks ? !$row['jsonify:own'] : false) {
                foreach ($res->masked as $col) {
                    unset($row[$col]);
                }
            }
            unset($row['jsonify:id'], $row['jsonify:own']);
        }
        unset($row);
        return array($rows, $own);
    }

    /** Names linked to each of the rows: id => [name, ...]. */
    private function linked(array $rel, array $ids): array
    {
        $out = array();
        if (!$ids) {
            return $out;
        }
        $rows = $this->db->rows('SELECT j.' . backTick($rel['here']) . ' AS k, x.' . backTick($rel['label']) .
            ' AS l FROM ' . backTick($rel['through']) . ' j JOIN ' . backTick($rel['table']) . ' x ON x.' .
            backTick($rel['id']) . ' = j.' . backTick($rel['there']) . ' WHERE j.' . backTick($rel['here']) .
            ' IN (' . $this->marks($ids) . ') ORDER BY x.' . backTick($rel['label']), $ids);
        foreach ($rows as $row) {
            $out[$row['k']][] = $row['l'];
        }
        return $out;
    }

    private function marks(array $values): string
    {
        return implode(', ', array_fill(0, count($values), '?'));
    }

    private function visibleId(): ?string
    {
        return in_array($this->res->idCol, $this->res->columns, true) ? $this->res->idCol : null;
    }

    /** The fields named in ?select=, or every readable one. */
    private function wanted(): array
    {
        $readable = array_merge($this->res->columns, $this->res->masked);
        $wanted = array_filter(array_map('trim', explode(',', $this->req->params['select'] ?? '')), 'strlen');
        $cols = array();
        foreach ($wanted as $name) {
            $col = arrayCheck($name, $readable);
            if ($col === null) {
                throw new ApiException("Unknown column in select: $name");
            }
            $cols[] = $col;
        }
        return array_values(array_unique($cols ?: $readable));
    }

    // -- writing ------------------------------------------------------------

    public function insert(): array
    {
        $this->res->requirePermission('insert');
        list($values, $related) = $this->values('insert');
        $mine = $this->res->fillsOwner();
        if ($mine && !is_array($this->res->owner)) {
            $values[$this->res->owner] = $this->res->userId();
        }
        if (!$values) {
            throw new ApiException('No valid fields were sent');
        }

        $id = $this->db->transaction(function () use ($values, $related, $mine) {
            $id = $this->journal->insert($this->res->table, $values);
            if ($id === '' || $id === '0') { // the id was supplied, not generated
                $id = $values[$this->res->idCol] ?? null;
            }
            if ($mine && is_array($this->res->owner)) {
                $this->journal->insert($this->res->owner['through'], array(
                    $this->res->owner['here'] => $id, $this->res->owner['user'] => $this->res->userId()));
            }
            $this->relate($related, array($id));
            return $id;
        });
        return $this->written(1, $id, array('lastInsertId' => $id));
    }

    public function update($id = null): array
    {
        $this->res->requirePermission('update');
        list($values, $related) = $this->values('update');
        if (!$values && !$related) {
            throw new ApiException('No valid fields were sent');
        }
        // One "own rows only" field limits the whole statement to own rows.
        $scopes = array_intersect_key($this->res->writable('update'), $values + $related);
        list($where, $params) = $this->where('update', $id, in_array('own', $scopes, true));

        if (!$this->res->relations && !is_array($this->res->owner)) {
            $count = $this->journal->update($this->res->table, $values, $where, $params);
        } else {
            $count = $this->db->transaction(function () use ($values, $related, $where, $params) {
                $ids = $this->matching($where, $params);
                if ($ids && $values) {
                    $this->journal->update($this->res->table, $values,
                        ' WHERE v.' . backTick($this->res->idCol) . ' IN (' . $this->marks($ids) . ')', $ids);
                }
                $this->relate($related, $ids);
                return count($ids);
            });
        }
        return $this->written($count, $this->targetId($id));
    }

    public function delete($id = null): array
    {
        $this->res->requirePermission('delete');
        list($where, $params) = $this->where('delete', $id, $this->res->scope('delete') === 'own');
        if (!$this->res->relations && !is_array($this->res->owner)) {
            $count = $this->journal->delete($this->res->table, $where, $params);
        } else {
            // Relation rows go with it through ON DELETE CASCADE.
            $count = $this->db->transaction(function () use ($where, $params) {
                $ids = $this->matching($where, $params);
                return $ids ? $this->journal->delete($this->res->table,
                    ' WHERE v.' . backTick($this->res->idCol) . ' IN (' . $this->marks($ids) . ')', $ids) : 0;
            });
        }
        if ($count === 0 && $this->targetId($id) !== null) {
            throw new ApiException('Not found', 404);
        }
        return array('info' => array('executeStatus' => 'Successful', 'rowsAffected' => $count),
            'data' => array());
    }

    private function matching(string $where, array $params): array
    {
        return array_column($this->db->rows('SELECT v.' . backTick($this->res->idCol) . ' AS id FROM ' .
            $this->res->source() . $where, $params), 'id');
    }

    /** Write the relation fields of the given rows. */
    private function relate(array $related, array $ids): void
    {
        $children = $links = array();
        foreach ($related as $field => $value) {
            $rel = $this->res->relations[$field];
            if ($rel['type'] === 'many') {
                $links[] = array($rel, $value);
            } else { // fields kept in the same child table make one row
                $children[$rel['table']]['here'] = $rel['here'];
                $children[$rel['table']]['values'][$rel['value']] = $value;
            }
        }
        foreach ($ids as $id) {
            foreach ($links as list($rel, $value)) {
                $here = ' WHERE v.' . backTick($rel['here']) . ' = ?';
                $now = array_column($this->db->rows('SELECT v.' . backTick($rel['there']) . ' AS other FROM ' .
                    backTick($rel['through']) . ' v' . $here, array($id)), 'other');
                // Only real changes are made, so that the log shows just those.
                foreach (array_diff($now, $value) as $other) {
                    $this->journal->delete($rel['through'],
                        $here . ' AND v.' . backTick($rel['there']) . ' = ?', array($id, $other));
                }
                foreach (array_diff($value, $now) as $other) {
                    $this->journal->insert($rel['through'], array($rel['here'] => $id, $rel['there'] => $other));
                }
            }
            foreach ($children as $table => $child) {
                $here = ' WHERE v.' . backTick($child['here']) . ' = ?';
                $values = $child['values'];
                $exists = $this->db->row('SELECT 1 FROM ' . backTick($table) . ' v' . $here, array($id));
                $empty = !array_filter($values, function ($v) {
                    return $v !== null;
                });
                // Emptying the only value of a child row removes the row.
                if ($empty && count($this->childFields($table)) === 1) {
                    $this->journal->delete($table, $here, array($id));
                } elseif ($exists) {
                    $this->journal->update($table, $values, $here, array($id));
                } elseif (!$empty) {
                    $this->journal->insert($table, array($child['here'] => $id) + $values);
                }
            }
        }
    }

    private function childFields(string $table): array
    {
        return array_filter($this->res->relations, function ($rel) use ($table) {
            return $rel['type'] === 'child' && $rel['table'] === $table;
        });
    }

    /** Turn names (or numeric ids) into the ids of the linked rows. */
    private function resolve(string $field, array $rel, $value): array
    {
        $items = is_array($value) ? $value : ($value === null || $value === '' ? array() : explode(',', (string)$value));
        $ids = array();
        foreach ($items as $item) {
            if (!is_scalar($item)) {
                throw new ApiException("Field '$field' has an invalid value");
            }
            $column = is_int($item) ? $rel['id'] : $rel['label'];
            $row = $this->db->row('SELECT ' . backTick($rel['id']) . ' AS id FROM ' . backTick($rel['table']) .
                ' WHERE ' . backTick($column) . ' = ?', array(is_int($item) ? $item : trim((string)$item)));
            if (!$row) {
                throw new ApiException("Field '$field' names something that does not exist");
            }
            $ids[$row['id']] = $row['id'];
        }
        return array_values($ids);
    }

    /** The body fields this caller may write: [columns, relation fields]. */
    private function values(string $op): array
    {
        $writable = $this->res->writable($op);
        $values = $related = array();
        $denied = false;
        foreach ($this->req->body as $name => $value) {
            $col = arrayCheck($name, array_keys($this->res->schema));
            if ($col === null || !isset($writable[$col])) {
                if ($col === null || $col !== $this->res->idCol) {
                    $this->ignored[] = (string)$name;
                    $denied = $denied || $col !== null;
                }
                continue;
            }
            $rel = $this->res->relations[$col] ?? null;
            if ($rel && $rel['type'] === 'many') {
                $related[$col] = $this->resolve($col, $rel, $value);
                continue;
            }
            if (is_array($value)) {
                throw new ApiException("Field '$col' must be a single value");
            }
            if ($rel) {
                $related[$col] = $value === '' ? null : $value;
                continue;
            }
            if (in_array($col, $this->res->hashed, true)) {
                if ((string)$value === '') {
                    throw new ApiException("Field '$col' must not be empty");
                }
                $value = password_hash((string)$value, PASSWORD_DEFAULT);
            }
            $values[$col] = $value;
        }
        if (!$values && !$related && $denied) {
            throw new ApiException('You are not allowed to write these fields', 403);
        }
        return array($values, $related);
    }

    private function targetId($id)
    {
        return $id ?? $this->req->pathId ?? $this->req->params['id'] ?? null;
    }

    /** Combine id, filter, where and ownership into " WHERE ...". */
    private function where(string $op, $id, bool $ownOnly): array
    {
        $write = $op !== 'select';
        $clauses = array();
        $params = array();
        $lists = $this->res->lists();

        $id = $this->targetId($id);
        if ($id !== null && ($id !== '' || $write)) {
            $clauses[] = backTick($this->res->idCol ?? '') . ' = ?';
            $params[] = $this->res->id($id);
        }
        foreach (array(
            filterOrganizer($this->req->params['filter'] ?? '', $this->res->columns, $write, $lists),
            whereOrganizer($this->req->where, $this->res->columns, $lists),
        ) as $part) {
            if ($part[0] !== '') {
                $clauses[] = '(' . $part[0] . ')';
                $params = array_merge($params, $part[1]);
            }
        }
        $search = $this->req->params['search'] ?? '';
        if ($search !== '' && !$write) {
            $any = array();
            foreach ($this->res->columns as $col) {
                $any[] = filterClauseOrganizer($col, 'cs', array($search), $params);
            }
            $clauses[] = '(' . implode(' OR ', $any) . ')';
        }
        if ($write && !$clauses) {
            throw new ApiException("Say which rows to $op: use an id, filter or where");
        }
        if ($ownOnly) {
            $clauses[] = $this->res->ownCondition();
            $params[] = $this->res->userId();
        }
        return array($clauses ? ' WHERE ' . implode(' AND ', $clauses) : '', $params);
    }

    /** Answer for insert/update: the row itself, if the caller may read it. */
    private function written(int $count, $id, array $extra = array()): array
    {
        if ($count === 0 && $id !== null) {
            throw new ApiException('Not found', 404);
        }
        $rows = array();
        if ($id !== null && $this->res->idCol !== null && $this->res->allows('select')) {
            $tail = ' FROM ' . $this->res->source() . ' WHERE ' . backTick($this->res->idCol) . ' = ?';
            $params = array($id);
            if ($this->res->readOwnOnly) {
                $tail .= ' AND ' . $this->res->ownCondition();
                $params[] = $this->res->userId();
            }
            list($rows) = $this->read(array_merge($this->res->columns, $this->res->masked), $tail, $params);
        }
        $info = array('executeStatus' => 'Successful', 'rowsAffected' => $count) + $extra;
        if ($this->ignored) {
            $info['ignored'] = $this->ignored;
        }
        return array('info' => $info, 'data' => $rows);
    }
}
