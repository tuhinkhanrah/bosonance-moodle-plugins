<?php
namespace local_bosonancecoursemanager;

use core_external\external_api;
use local_bosonancecoursemanager\external\catalog_entity_manage;
use local_bosonancecoursemanager\external\catalog_entity_snapshot;

defined('MOODLE_INTERNAL') || die();

class catalog_entity_test extends \advanced_testcase {
    private function fixture(): array {
        global $CFG;

        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        $category = $this->getDataGenerator()->create_category(['name' => 'CRUD fixture']);
        $course = $this->getDataGenerator()->create_course([
            'category' => $category->id, 'fullname' => 'CRUD course', 'shortname' => 'crud-course',
            'idnumber' => 'crud-course-id', 'visible' => 0,
        ]);
        return [$category, $course];
    }

    private function manage(string $entitytype, string $operation, int $entityid, string $expectedname,
            string $expectedidnumber, array $fields, bool $dryrun = true, string $hash = '',
            bool $confirm = false, bool $allowpopulated = false, bool $allowunmanaged = false): array {
        $fieldsjson = $operation === 'delete' ? '{}' : json_encode($fields, JSON_THROW_ON_ERROR);
        return external_api::clean_returnvalue(catalog_entity_manage::execute_returns(),
            catalog_entity_manage::execute(
                $entitytype, $operation, $entityid, $expectedname, $expectedidnumber,
                $fieldsjson, $dryrun, $hash, $confirm,
                $allowpopulated, $allowunmanaged
            ));
    }

    public function test_category_create_is_disabled_until_enabled_and_uses_a_fresh_plan(): void {
        global $DB;

        $this->fixture();
        $fields = ['name' => 'Created category', 'idnumber' => 'crud-created-category', 'visible' => 0];
        $preview = $this->manage('category', 'create', 0, '', '', $fields);
        $this->assertTrue($preview['dryrun']);
        $this->assertSame(0, $preview['entityid']);
        $this->assertFalse($DB->record_exists('course_categories', ['idnumber' => 'crud-created-category']));

        try {
            $this->manage('category', 'create', 0, '', '', $fields, false, $preview['planhash'], true);
            $this->fail('Writes must be disabled by default');
        } catch (\moodle_exception $exception) {
            $this->assertSame('catalogcruddisabled', $exception->errorcode);
        }
        set_config('enablecoursecategorycrud', 1, 'local_bosonancecoursemanager');
        try {
            $this->manage('category', 'create', 0, '', '', $fields, false, str_repeat('0', 64), true);
            $this->fail('A stale plan hash must be rejected');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $result = $this->manage('category', 'create', 0, '', '', $fields, false, $preview['planhash'], true);
        $this->assertFalse($result['dryrun']);
        $this->assertGreaterThan(0, $result['entityid']);
        $this->assertTrue($DB->record_exists('course_categories', ['id' => $result['entityid']]));
    }

    public function test_course_update_uses_core_api_and_identity_guard(): void {
        global $DB;

        [, $course] = $this->fixture();
        $fields = ['fullname' => 'Updated CRUD course', 'summary' => 'Updated through Moodle API'];
        $preview = $this->manage('course', 'update', (int)$course->id, $course->fullname, $course->idnumber, $fields);
        $this->assertSame('CRUD course', $DB->get_field('course', 'fullname', ['id' => $course->id]));
        set_config('enablecoursecategorycrud', 1, 'local_bosonancecoursemanager');
        $result = $this->manage(
            'course', 'update', (int)$course->id, $course->fullname, $course->idnumber,
            $fields, false, $preview['planhash'], true
        );
        $this->assertFalse($result['dryrun']);
        $this->assertSame('Updated CRUD course', $DB->get_field('course', 'fullname', ['id' => $course->id]));

        try {
            $this->manage('course', 'update', (int)$course->id, 'Stale name', $course->idnumber, $fields);
            $this->fail('Stale entity identity must be rejected');
        } catch (\moodle_exception $exception) {
            $this->assertSame('catalogcrudconflict', $exception->errorcode);
        }
    }

    public function test_category_update_uses_supported_fields(): void {
        global $DB;

        [$category] = $this->fixture();
        $fields = ['name' => 'Updated CRUD category', 'description' => 'Reviewed category description'];
        $preview = $this->manage(
            'category', 'update', (int)$category->id, $category->name, $category->idnumber, $fields
        );
        set_config('enablecoursecategorycrud', 1, 'local_bosonancecoursemanager');
        $result = $this->manage(
            'category', 'update', (int)$category->id, $category->name, $category->idnumber,
            $fields, false, $preview['planhash'], true
        );
        $this->assertFalse($result['dryrun']);
        $this->assertSame(
            'Updated CRUD category',
            $DB->get_field('course_categories', 'name', ['id' => $category->id])
        );
        $this->assertSame(
            'Reviewed category description',
            $DB->get_field('course_categories', 'description', ['id' => $category->id])
        );
    }

    public function test_internal_database_fields_are_not_writable(): void {
        [, $course] = $this->fixture();
        try {
            $this->manage(
                'course', 'update', (int)$course->id, $course->fullname, $course->idnumber, ['sortorder' => 1]
            );
            $this->fail('Computed course database fields must not be writable');
        } catch (\moodle_exception $exception) {
            $this->assertSame('catalogcrudinvalid', $exception->errorcode);
        }
    }

    public function test_course_create_uses_core_api_fields(): void {
        global $DB;

        [$category] = $this->fixture();
        $fields = [
            'fullname' => 'Created CRUD course', 'shortname' => 'created-crud-course',
            'categoryid' => (int)$category->id, 'idnumber' => 'created-crud-course-id', 'visible' => 0,
        ];
        $preview = $this->manage('course', 'create', 0, '', '', $fields);
        $this->assertSame(0, $preview['entityid']);
        $this->assertFalse($DB->record_exists('course', ['shortname' => 'created-crud-course']));
        set_config('enablecoursecategorycrud', 1, 'local_bosonancecoursemanager');
        $result = $this->manage('course', 'create', 0, '', '', $fields, false, $preview['planhash'], true);
        $this->assertGreaterThan(1, $result['entityid']);
        $this->assertSame('Created CRUD course', $DB->get_field('course', 'fullname', ['id' => $result['entityid']]));
        $this->assertSame('created-crud-course-id', $DB->get_field('course', 'idnumber', ['id' => $result['entityid']]));
    }

    public function test_category_deletion_refuses_nonempty_category(): void {
        [$category] = $this->fixture();
        try {
            $this->manage('category', 'delete', (int)$category->id, $category->name, $category->idnumber, []);
            $this->fail('A category containing a course must not be deleted');
        } catch (\moodle_exception $exception) {
            $this->assertSame('catalogcrudcategorynotempty', $exception->errorcode);
        }
    }

    public function test_empty_category_can_be_deleted_after_confirmation(): void {
        global $DB;

        $this->fixture();
        $category = $this->getDataGenerator()->create_category([
            'name' => 'Empty CRUD category', 'idnumber' => 'empty-crud-category',
        ]);
        $preview = $this->manage(
            'category', 'delete', (int)$category->id, $category->name, $category->idnumber, []
        );
        set_config('enablecoursecategorycrud', 1, 'local_bosonancecoursemanager');
        $result = $this->manage(
            'category', 'delete', (int)$category->id, $category->name, $category->idnumber,
            [], false, $preview['planhash'], true
        );
        $this->assertFalse($result['dryrun']);
        $this->assertFalse($DB->record_exists('course_categories', ['id' => $category->id]));
    }

    public function test_course_deletion_requires_unmanaged_and_populated_acknowledgements(): void {
        global $DB;

        [, $course] = $this->fixture();
        $this->getDataGenerator()->create_module('page', [
            'course' => $course->id, 'name' => 'Populated content',
        ]);
        try {
            $this->manage('course', 'delete', (int)$course->id, $course->fullname, $course->idnumber, []);
            $this->fail('Unmanaged course deletion must require explicit acknowledgement');
        } catch (\moodle_exception $exception) {
            $this->assertSame('catalogcrudunmanaged', $exception->errorcode);
        }
        $preview = $this->manage(
            'course', 'delete', (int)$course->id, $course->fullname, $course->idnumber, [], true, '', false, true, true
        );
        $this->assertTrue($preview['requiresacknowledgement']);
        $this->assertSame(1, $preview['modulecount']);
        set_config('enablecoursecategorycrud', 1, 'local_bosonancecoursemanager');

        $preview = $this->manage(
            'course', 'delete', (int)$course->id, $course->fullname, $course->idnumber, [], true, '', false, false, true
        );
        try {
            $this->manage(
                'course', 'delete', (int)$course->id, $course->fullname, $course->idnumber, [],
                false, $preview['planhash'], true, false, true
            );
            $this->fail('Populated course deletion must require acknowledgement');
        } catch (\moodle_exception $exception) {
            $this->assertSame('manageddeletepopulated', $exception->errorcode);
        }
        $preview = $this->manage(
            'course', 'delete', (int)$course->id, $course->fullname, $course->idnumber, [], true, '', false, true, true
        );
        $result = $this->manage(
            'course', 'delete', (int)$course->id, $course->fullname, $course->idnumber, [],
            false, $preview['planhash'], true, true, true
        );
        $this->assertFalse($result['dryrun']);
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
    }

    public function test_snapshot_returns_exact_entity_fields(): void {
        [, $course] = $this->fixture();
        $result = external_api::clean_returnvalue(catalog_entity_snapshot::execute_returns(),
            catalog_entity_snapshot::execute('course', (int)$course->id));
        $snapshot = json_decode($result['snapshotjson'], true, 32, JSON_THROW_ON_ERROR);
        $this->assertSame('course', $result['entitytype']);
        $this->assertSame((int)$course->id, $result['entityid']);
        $this->assertSame('CRUD course', $snapshot['record']['fullname']);
    }
}
