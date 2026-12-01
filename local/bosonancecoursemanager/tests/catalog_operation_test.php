<?php
namespace local_bosonancecoursemanager;

use core_external\external_api;
use local_bosonancecoursemanager\external\catalog_operation as endpoint;

defined('MOODLE_INTERNAL') || die();

require_once(__DIR__ . '/../classes/catalog_operation.php');
require_once(__DIR__ . '/../classes/external/catalog_operation.php');

class catalog_operation_test extends \advanced_testcase {
    protected function setUp(): void {
        global $CFG, $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        set_config('enablecatalogoperations', 1, 'local_bosonancecoursemanager');
        // Also exercise upgrade from the previous release on older isolated test installations.
        if (!$DB->get_manager()->table_exists('local_bcm_catalog')) {
            require_once($CFG->libdir . '/upgradelib.php');
            require_once(__DIR__ . '/../db/upgrade.php');
            xmldb_local_bosonancecoursemanager_upgrade(2026113002);
        }
    }

    private function category(): array {
        return ['kind' => 'category', 'identity' => 'bosonance-category-test',
            'idnumber' => 'bosonance-category-test', 'name' => 'Catalog test',
            'parentid' => '', 'description' => '<p>Category description</p>'];
    }

    private function course(string $suffix = 'subject', string $role = 'subject'): array {
        return ['kind' => 'course', 'identity' => 'bosonance-course-' . $suffix,
            'idnumber' => 'bosonance-course-' . $suffix, 'shortname' => 'catalog-' . $suffix,
            'fullname' => 'Catalog ' . $suffix, 'categoryid' => 'bosonance-category-test',
            'role' => $role, 'exam' => 'neet-ug', 'language' => 'english', 'deliveryprofile' => 'online',
            'sourceset' => $role === 'subject' ? 'ncert' : '', 'curriculumclass' => $role === 'subject' ? 11 : null,
            'subject' => $role === 'subject' ? 'biology' : '',
            'summary' => '<p>Course description</p>', 'general' => '<p>General content</p>'];
    }

    private function call(array $data, bool $dryrun = true, string $hash = ''): array {
        return external_api::clean_returnvalue(endpoint::execute_returns(),
            endpoint::execute(json_encode($data, JSON_THROW_ON_ERROR), $dryrun, $hash));
    }

    private function apply(array $data): array {
        $preview = $this->call($data);
        return $this->call($data, false, $preview['planhash']);
    }

    private function links(): array {
        $this->apply($this->category());
        $source = $this->apply($this->course('hub', 'hub'));
        $target = $this->apply($this->course());
        set_config('enrol_plugins_enabled', 'manual,meta');
        return [$source['objectid'], $target['objectid'],
            ['kind' => 'link', 'sourceid' => 'bosonance-course-hub', 'targetid' => 'bosonance-course-subject']];
    }

    public function test_preview_create_and_exact_metadata_update_preserve_native_ids(): void {
        global $DB;
        $count = $DB->count_records('course_categories');
        $preview = $this->call($this->category());
        $this->assertSame('create', $preview['action']);
        $this->assertSame(0, $preview['objectid']);
        $this->assertSame($count, $DB->count_records('course_categories'));
        $category = $this->apply($this->category());
        $this->assertSame('keep', $this->call($this->category())['action']);
        $data = $this->course();
        $course = $this->apply($data);
        $id = $course['objectid'];
        $generalid = $DB->get_field('course_sections', 'id', ['course' => $id, 'section' => 0]);
        $this->assertSame('keep', $this->call($data)['action']);
        $this->assertSame('topics', $DB->get_field('course', 'format', ['id' => $id]));
        $this->assertEquals(0, $DB->get_field('course', 'visible', ['id' => $id]));
        $data['fullname'] = 'Updated catalog course';
        $data['shortname'] = 'updated-catalog';
        $data['summary'] = '<p>Updated description</p>';
        $data['general'] = '<p>Updated General</p>';
        $updated = $this->apply($data);
        $this->assertSame('update', $updated['action']);
        $this->assertSame($id, $updated['objectid']);
        $this->assertSame($data['summary'], $DB->get_field('course', 'summary', ['id' => $id]));
        $this->assertSame($data['general'], $DB->get_field('course_sections', 'summary', ['id' => $generalid]));
        $this->assertFalse($DB->record_exists('local_bcm_courses', ['courseid' => $id]));
        $catdata = $this->category();
        $catdata['description'] = '<p>Changed description</p>';
        $this->assertSame($category['objectid'], $this->apply($catdata)['objectid']);
        $this->assertSame($catdata['description'],
            $DB->get_field('course_categories', 'description', ['id' => $category['objectid']]));
    }

    public function test_stale_preview_does_not_update(): void {
        global $DB;
        $created = $this->apply($this->category());
        $data = $this->category();
        $data['description'] = 'Reviewed';
        $preview = $this->call($data);
        $DB->set_field('course_categories', 'description', 'Out of band', ['id' => $created['objectid']]);
        try {
            $this->call($data, false, $preview['planhash']);
            $this->fail('Stale apply accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('pilotstale', $e->errorcode);
        }
        $this->assertSame('Out of band',
            $DB->get_field('course_categories', 'description', ['id' => $created['objectid']]));
    }

    public function test_matching_native_idnumber_is_not_adopted(): void {
        $data = $this->category();
        $this->getDataGenerator()->create_category(['idnumber' => $data['idnumber'], 'name' => $data['name']]);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('catalogoperationconflict', 'local_bosonancecoursemanager'));
        $this->call($data);
    }

    public function test_role_metadata_cannot_be_relabelled(): void {
        $this->apply($this->category());
        $data = $this->course();
        $this->apply($data);
        foreach ([
            ['role' => 'hub', 'sourceset' => '', 'curriculumclass' => null, 'subject' => ''],
            ['sourceset' => 'syllabus'], ['curriculumclass' => 12], ['subject' => 'physics'],
        ] as $changes) {
            try {
                $this->call(array_replace($data, $changes));
                $this->fail('Existing role/selection provenance was relabelled');
            } catch (\moodle_exception $e) {
                $this->assertSame('catalogoperationconflict', $e->errorcode);
            }
        }
    }

    public function test_meta_direction_and_idempotence(): void {
        global $DB;
        [$source, $target, $data] = $this->links();
        $preview = $this->call($data);
        $this->assertFalse($DB->record_exists('enrol', ['enrol' => 'meta', 'courseid' => $target]));
        $created = $this->call($data, false, $preview['planhash']);
        $instance = $DB->get_record('enrol', ['id' => $created['objectid']], '*', MUST_EXIST);
        $this->assertEquals($target, $instance->courseid);
        $this->assertEquals($source, $instance->customint1);
        $this->assertSame('keep', $this->call($data)['action']);
        $this->assertSame($created['objectid'], $this->apply($data)['objectid']);
        $this->assertEquals(0, $DB->count_records('user_enrolments', ['enrolid' => $instance->id]));
    }

    public function test_exact_numeric_references_require_catalog_ownership(): void {
        global $DB;
        $categorydata = $this->category();
        $categorydata['parentid'] = 0;
        $category = $this->apply($categorydata);
        $source = $this->course('hub', 'hub');
        $source['categoryid'] = $category['objectid'];
        $sourceid = $this->apply($source)['objectid'];
        $targetid = $this->apply($this->course())['objectid'];
        set_config('enrol_plugins_enabled', 'manual,meta');
        $numeric = ['kind' => 'link', 'sourceid' => $sourceid, 'targetid' => $targetid];
        $created = $this->apply($numeric);
        $named = ['kind' => 'link', 'sourceid' => 'bosonance-course-hub',
            'targetid' => 'bosonance-course-subject'];
        $this->assertSame('keep', $this->call($named)['action']);
        $this->assertSame($created['objectid'], $this->call($named)['objectid']);
        $unmanaged = $this->getDataGenerator()->create_category();
        $data = $this->course('other');
        $data['categoryid'] = (int)$unmanaged->id;
        try {
            $this->call($data);
            $this->fail('Unmanaged numeric category was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('catalogoperationconflict', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('course', ['idnumber' => $data['idnumber']]));
    }

    public function test_unmanaged_reverse_edge_blocks_cycle(): void {
        global $DB;
        [$source, $target, $data] = $this->links();
        enrol_get_plugin('meta')->add_instance($DB->get_record('course', ['id' => $source]),
            ['customint1' => $target, 'customint2' => 0, 'status' => ENROL_INSTANCE_DISABLED]);
        $this->expectException(\moodle_exception::class);
        $this->call($data);
    }

    public function test_existing_unmanaged_meta_instance_is_not_adopted(): void {
        global $DB;
        [$source, $target, $data] = $this->links();
        $id = enrol_get_plugin('meta')->add_instance($DB->get_record('course', ['id' => $target]),
            ['customint1' => $source, 'customint2' => 0, 'status' => ENROL_INSTANCE_ENABLED]);
        try {
            $this->call($data);
            $this->fail('Unmanaged meta instance was adopted');
        } catch (\moodle_exception $e) {
            $this->assertSame('catalogoperationconflict', $e->errorcode);
        }
        $this->assertTrue($DB->record_exists('enrol', ['id' => $id]));
        $this->assertFalse($DB->record_exists('local_bcm_catalog', ['kind' => 'link']));
    }

    public function test_published_course_is_not_updated(): void {
        global $DB;
        $this->apply($this->category());
        $data = $this->course();
        $course = $this->apply($data);
        $DB->set_field('course', 'visible', 1, ['id' => $course['objectid']]);
        $this->expectException(\moodle_exception::class);
        $this->call($data);
    }

    public function test_catalog_hub_is_not_implicitly_accepted_by_content_guards(): void {
        $this->apply($this->category());
        $course = $this->apply($this->course('hub', 'hub'));
        $this->expectException(\moodle_exception::class);
        primary_chapter::guard_course($course['objectid']);
    }

    public function test_cross_language_link_is_rejected_server_side(): void {
        $this->apply($this->category());
        $this->apply($this->course('hub', 'hub'));
        $target = $this->course();
        $target['language'] = 'english-hindi';
        $this->apply($target);
        set_config('enrol_plugins_enabled', 'manual,meta');
        $this->expectException(\moodle_exception::class);
        $this->call(['kind' => 'link', 'sourceid' => 'bosonance-course-hub',
            'targetid' => 'bosonance-course-subject']);
    }

    public function test_enrolled_course_cannot_be_updated(): void {
        $this->apply($this->category());
        $data = $this->course();
        $course = $this->apply($data);
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course['objectid']);
        $this->expectException(\moodle_exception::class);
        $this->call($data);
    }

    public function test_invalid_language_combination_is_rejected(): void {
        $data = $this->course();
        $data['exam'] = 'wbjee';
        $data['language'] = 'english-hindi';
        $this->expectException(\moodle_exception::class);
        $this->call($data);
    }

    public function test_unknown_fields_are_not_ignored(): void {
        $data = $this->category();
        $data['objectid'] = '7';
        $this->expectException(\moodle_exception::class);
        $this->call($data);
    }

    public function test_disabled_writes_leave_preview_available(): void {
        global $DB;
        set_config('enablecatalogoperations', 0, 'local_bosonancecoursemanager');
        $data = $this->category();
        $preview = $this->call($data);
        $this->expectException(\moodle_exception::class);
        try {
            $this->call($data, false, $preview['planhash']);
        } finally {
            $this->assertFalse($DB->record_exists('local_bcm_catalog', ['identity' => $data['identity']]));
        }
    }

    public function test_non_admin_preview_is_rejected(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\moodle_exception::class);
        $this->call($this->category());
    }
}
