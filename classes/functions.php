<?php

/**
 * Helper functions. Request values never become part of an SQL string: every
 * function here returns SQL with `?` placeholders plus the values to bind.
 * Column names are only used after matching them against the real table.
 */

const COMPARISON_OPERATORS = array("lk", "nlk", "cs", "ncs", "sw", "ew", "eq", "neq",
    "lt", "le", "ge", "gt", "bt", "nbt", "in", "nin", "is", "nis");
const LOGICAL_OPERATORS = array("AND", "OR", "XOR");

/** Quote an SQL identifier. */
function backTick($identifier): string
{
    return '`' . str_replace('`', '``', (string)$identifier) . '`';
}

/** Case-insensitive lookup; returns the entry as spelled in $array, or null. */
function arrayCheck($value, array $array)
{
    foreach ($array as $entry) {
        if (strcasecmp((string)$value, (string)$entry) === 0) {
            return $entry;
        }
    }
    return null;
}

/** Escape LIKE wildcards so "50%" searches for the text "50%". */
function likeEscape($value): string
{
    return addcslashes((string)$value, '\\%_');
}

/**
 * ORDER BY body for `order=price,desc;id`. A direction without a column sorts
 * by the id column, so `order=desc` means "newest first".
 */
function orderOrganizer(string $order, array $columns, $idCol): string
{
    $pieces = array();
    foreach (explode(';', $order) as $slice) {
        if (trim($slice) === '') {
            continue;
        }
        $direction = 'ASC';
        $col = $idCol;
        foreach (explode(',', $slice) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (arrayCheck($part, array('ASC', 'DESC')) !== null) {
                $direction = strtoupper($part);
            } elseif (($found = arrayCheck($part, $columns)) !== null) {
                $col = $found;
            } else {
                throw new ApiException("Unknown column in order: $part");
            }
        }
        if ($col === null) {
            throw new ApiException('This table has no id column; name a column in order');
        }
        $pieces[] = backTick($col) . ' ' . $direction;
    }
    return implode(', ', $pieces);
}

/** One comparison. $values is always a list. Appends to $params. */
function filterClauseOrganizer(string $col, string $operator, array $values, array &$params,
    array $lists = array()): string
{
    $q = backTick($col);
    $values = array_values($values);

    // A list of names ("Laptop,Camera"): equality means "has this name".
    if (in_array($col, $lists, true) && in_array($operator, array('eq', 'neq', 'in', 'nin'), true) && $values) {
        $any = array();
        foreach ($values as $value) {
            $any[] = "FIND_IN_SET(?, $q) > 0";
            $params[] = $value;
        }
        $sql = '(' . implode(' OR ', $any) . ')';
        return $operator === 'neq' || $operator === 'nin' ? "NOT COALESCE($sql, 0)" : $sql;
    }

    if ($operator === 'is') {
        return "$q IS NULL";
    }
    if ($operator === 'nis') {
        return "$q IS NOT NULL";
    }
    if (count($values) === 0) {
        throw new ApiException("Filter operator '$operator' needs a value");
    }
    if ($operator === 'in' || $operator === 'nin') {
        $params = array_merge($params, $values);
        return $q . ($operator === 'nin' ? ' NOT' : '') .
            ' IN (' . implode(', ', array_fill(0, count($values), '?')) . ')';
    }
    if ($operator === 'bt' || $operator === 'nbt') {
        if (count($values) !== 2) {
            throw new ApiException("Filter operator '$operator' needs exactly two values");
        }
        sort($values);
        $params = array_merge($params, $values);
        return $q . ($operator === 'nbt' ? ' NOT' : '') . ' BETWEEN ? AND ?';
    }

    $value = $values[0];
    $like = array(
        'lk' => array('LIKE', $value),
        'nlk' => array('NOT LIKE', $value),
        'cs' => array('LIKE', '%' . likeEscape($value) . '%'),
        'ncs' => array('NOT LIKE', '%' . likeEscape($value) . '%'),
        'sw' => array('LIKE', likeEscape($value) . '%'),
        'ew' => array('LIKE', '%' . likeEscape($value)),
    );
    if (isset($like[$operator])) {
        $params[] = $like[$operator][1];
        return $q . ' ' . $like[$operator][0] . ' ?';
    }
    $compare = array('eq' => '=', 'neq' => '<>', 'lt' => '<', 'le' => '<=', 'ge' => '>=', 'gt' => '>');
    if (!isset($compare[$operator])) {
        throw new ApiException("Unknown filter operator: $operator");
    }
    $params[] = $value;
    return $q . ' ' . $compare[$operator] . ' ?';
}

/**
 * Parse `filter=value,column,operator[,AND];...` into [sql, params].
 *
 * With no column every column is searched. $strict (used for writes) requires
 * a column in every slice, so a mistyped name can never widen an update or
 * delete.
 */
function filterOrganizer(string $filter, array $columns, bool $strict = false, array $lists = array()): array
{
    $params = array();
    $sql = '';
    $join = 'OR';

    foreach (explode(';', $filter) as $slice) {
        if (trim($slice) === '') {
            continue;
        }
        $operator = null;
        $logical = array();
        $cols = array();
        $words = array();
        foreach (explode(',', $slice) as $part) {
            if ($operator === null && in_array(strtolower($part), COMPARISON_OPERATORS, true)) {
                $operator = strtolower($part);
            } elseif (in_array(strtoupper($part), LOGICAL_OPERATORS, true)) {
                $logical[] = strtoupper($part);
            } elseif (($col = arrayCheck($part, $columns)) !== null) {
                $cols[] = $col;
            } elseif ($part !== '') {
                $words[] = $part;
            }
        }
        $operator = $operator ?? 'cs';
        if ($strict && !$cols) {
            throw new ApiException('A filter used for writing must name a valid column');
        }

        $isList = in_array($operator, array('in', 'nin', 'bt', 'nbt'), true);
        if (!$isList && count($cols) <= 1 && $words) {
            $words = array(implode(',', $words)); // the value itself contained commas
        }
        if (!$isList && count($words) > 1 && count($words) !== count($cols)) {
            throw new ApiException('Filter needs one value, or one value per column');
        }

        $body = '';
        foreach ($cols ?: $columns as $i => $col) {
            $values = $isList ? $words : (count($words) > 1 ? array($words[$i]) : $words);
            if ($i > 0) {
                $body .= ' ' . (array_shift($logical) ?? 'OR') . ' ';
            }
            $body .= filterClauseOrganizer($col, $operator, $values, $params, $lists);
        }
        $sql .= ($sql === '' ? '' : " $join ") . "($body)";
        $join = array_shift($logical) ?? 'OR';
    }

    return array($sql, $params);
}

/**
 * Parse `where[column]=value` / `where[column][operator]=value` into
 * [sql, params]. All conditions are combined with AND.
 */
function whereOrganizer(array $where, array $columns, array $lists = array()): array
{
    $params = array();
    $clauses = array();
    foreach ($where as $name => $tests) {
        $col = arrayCheck($name, $columns);
        if ($col === null) {
            throw new ApiException("Unknown column in where: $name");
        }
        foreach (is_array($tests) ? $tests : array('eq' => $tests) as $operator => $value) {
            $operator = strtolower((string)$operator);
            if (!in_array($operator, COMPARISON_OPERATORS, true)) {
                throw new ApiException("Unknown where operator: $operator");
            }
            if (in_array($operator, array('in', 'nin', 'bt', 'nbt'), true) && !is_array($value)) {
                $value = explode(',', $value);
            }
            foreach ((array)$value as $v) {
                if (!is_scalar($v)) {
                    throw new ApiException('Invalid where value');
                }
            }
            $clauses[] = filterClauseOrganizer($col, $operator, (array)$value, $params, $lists);
        }
    }
    return array(implode(' AND ', $clauses), $params);
}
