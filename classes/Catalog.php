<?php

/**
 * Keeps the list of sections (paths) and their fields in the database, so that
 * permission rules point at real rows instead of typed names, and the admin
 * screen can offer them to choose from. Entries are only ever added.
 */
class Catalog
{
    public const RESOURCES = 'resources';
    public const FIELDS = 'fields';

    /** @param array $paths as expanded by Relations, so relation fields are known */
    public static function sync(array $paths, Connect $db): void
    {
        $wanted = array('*.*' => array('*', '*'));
        foreach ($paths as $name => $path) {
            $fields = array_merge(array('*'), array_keys($db->schema($path['name'])),
                array_keys((array)($path['fields'] ?? array())));
            foreach ($fields as $field) {
                $wanted["$name.$field"] = array((string)$name, (string)$field);
            }
        }
        $known = array_flip(array_column($db->rows('SELECT label FROM ' . self::FIELDS), 'label'));
        foreach (array_diff_key($wanted, $known) as $label => list($resource, $field)) {
            $db->write('INSERT IGNORE INTO ' . self::RESOURCES . ' (name) VALUES (?)', array($resource));
            $db->write('INSERT IGNORE INTO ' . self::FIELDS . ' (resource_id, name, label) ' .
                'SELECT id, ?, ? FROM ' . self::RESOURCES . ' WHERE name = ?', array($field, $label, $resource));
        }
    }
}
