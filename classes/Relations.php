<?php

/**
 * Reads the database's foreign keys and adds the relation fields to every
 * configured path, so that nothing has to be described twice:
 *
 *  - relation table (two foreign keys that form its key)  -> 'many' on both sides
 *  - table that hangs on one row (unique foreign key) and
 *    is not a path of its own                             -> 'child' fields on the parent
 *  - any other foreign key                                -> 'one': shown by name
 *
 * What details.php says under 'fields' comes first. 'auto' => false on a path
 * switches this off for it.
 */
class Relations
{
    public static function expand(array $conf, Connect $db): array
    {
        $paths = $conf['paths'];
        $login = $conf['login'] ?? array();
        $byTable = array();
        foreach ($paths as $name => $path) {
            $byTable[strtolower($path['name'])] = $byTable[strtolower($path['name'])] ?? (string)$name;
        }
        list($keys, $uniques) = self::read($db);

        $junctions = $children = array();
        foreach ($keys as $table => $foreign) {
            if (self::isJunction($db, $table, $foreign, $uniques[$table] ?? array())) {
                $junctions[$table] = array_values($foreign);
                continue;
            }
            foreach ($foreign as $key) {
                if (!isset($byTable[$table]) && in_array(array($key['column']), $uniques[$table] ?? array(), true)) {
                    $children[$table] = $key;
                    break;
                }
            }
        }

        foreach ($paths as $name => &$path) {
            if (($path['auto'] ?? true) === false) {
                continue;
            }
            $table = strtolower($path['name']);
            $fields = (array)($path['fields'] ?? array());
            $columns = array_change_key_case($db->schema($path['name']));
            $used = array();
            foreach ($fields as $rel) {
                $used[strtolower($rel['through'] ?? $rel['table'] ?? '')] = true;
            }
            $add = function (string $field, string $fallback, array $rel) use (&$fields, $columns) {
                foreach (array($field, $fallback) as $candidate) {
                    if (!isset($fields[$candidate]) && !isset($columns[strtolower($candidate)])) {
                        $fields[$candidate] = $rel + array('auto' => true);
                        return;
                    }
                }
            };

            $skip = array_map('strtolower', (array)($path['skip'] ?? array()));
            foreach ($junctions as $through => $sides) {
                if (isset($used[$through]) || in_array($through, $skip, true)) {
                    continue;
                }
                foreach (array(array(0, 1), array(1, 0)) as list($a, $b)) {
                    $here = $sides[$a];
                    $there = $sides[$b];
                    $to = $byTable[$there['parent']] ?? null;
                    if ($here['parent'] === $table && $to !== null) {
                        $add($to, $through . '_' . $there['column'], array('type' => 'many', 'to' => $to,
                            'label' => self::label($db, $paths[$to], $login), 'through' => $through,
                            'here' => $here['column'], 'there' => $there['column']));
                    }
                }
            }
            foreach ($children as $child => $key) {
                if ($key['parent'] !== $table || isset($used[$child])) {
                    continue;
                }
                $skip = array($key['column'] => true);
                foreach ($keys[$child] as $other) {
                    $skip[$other['column']] = true;
                }
                foreach ($db->schema($child) as $col => $c) {
                    if (!isset($skip[$col]) && !$c['autoIncrement'] && !$c['generated'] && !$c['primary']
                        && !($c['type'] === 'timestamp' && $c['hasDefault'])) {
                        $add((string)$col, $child . '_' . $col, array('type' => 'child', 'table' => $child,
                            'here' => $key['column'], 'value' => (string)$col));
                    }
                }
            }
            foreach ($keys[$table] ?? array() as $key) {
                $col = $key['column'];
                $to = $byTable[$key['parent']] ?? null;
                if ($to !== null && !isset($fields[$col])) {
                    $fields[$col] = array('type' => 'one', 'to' => $to, 'auto' => true,
                        'label' => self::label($db, $paths[$to], $login));
                }
            }
            if ($fields) {
                $path['fields'] = $fields;
            }
        }
        unset($path);

        // Linking rows through these tables decides who may do what, so a
        // general "every field" rule is never enough for them.
        $conf['guarded'] = array(Permissions::FOR_ROLES, Permissions::FOR_USERS);
        if (isset($login['roles']['through'])) {
            $conf['guarded'][] = strtolower($login['roles']['through']);
        }
        foreach ($paths as $path) {
            if (is_array($path['owner'] ?? null)) {
                $conf['guarded'][] = strtolower($path['owner']['through']);
            }
        }
        $conf['paths'] = $paths;
        return $conf;
    }

    /** [table => [constraint => [column, parent]], table => [unique column sets]] */
    private static function read(Connect $db): array
    {
        $keys = $uniques = $found = array();
        foreach ($db->rows('SELECT CONSTRAINT_NAME AS name, TABLE_NAME AS child, COLUMN_NAME AS col, ' .
            'REFERENCED_TABLE_NAME AS parent FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE ' .
            'WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ' .
            'ORDER BY TABLE_NAME, ORDINAL_POSITION, COLUMN_NAME') as $r) {
            $found[strtolower($r['child'])][$r['name']][] = array('column' => $r['col'],
                'parent' => strtolower($r['parent']));
        }
        foreach ($found as $table => $constraints) {
            foreach ($constraints as $name => $columns) {
                if (count($columns) === 1) { // links made of several columns are left alone
                    $keys[$table][$name] = $columns[0];
                }
            }
        }
        $indexes = array();
        foreach ($db->rows('SELECT TABLE_NAME AS t, INDEX_NAME AS i, COLUMN_NAME AS c ' .
            'FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0 ' .
            'ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX') as $r) {
            $indexes[strtolower($r['t'])][$r['i']][] = $r['c'];
        }
        foreach ($indexes as $table => $list) {
            $uniques[$table] = array_values($list);
        }
        return array($keys, $uniques);
    }

    private static function isJunction(Connect $db, string $table, array $foreign, array $uniques): bool
    {
        if (count($foreign) !== 2) {
            return false;
        }
        $pair = array_column(array_values($foreign), 'column');
        sort($pair);
        $isKey = false;
        foreach ($uniques as $columns) {
            sort($columns);
            $isKey = $isKey || $columns === $pair;
        }
        if (!$isKey) {
            return false;
        }
        foreach ($db->schema($table) as $col => $c) { // a link needs nothing but its two ends
            if (!in_array($col, $pair, true) && !$c['autoIncrement'] && !$c['hasDefault'] && !$c['nullable']) {
                return false;
            }
        }
        return true;
    }

    /** The column that names a row of a path. */
    private static function label(Connect $db, array $path, array $login): string
    {
        $schema = $db->schema($path['name']);
        if (isset($path['label'])) {
            return $path['label'];
        }
        $secret = array_merge((array)($path['hidden'] ?? array()), (array)($path['hashed'] ?? array()));
        if ($login && strcasecmp($login['table'], $path['name']) === 0) {
            $secret[] = $login['password'];
        }
        $usable = array_diff(array_keys($schema), $secret);
        foreach (array('name', 'title', 'username') as $wanted) {
            if (($found = arrayCheck($wanted, $usable)) !== null) {
                return $found;
            }
        }
        foreach ($usable as $col) {
            if (strpos($schema[$col]['type'], 'char') !== false) {
                return (string)$col;
            }
        }
        foreach ($schema as $col => $c) {
            if ($c['primary']) {
                return (string)$col;
            }
        }
        return (string)reset($usable);
    }
}
