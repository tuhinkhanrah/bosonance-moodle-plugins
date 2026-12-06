<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_qtype_bsconditional_upgrade($oldversion) {
    global $DB;

    if ($oldversion < 2026120600) {
        $table = new xmldb_table('qtype_bsconditional_options');
        $field = new xmldb_field('exactonly', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'wrongfraction');
        $dbman = $DB->get_manager();
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026120600, 'qtype', 'bsconditional');
    }
    if ($oldversion < 2026120601) {
        $table = new xmldb_table('qtype_bsconditional_options');
        $field = new xmldb_field('acceptedsets', XMLDB_TYPE_TEXT, null, null, null, null, null, 'exactonly');
        $dbman = $DB->get_manager();
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026120601, 'qtype', 'bsconditional');
    }
    return true;
}
