<?php

/**
 * One configured path as seen by the current caller.
 *
 * A path is one main table, plus "fields" that live in other tables:
 *  - many:   linked through a relation table (product <-> category)
 *  - child:  a value in a table that cannot exist without this one (price)
 *  - one:    a column holding the id of another path, shown by its name
 * The caller sees them all as ordinary fields of one row, and permission
 * rules name them like ordinary fields.
 */
class Resource
{
    public string $path;
    public string $table;
    public array $conf;
    /** Real columns and relation fields: name => details. */
    public array $schema;
    /** Fields readable on every returned row; only these filter and sort. */
    public array $columns = array();
    /** Fields readable on the caller's own rows only. */
    public array $masked = array();
    /** True when the caller only gets to see their own rows. */
    public bool $readOwnOnly = false;
    public ?string $idCol = null;
    /** 'many' and 'child' fields: name => settings. */
    public array $relations = array();
    /** Columns holding another path's id: column => settings. */
    public array $links = array();
    /** Columns whose values are stored as password hashes. */
    public array $hashed = array();
    /** Column, or relation table, telling whose row it is. */
    public $owner = null;

    private Auth $auth;
    private Permissions $permissions;
    private Connect $connect;
    /** Fields that hand out roles or ownership; never covered by a general rule. */
    private array $grants = array();
    /** Relation tables whose links decide who may do what. */
    private array $guarded = array();

    public function __construct(string $path, array $conf, array $paths, array $login, Connect $connect,
        Auth $auth, Permissions $permissions, array $guarded = array())
    {
        $this->path = $path;
        $this->conf = $conf;
        $this->auth = $auth;
        $this->permissions = $permissions;
        $this->connect = $connect;
        $this->guarded = $guarded;
        $this->table = $conf['name'];
        $this->schema = $connect->schema($this->table);

        $hidden = (array)($conf['hidden'] ?? array());
        $this->hashed = (array)($conf['hashed'] ?? array());
        if ($login && strcasecmp($login['table'], $this->table) === 0) {
            // Safe defaults for the users table, even if nothing is configured.
            $hidden[] = $login['password'];
            $this->hashed[] = $login['password'];
        }

        $primary = array_keys(array_filter($this->schema, function ($c) {
            return $c['primary'];
        }));
        if (isset($conf['key'])) {
            $this->idCol = arrayCheck($conf['key'], array_keys($this->schema));
        } elseif (count($primary) === 1) {
            $this->idCol = $primary[0];
        } elseif (!$primary) {
            $this->idCol = arrayCheck('id', array_keys($this->schema));
        } // a key made of several columns cannot be addressed by one id

        foreach ((array)($conf['fields'] ?? array()) as $name => $rel) {
            $this->addField((string)$name, $rel, $paths, $login);
        }
        $this->owner = $this->findOwner($conf['owner'] ?? null);

        $all = $own = array();
        foreach (array_diff(array_map('strval', array_keys($this->schema)), $hidden) as $col) {
            $scope = $this->scope('select', $col);
            $rel = $this->relations[$col] ?? null;
            if ($rel && $rel['type'] === 'many'
                && $permissions->scope((string)$rel['to'], $rel['label'], 'select') !== 'all'
                && !$this->namesVisible($rel, $scope)) {
                $scope = 'no';
            }
            if ($scope === 'all') {
                $all[] = $col;
            } elseif ($scope === 'own') {
                $own[] = $col;
            }
        }
        if ($all) {
            $this->columns = $all;
            $this->masked = $own;
        } else {
            $this->columns = $own;
            $this->readOwnOnly = (bool)$own;
        }
    }

    /** Own rows of this path linking to own-only names, e.g. my own roles. */
    private function namesVisible(array $rel, string $scope): bool
    {
        return $scope === 'own'
            && $this->permissions->scope((string)$rel['to'], $rel['label'], 'select') !== 'no';
    }

    private function misconfigured(string $why): ApiException
    {
        error_log("[MySQL-JSONify] Path '{$this->path}': $why");
        return new ApiException('Server is not configured correctly', 500);
    }

    private function addField(string $name, array $rel, array $paths, array $login): void
    {
        $type = $rel['type'] ?? '';
        if ($type === 'one' || $type === 'many') {
            $target = $paths[$rel['to'] ?? ''] ?? null;
            if (!$target) {
                throw $this->misconfigured("field '$name' points to an unknown path");
            }
            $rel['table'] = $target['name'];
            $rel['id'] = $this->primaryOf($rel['table']);
            if ($login && strcasecmp($login['table'], $rel['table']) === 0
                && strcasecmp($login['password'], $rel['label']) === 0) {
                throw $this->misconfigured("field '$name' would show passwords");
            }
        }
        if ($type === 'one') {
            if (!isset($this->schema[$name])) {
                throw $this->misconfigured("column '$name' does not exist");
            }
            $this->links[$name] = $rel;
            return;
        }
        if (($type !== 'many' && $type !== 'child') || isset($this->schema[$name]) || $this->idCol === null) {
            throw $this->misconfigured("field '$name' has a wrong type, a taken name, or the table has no id");
        }
        $column = array('name' => $name, 'type' => 'list', 'nullable' => false, 'hasDefault' => true,
            'primary' => false, 'autoIncrement' => false, 'generated' => false, 'maxLength' => null, 'options' => null);
        if ($type === 'child') {
            $child = $this->connect->schema($rel['table']);
            $column = array('name' => $name, 'nullable' => true) + $child[$rel['value']] + $column;
            $column['primary'] = false;
        } elseif (in_array(strtolower($rel['through']), $this->guarded, true)) {
            $this->grants[] = $name;
        }
        $this->schema[$name] = $column;
        $this->relations[$name] = $rel;
    }

    private function primaryOf(string $table): string
    {
        foreach ($this->connect->schema($table) as $name => $c) {
            if ($c['primary']) {
                return (string)$name;
            }
        }
        return 'id';
    }

    private function findOwner($owner)
    {
        if ($owner === null) {
            return null;
        }
        if (is_array($owner)) {
            $this->connect->schema($owner['through']);
            if ($this->idCol === null) {
                throw $this->misconfigured('an owner relation needs an id column');
            }
            return $owner;
        }
        $col = arrayCheck($owner, array_keys($this->schema));
        if ($col === null) {
            throw $this->misconfigured('owner column does not exist');
        }
        return $col;
    }

    /** True for fields that say whose the row is. */
    private function isOwnerField(string $col): bool
    {
        if (is_array($this->owner)) {
            return ($this->relations[$col]['through'] ?? null) === $this->owner['through'];
        }
        return $col === $this->owner;
    }

    /** 'no', 'own' or 'all' for one action on one field ('*' for deleting). */
    public function scope(string $op, string $col = '*'): string
    {
        // Nobody becomes an administrator through an "every field" rule.
        $strict = in_array($col, $this->grants, true) && ($op === 'insert' || $op === 'update');
        $scope = $this->permissions->scope($this->path, $col, $op, $strict);
        if ($scope === 'own') {
            $impossible = $this->owner === null || $this->auth->userId === null
                // A new row cannot be "yours" when the database picks its owner id.
                || ($op === 'insert' && $this->owner === $this->idCol)
                // Changing your own roles is never an "own row" matter.
                || $strict;
            return $impossible ? 'no' : 'own';
        }
        return $scope;
    }

    /** Fields this caller may set when inserting or updating: name => scope. */
    public function writable(string $op): array
    {
        $out = array();
        if (!empty($this->conf['readonly'])) {
            return $out;
        }
        foreach ($this->schema as $name => $c) {
            $name = (string)$name;
            $isId = $name === $this->idCol;
            if ($c['generated'] || ($isId && ($op === 'update' || $c['autoIncrement']))) {
                continue;
            }
            $scope = $this->scope($op, $name);
            // Rows cannot be handed to somebody else without the right to do so on all rows.
            if ($scope === 'no' || ($scope !== 'all' && $this->isOwnerField($name))) {
                continue;
            }
            $out[$name] = $scope;
        }
        return $out;
    }

    public function allows(string $op): bool
    {
        if ($op === 'select') {
            return (bool)$this->columns;
        }
        if (!empty($this->conf['readonly'])) {
            return false;
        }
        return $op === 'delete' ? $this->scope('delete') !== 'no' : (bool)$this->writable($op);
    }

    public function requirePermission(string $op): void
    {
        if (!$this->allows($op)) {
            throw $this->auth->identified
                ? new ApiException("You are not allowed to $op here", 403)
                : new ApiException('Please log in first', 401, array('WWW-Authenticate: Bearer'));
        }
    }

    /** A new row is marked as the caller's own, unless they may choose. */
    public function fillsOwner(): bool
    {
        if ($this->owner === null || $this->auth->userId === null || $this->owner === $this->idCol) {
            return false;
        }
        foreach (array_keys($this->schema) as $name) {
            if ($this->isOwnerField((string)$name) && $this->scope('insert', (string)$name) === 'all') {
                return false;
            }
        }
        return true;
    }

    /** Order used when the request names none. */
    public function defaultOrder(): string
    {
        $order = (string)($this->conf['order'] ?? '');
        $column = explode(',', $order)[0];
        return $order !== '' && in_array($column, $this->columns, true) ? $order : '';
    }

    public function userId()
    {
        return $this->auth->userId;
    }

    /** SQL that is true when row `v` belongs to the caller (one `?`). */
    public function ownCondition(): string
    {
        if (!is_array($this->owner)) {
            return 'v.' . backTick($this->owner) . ' = ?';
        }
        return 'EXISTS (SELECT 1 FROM ' . backTick($this->owner['through']) . ' o WHERE o.' .
            backTick($this->owner['here']) . ' = v.' . backTick($this->idCol) . ' AND o.' .
            backTick($this->owner['user']) . ' = ?)';
    }

    /**
     * The table as `v`, with every relation field added as a column so that
     * filtering, sorting and searching work on it like on any other.
     */
    public function source(): string
    {
        if (!$this->relations) {
            return backTick($this->table) . ' AS v';
        }
        $id = 't.' . backTick($this->idCol);
        $extra = array();
        foreach ($this->relations as $name => $rel) {
            if ($rel['type'] === 'child') {
                $extra[] = '(SELECT c.' . backTick($rel['value']) . ' FROM ' . backTick($rel['table']) .
                    ' c WHERE c.' . backTick($rel['here']) . " = $id LIMIT 1) AS " . backTick($name);
            } else {
                $extra[] = '(SELECT GROUP_CONCAT(x.' . backTick($rel['label']) . ' ORDER BY x.' .
                    backTick($rel['label']) . " SEPARATOR ',') FROM " . backTick($rel['through']) . ' j JOIN ' .
                    backTick($rel['table']) . ' x ON x.' . backTick($rel['id']) . ' = j.' . backTick($rel['there']) .
                    ' WHERE j.' . backTick($rel['here']) . " = $id) AS " . backTick($name);
            }
        }
        return '(SELECT t.*, ' . implode(', ', $extra) . ' FROM ' . backTick($this->table) . ' t) AS v';
    }

    /** Fields that hold a list of names. */
    public function lists(): array
    {
        return array_keys(array_filter($this->relations, function ($rel) {
            return $rel['type'] === 'many';
        }));
    }

    /** Validate an id; MySQL would otherwise read "5abc" as 5. */
    public function id($value): string
    {
        if ($this->idCol === null) {
            throw new ApiException('This table has no single id column');
        }
        if (!is_scalar($value) || (string)$value === '') {
            throw new ApiException('Invalid id');
        }
        $value = (string)$value;
        if (strpos($this->schema[$this->idCol]['type'], 'int') !== false
            && !preg_match('/^-?\d+$/', $value)) {
            throw new ApiException('Invalid id');
        }
        return $value;
    }
}
