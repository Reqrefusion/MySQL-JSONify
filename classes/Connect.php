<?php

/** Thin PDO wrapper: prepared statements only, errors logged and not shown. */
class Connect
{
    private PDO $db;
    private array $schemas = array();

    public function __construct(array $conf)
    {
        $dsn = 'mysql:host=' . $conf['host'] . ';dbname=' . $conf['dbname'] . ';charset=utf8mb4';
        if (!empty($conf['port'])) {
            $dsn .= ';port=' . (int)$conf['port'];
        }
        // Report rows matched, not rows changed: saving identical values is
        // then distinguishable from "no such row".
        $foundRows = class_exists('Pdo\\Mysql')
            ? constant('Pdo\\Mysql::ATTR_FOUND_ROWS') : constant('PDO::MYSQL_ATTR_FOUND_ROWS');
        try {
            $this->db = new PDO($dsn, $conf['username'], $conf['password'], array(
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                $foundRows => true,
            ));
        } catch (PDOException $e) {
            error_log('[MySQL-JSONify] DB connection failed: ' . $e->getMessage());
            throw new ApiException('Service temporarily unavailable', 503);
        }
    }

    private function run(string $sql, array $params): PDOStatement
    {
        try {
            $stmt = $this->db->prepare($sql);
            foreach (array_values($params) as $i => $value) {
                $type = is_int($value) ? PDO::PARAM_INT : ($value === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
                $stmt->bindValue($i + 1, is_bool($value) ? (string)(int)$value : $value, $type);
            }
            $stmt->execute();
            return $stmt;
        } catch (PDOException $e) {
            throw $this->translate($e);
        }
    }

    /** Turn common data errors into useful 4xx answers without leaking SQL. */
    private function translate(PDOException $e): Exception
    {
        $code = (int)($e->errorInfo[1] ?? 0);
        $known = array(
            1062 => array('A row with this unique value already exists', 409),
            1451 => array('Other rows still refer to this row', 409),
            1452 => array('A referenced row does not exist', 409),
            1048 => array('A required field is empty', 400),
            1364 => array('A required field is missing', 400),
            1406 => array('A value is too long', 400),
            1264 => array('A number is out of range', 400),
            1265 => array('A value has the wrong format', 400),
            1292 => array('A value has the wrong format', 400),
            1366 => array('A value has the wrong format', 400),
            4025 => array('A value is not allowed by the table rules', 400),
            3819 => array('A value is not allowed by the table rules', 400),
        );
        if (isset($known[$code])) {
            return new ApiException($known[$code][0], $known[$code][1]);
        }
        error_log('[MySQL-JSONify] Query failed: ' . $e->getMessage());
        return new ApiException('Database error', 500);
    }

    public function rows(string $sql, array $params = array()): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function row(string $sql, array $params = array()): ?array
    {
        return $this->run($sql, $params)->fetch() ?: null;
    }

    public function count(string $sql, array $params = array()): int
    {
        return (int)$this->run($sql, $params)->fetchColumn();
    }

    /** Run a write and return the number of matched rows. */
    public function write(string $sql, array $params = array()): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /** Run several writes that must all happen or none. */
    public function transaction(callable $work)
    {
        if ($this->db->inTransaction()) {
            return $work();
        }
        $this->db->beginTransaction();
        try {
            $result = $work();
            $this->db->commit();
            return $result;
        } catch (Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    public function lastInsertId(): string
    {
        return (string)$this->db->lastInsertId();
    }

    /** Column details keyed by column name. */
    public function schema(string $table): array
    {
        if (!isset($this->schemas[$table])) {
            $columns = array();
            foreach ($this->rows(
                'SELECT COLUMN_NAME AS name, DATA_TYPE AS type, IS_NULLABLE AS nullable, ' .
                'COLUMN_DEFAULT AS def, COLUMN_KEY AS keytype, EXTRA AS extra, ' .
                'CHARACTER_MAXIMUM_LENGTH AS maxlen, COLUMN_TYPE AS fulltype FROM INFORMATION_SCHEMA.COLUMNS ' .
                'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
                array($table)) as $c) {
                $columns[$c['name']] = array(
                    'name' => $c['name'],
                    'type' => strtolower($c['type']),
                    'nullable' => $c['nullable'] === 'YES',
                    'hasDefault' => $c['def'] !== null,
                    'primary' => $c['keytype'] === 'PRI',
                    'autoIncrement' => stripos($c['extra'], 'auto_increment') !== false,
                    'generated' => preg_match('/(VIRTUAL|STORED|PERSISTENT)/i', $c['extra']) === 1,
                    'maxLength' => $c['maxlen'] === null ? null : (int)$c['maxlen'],
                    // The choices of an ENUM column, for the admin screen.
                    'options' => strtolower($c['type']) === 'enum'
                        ? str_getcsv(substr($c['fulltype'], 5, -1), ',', "'", '') : null,
                );
            }
            if (!$columns) {
                error_log("[MySQL-JSONify] Configured table '$table' does not exist");
                throw new ApiException('Server is not configured correctly', 500);
            }
            $this->schemas[$table] = $columns;
        }
        return $this->schemas[$table];
    }
}
