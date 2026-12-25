<?php

/**
 * The permission rules that apply to one caller. A rule (permissions)
 * belongs to one field of one section, and is given to roles and users through
 * relation tables. For each action it says: 'no', 'own'
 * (only on the caller's own rows) or 'all'. NULL means "this rule does not
 * say", so a less specific rule decides. Nothing is allowed without a rule.
 *
 * The roles named 'everyone' and 'logged_in' are given to callers
 * automatically. The most
 * specific wins: who (user, role, logged_in, everyone), then a named path over
 * '*', then a named field over '*'. Somebody with several roles gets what the
 * most generous of them allows.
 */
class Permissions
{
    public const ACTIONS = array('select', 'insert', 'update', 'delete');
    public const FOR_ROLES = 'role_permissions';
    public const FOR_USERS = 'user_permissions';
    private const STRENGTH = array('no' => 0, 'own' => 1, 'all' => 2);

    /** Rules of this caller: array(rank, subject, path, field, row). */
    private array $rules = array();

    public function __construct(Connect $db, string $table, array $roleTable, $userId, array $roles, bool $loggedIn)
    {
        $db->schema($table); // fails clearly when the table is missing

        $names = array('everyone' => 1);
        if ($loggedIn) {
            $names['logged_in'] = 2;
        }
        foreach ($roles as $role) {
            $role = strtolower((string)$role);
            if ($role !== '' && $role !== 'everyone' && $role !== 'logged_in') {
                $names[$role] = 3;
            }
        }

        foreach (array(Catalog::RESOURCES, Catalog::FIELDS, self::FOR_ROLES, self::FOR_USERS) as $needed) {
            $db->schema($needed);
        }
        $name = backTick($roleTable['name'] ?? 'name');
        $what = 's.name AS resource, f.name AS field, p.can_select, p.can_insert, p.can_update, p.can_delete';
        $from = ' FROM ' . backTick($table) . ' p JOIN ' . Catalog::FIELDS . ' f ON f.id = p.field_id JOIN ' .
            Catalog::RESOURCES . ' s ON s.id = f.resource_id';

        $sql = "SELECT r.$name AS subject, 0 AS personal, $what$from JOIN " . self::FOR_ROLES .
            ' g ON g.permission_id = p.id JOIN ' . backTick($roleTable['table'] ?? 'roles') .
            " r ON r.`id` = g.role_id WHERE r.$name IN (" . implode(', ', array_fill(0, count($names), '?')) . ')';
        $params = array_map('strval', array_keys($names));
        if ($userId !== null) {
            $sql .= " UNION ALL SELECT '', 1, $what$from JOIN " . self::FOR_USERS .
                ' g ON g.permission_id = p.id WHERE g.user_id = ?';
            $params[] = (string)$userId;
        }

        foreach ($db->rows($sql, $params) as $row) {
            $subject = strtolower((string)$row['subject']);
            $rank = $row['personal'] ? 4 : ($names[$subject] ?? 0);
            if ($rank > 0) {
                $this->rules[] = array($rank, $subject, strtolower($row['resource']), strtolower($row['field']), $row);
            }
        }
    }

    /**
     * 'no', 'own' or 'all'. With $field '*' only whole-path rules are looked at
     * (used for deleting). With $strict, a "every field of this path" rule is
     * not enough: the field has to be named, or the path has to be '*'.
     */
    public function scope(string $path, string $field, string $action, bool $strict = false): string
    {
        $path = strtolower($path);
        $field = strtolower($field);
        $found = array(); // rank => subject => array(weight, scope)
        foreach ($this->rules as list($rank, $subject, $rulePath, $ruleField, $row)) {
            if (($rulePath !== '*' && $rulePath !== $path) || ($ruleField !== '*' && $ruleField !== $field)
                || ($strict && $ruleField === '*' && $rulePath !== '*')) {
                continue;
            }
            $value = $row['can_' . $action] ?? null;
            if ($value === null) {
                continue;
            }
            $value = isset(self::STRENGTH[$value]) ? $value : 'no';
            $weight = ($rulePath === '*' ? 0 : 2) + ($ruleField === '*' ? 0 : 1);
            $old = $found[$rank][$subject] ?? null;
            // Two equally specific rules about the same role: the stricter one counts.
            if (!$old || $weight > $old[0]
                || ($weight === $old[0] && self::STRENGTH[$value] < self::STRENGTH[$old[1]])) {
                $found[$rank][$subject] = array($weight, $value);
            }
        }
        if (!$found) {
            return 'no';
        }
        $scope = 'no';
        foreach ($found[max(array_keys($found))] as list(, $value)) {
            if (self::STRENGTH[$value] > self::STRENGTH[$scope]) {
                $scope = $value;
            }
        }
        return $scope;
    }
}
