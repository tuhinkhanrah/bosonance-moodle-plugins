<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class module_schema_upgrade_test extends \advanced_testcase {
    public function test_upgrade_creates_module_mapping_schema(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        $table = new \xmldb_table('local_bcm_modules');
        $DB->get_manager()->drop_table($table);
        set_config('version', 2026113000, 'local_bosonancecoursemanager');
        require_once($CFG->libdir . '/upgradelib.php');
        require_once($CFG->dirroot . '/local/bosonancecoursemanager/db/upgrade.php');
        $this->assertTrue(xmldb_local_bosonancecoursemanager_upgrade(2026113000));
        $this->assertTrue($DB->get_manager()->table_exists($table));
        $this->assertTrue($DB->get_manager()->field_exists($table, new \xmldb_field('nativeisnull')));
        $this->assertTrue($DB->get_manager()->index_exists(
            $table, new \xmldb_index('course-identity', XMLDB_INDEX_UNIQUE, ['courseid', 'identity'])));
    }
}
