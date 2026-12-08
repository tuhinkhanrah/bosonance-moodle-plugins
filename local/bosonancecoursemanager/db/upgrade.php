<?php
defined('MOODLE_INTERNAL') || die();

function xmldb_local_bosonancecoursemanager_upgrade($oldversion): bool {
    global $DB;

    if ($oldversion < 2026112601) {
        $table = new xmldb_table('local_bcm_subjects');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('subjectkey', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
        $table->add_field('sectionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_key('sectionid', XMLDB_KEY_FOREIGN, ['sectionid'], 'course_sections', ['id']);
        $table->add_index('course-subject', XMLDB_INDEX_UNIQUE, ['courseid', 'subjectkey']);
        if (!$DB->get_manager()->table_exists($table)) {
            $DB->get_manager()->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026112601, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112602) {
        upgrade_plugin_savepoint(true, 2026112602, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112703) {
        $table = new xmldb_table('local_bcm_courses');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('identity', XMLDB_TYPE_CHAR, '200', null, XMLDB_NOTNULL);
        $table->add_field('idnumber', XMLDB_TYPE_CHAR, '43', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN_UNIQUE, ['courseid'], 'course', ['id']);
        $table->add_index('identity-unique', XMLDB_INDEX_UNIQUE, ['idnumber']);
        if (!$DB->get_manager()->table_exists($table)) {
            $DB->get_manager()->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026112703, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112704) {
        upgrade_plugin_savepoint(true, 2026112704, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112705) {
        upgrade_plugin_savepoint(true, 2026112705, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112800) {
        upgrade_plugin_savepoint(true, 2026112800, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112803) {
        $coursetable = new xmldb_table('local_bcm_courses');
        $ownership = new xmldb_field('ownership', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL, null, 'created');
        if (!$DB->get_manager()->field_exists($coursetable, $ownership)) {
            $DB->get_manager()->add_field($coursetable, $ownership);
        }
        $table = new xmldb_table('local_bcm_adoptions');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('nativeidnumber', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('categoryid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('categorypath', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN_UNIQUE, ['courseid'], 'course', ['id']);
        $table->add_key('categoryid', XMLDB_KEY_FOREIGN, ['categoryid'], 'course_categories', ['id']);
        if (!$DB->get_manager()->table_exists($table)) {
            $DB->get_manager()->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026112803, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112804) {
        upgrade_plugin_savepoint(true, 2026112804, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112805) {
        upgrade_plugin_savepoint(true, 2026112805, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112900) {
        upgrade_plugin_savepoint(true, 2026112900, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112901) {
        upgrade_plugin_savepoint(true, 2026112901, 'local', 'bosonancecoursemanager');
    }

    if ($oldversion < 2026112902) {
        upgrade_plugin_savepoint(true, 2026112902, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112903) {
        upgrade_plugin_savepoint(true, 2026112903, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112904) {
        upgrade_plugin_savepoint(true, 2026112904, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112905) {
        upgrade_plugin_savepoint(true, 2026112905, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026112906) {
        upgrade_plugin_savepoint(true, 2026112906, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026113000) {
        upgrade_plugin_savepoint(true, 2026113000, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026113001) {
        $table = new xmldb_table('local_bcm_modules');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('identity', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
        $table->add_field('nativeidnumber', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('nativeisnull', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('modname', XMLDB_TYPE_CHAR, '30', null, XMLDB_NOTNULL);
        $table->add_field('sectionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_key('cmid', XMLDB_KEY_FOREIGN, ['cmid'], 'course_modules', ['id']);
        $table->add_key('sectionid', XMLDB_KEY_FOREIGN, ['sectionid'], 'course_sections', ['id']);
        $table->add_index('course-identity', XMLDB_INDEX_UNIQUE, ['courseid', 'identity']);
        $table->add_index('course-module', XMLDB_INDEX_UNIQUE, ['courseid', 'cmid']);
        if (!$DB->get_manager()->table_exists($table)) {
            $DB->get_manager()->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026113001, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026113002) {
        upgrade_plugin_savepoint(true, 2026113002, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026113003) {
        $table = new xmldb_table('local_bcm_catalog');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('kind', XMLDB_TYPE_CHAR, '10', null, XMLDB_NOTNULL);
        $table->add_field('identity', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
        $table->add_field('objectid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('metadata', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('identity-unique', XMLDB_INDEX_UNIQUE, ['identity']);
        $table->add_index('kind-object', XMLDB_INDEX_UNIQUE, ['kind', 'objectid']);
        if (!$DB->get_manager()->table_exists($table)) {
            $DB->get_manager()->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026113003, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026113004) {
        upgrade_plugin_savepoint(true, 2026113004, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026120100) {
        $table = new xmldb_table('local_bcm_chapters');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('identity', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL);
        $table->add_field('sectionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_key('sectionid', XMLDB_KEY_FOREIGN, ['sectionid'], 'course_sections', ['id']);
        $table->add_index('course-identity', XMLDB_INDEX_UNIQUE, ['courseid', 'identity']);
        $table->add_index('course-section', XMLDB_INDEX_UNIQUE, ['courseid', 'sectionid']);
        if (!$DB->get_manager()->table_exists($table)) {
            $DB->get_manager()->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026120100, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026120101) {
        upgrade_plugin_savepoint(true, 2026120101, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026120102) {
        upgrade_plugin_savepoint(true, 2026120102, 'local', 'bosonancecoursemanager');
    }
    if ($oldversion < 2026120800) {
        upgrade_plugin_savepoint(true, 2026120800, 'local', 'bosonancecoursemanager');
    }
    return true;
}
