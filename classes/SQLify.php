<?php

/** Builds and runs the statement for one request against one Resource. */
class SQLify
{
    private Resource $res;
    private DataHandler $req;
    private Connect $db;
    private int $maxLimit;
    /** Body fields that were not written, reported back to the caller. */
    private array $ignored = array();

    public function __construct(Resource $res, DataHandler $req, Connect $db, int $maxLimit)
    {
        $this->res = $res;
        $this->req = $req;
        $this->db = $db;
        $this->maxLimit = max(1, $maxLimit);
    }

    // -- reading ------------------------------------------------------------

    public function select(): array
    {
        $this->res->requirePermission('select');
        list($where, $params) = $this->where('select');
        $from = ' FROM ' . backTick($this->res->table) . $where;

        $limit = isset($this->req->params['limit']) ? (int)$this->req->params['limit'] : $this->maxLimit;
        $limit = min($limit ?: $this->maxLimit, $this->maxLimit);
        $page = max(1, (int)($this->req->params['page'] ?? 1));
        $offset = isset($this->req->params['offset'])
            ? (int)$this->req->params['offset'] : ($page - 1) * $limit;

        $sql = 'SELECT ' . $this->selectList() . $from;
        $order = orderOrganizer($this->req->params['order'] ?? '', $this->res->columns, $this->visibleId());
        if ($order !== '') {
            $sql .= ' ORDER BY ' . $order;
        }
        $rows = $this->db->rows($sql . " LIMIT $limit OFFSET $offset", $params);
        if ($this->req->pathId !== null && !$rows) {
            throw new ApiException('Not found', 404);
        }

        $count = $this->db->count('SELECT COUNT(*)' . $from, $params);
        return array('info' => array(
            'rowCount' => $count,
            'tableRows' => $this->res->columns,
            'page' => $page,
            'limit' => $limit,
            'numberOfPages' => (int)ceil($count / $limit),
            'id' => $this->res->idCol,
        ), 'data' => $rows);
    }

    private function visibleId(): ?string
    {
        return in_array($this->res->idCol, $this->res->columns, true) ? $this->res->idCol : null;
    }

    private function selectList(): string
    {
        $wanted = array_filter(array_map('trim', explode(',', $this->req->params['select'] ?? '')), 'strlen');
        $cols = array();
        foreach ($wanted as $name) {
            $col = arrayCheck($name, $this->res->columns);
            if ($col === null) {
                throw new ApiException("Unknown column in select: $name");
            }
            $cols[] = $col;
        }
        $cols = array_unique($cols ?: $this->res->columns);
        if (!$cols) {
            throw new ApiException('This table has no visible columns', 403);
        }
        return implode(', ', array_map('backTick', $cols));
    }

    // -- writing ------------------------------------------------------------

    public function insert(): array
    {
        $this->res->requirePermission('insert');
        $values = array_merge($this->values('insert'), $this->res->ownership('insert'));
        if (!$values) {
            throw new ApiException('No valid fields were sent');
        }
        $this->db->write('INSERT INTO ' . backTick($this->res->table) .
            ' (' . implode(', ', array_map('backTick', array_keys($values))) . ') VALUES (' .
            implode(', ', array_fill(0, count($values), '?')) . ')', array_values($values));

        $id = $this->db->lastInsertId();
        if ($id === '' || $id === '0') { // the id was supplied, not generated
            $id = $values[$this->res->idCol] ?? null;
        }
        return $this->written(1, $id, array('lastInsertId' => $id));
    }

    public function update($id = null): array
    {
        $this->res->requirePermission('update');
        $values = $this->values('update');
        if (!$values) {
            throw new ApiException('No valid fields were sent');
        }
        list($where, $params) = $this->where('update', $id);
        $set = implode(', ', array_map(function ($col) {
            return backTick($col) . ' = ?';
        }, array_keys($values)));
        $count = $this->db->write('UPDATE ' . backTick($this->res->table) . ' SET ' . $set . $where,
            array_merge(array_values($values), $params));
        return $this->written($count, $this->targetId($id));
    }

    public function delete($id = null): array
    {
        $this->res->requirePermission('delete');
        list($where, $params) = $this->where('delete', $id);
        $count = $this->db->write('DELETE FROM ' . backTick($this->res->table) . $where, $params);
        if ($count === 0 && $this->targetId($id) !== null) {
            throw new ApiException('Not found', 404);
        }
        return array('info' => array('executeStatus' => 'Successful', 'rowsAffected' => $count),
            'data' => array());
    }

    /** Pick the body fields this caller may write to this table. */
    private function values(string $op): array
    {
        $owned = $this->res->ownership($op);
        $values = array();
        foreach ($this->req->body as $name => $value) {
            $col = arrayCheck($name, array_keys($this->res->schema));
            $isId = $col !== null && $col === $this->res->idCol;
            if ($col === null || $this->res->schema[$col]['generated'] || !$this->res->mayWrite($col)
                || array_key_exists($col, $owned)
                || ($isId && ($op === 'update' || $this->res->schema[$col]['autoIncrement']))) {
                if (!$isId) {
                    $this->ignored[] = (string)$name;
                }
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
        return $values;
    }

    private function targetId($id)
    {
        return $id ?? $this->req->pathId ?? $this->req->params['id'] ?? null;
    }

    /** Combine id, filter, where and ownership into " WHERE ...". */
    private function where(string $op, $id = null): array
    {
        $write = $op !== 'select';
        $clauses = array();
        $params = array();

        $id = $this->targetId($id);
        if ($id !== null && ($id !== '' || $write)) {
            $clauses[] = backTick($this->res->idCol ?? '') . ' = ?';
            $params[] = $this->res->id($id);
        }
        foreach (array(
            filterOrganizer($this->req->params['filter'] ?? '', $this->res->columns, $write),
            whereOrganizer($this->req->where, $this->res->columns),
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
        foreach ($this->res->ownership($op) as $col => $value) {
            $clauses[] = backTick($col) . ' = ?';
            $params[] = $value;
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
            $rows = $this->db->rows('SELECT ' . implode(', ', array_map('backTick', $this->res->columns)) .
                ' FROM ' . backTick($this->res->table) . ' WHERE ' . backTick($this->res->idCol) . ' = ?',
                array($id));
        }
        $info = array('executeStatus' => 'Successful', 'rowsAffected' => $count) + $extra;
        if ($this->ignored) {
            $info['ignored'] = $this->ignored;
        }
        return array('info' => $info, 'data' => $rows);
    }
}
