<?php
namespace local_bosonancecoursemanager;

use core_external\external_api;
use local_bosonancecoursemanager\external\inspect_managed;
use local_bosonancecoursemanager\external\module_adoption as endpoint;
use local_bosonancecoursemanager\external\module_unadoption;

defined('MOODLE_INTERNAL') || die();

class module_adoption_test extends \advanced_testcase {
    private function fixture(): array {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        require_once($CFG->dirroot . '/course/lib.php');
        $identity = 'neet-ug:ncert:class11:english';
        $courseidnumber = 'bcm:course:' . substr(hash('sha256', $identity), 0, 32);
        $course = $this->getDataGenerator()->create_course([
            'idnumber' => $courseidnumber, 'visible' => 0, 'format' => 'topics',
        ]);
        $DB->insert_record('local_bcm_courses', (object)[
            'courseid' => $course->id, 'identity' => $identity, 'idnumber' => $courseidnumber,
        ]);
        $section = course_create_section($course);
        course_update_section($course, $section, ['name' => 'Physics', 'visible' => 0]);
        $DB->insert_record('local_bcm_subjects', (object)[
            'courseid' => $course->id, 'sectionid' => $section->id, 'subjectkey' => 'physics',
        ]);
        $chapterid = 'neet-ug:ncert:class11:physics:keph101';
        $chapteridentity = 'bcm:chapter:' . substr(hash('sha256', $chapterid . ':english'), 0, 32);
        $resourceidentity = 'bcm:tutorial:' . substr(hash('sha256', $chapterid . ':english:html'), 0, 32);
        $chapter = $this->getDataGenerator()->create_module('subsection', [
            'course' => $course->id, 'section' => $section->section, 'name' => 'Chapter',
            'visible' => 0, 'idnumber' => 'legacy-chapter',
        ]);
        $childinfo = get_fast_modinfo($course)->get_section_info_by_component('mod_subsection', $chapter->id);
        $child = $DB->get_record('course_sections', ['id' => $childinfo->id], '*', MUST_EXIST);
        course_update_section($course, $child, ['name' => 'Chapter', 'visible' => 0]);
        $resource = $this->getDataGenerator()->create_module('resource', [
            'course' => $course->id, 'section' => $child->section, 'name' => 'Chapter (HTML)',
            'visible' => 0, 'idnumber' => 'legacy-resource',
        ]);
        return [$course, $identity, $chapterid, $chapteridentity, $resourceidentity, $chapter, $resource];
    }

    private function params($course, string $courseidentity, string $identity, int $cmid,
            string $modname, string $parent): array {
        $snapshot = inspect_managed::execute((int)$course->id);
        return [(int)$course->id, $courseidentity, str_repeat('a', 64), $identity, $cmid,
            $modname, $parent, $snapshot['snapshotsha256']];
    }

    public function test_mapping_and_guarded_resource_update_preserve_native_ids(): void {
        global $DB;
        [$course, $identity, $chapterid, $chapteridentity, $resourceidentity, $chapter, $resource] = $this->fixture();
        set_config('enablemoduleadoption', 1, 'local_bosonancecoursemanager');
        set_config('enableprimarycontent', 1, 'local_bosonancecoursemanager');
        $params = $this->params($course, $identity, $chapteridentity, (int)$chapter->cmid, 'subsection', 'physics');
        $preview = external_api::clean_returnvalue(endpoint::execute_returns(), endpoint::execute(...$params));
        $this->assertSame('adopt', $preview['action']);
        $result = endpoint::execute(...array_merge($params, [false, $preview['planhash'], true]));
        $this->assertSame('legacy-chapter', $result['nativeidnumber']);
        $legacyquizidentity = 'bcm:quiz:' . substr(hash('sha256', $chapterid . ':english'), 0, 32);
        $chapterpreview = primary_chapter::run((int)$course->id, str_repeat('a', 64), $chapterid, 'Chapter',
            $chapteridentity, $legacyquizidentity, true, '', false);
        $this->assertSame((int)$chapter->cmid, $chapterpreview['chaptercmid']);
        $this->assertSame('create', $chapterpreview['action']);
        $params = $this->params($course, $identity, $resourceidentity, (int)$resource->cmid, 'resource', $chapteridentity);
        $preview = endpoint::execute(...$params);
        endpoint::execute(...array_merge($params, [false, $preview['planhash'], true]));
        $this->assertSame('legacy-chapter', $DB->get_field('course_modules', 'idnumber', ['id' => $chapter->cmid]));
        $this->assertSame('legacy-resource', $DB->get_field('course_modules', 'idnumber', ['id' => $resource->cmid]));
        $observed = external_api::clean_returnvalue(inspect_managed::execute_returns(),
            inspect_managed::execute((int)$course->id));
        $observedmodules = array_column($observed['modules'], null, 'id');
        $this->assertSame($chapteridentity, $observedmodules[$chapter->cmid]['managedidentity']);
        $this->assertSame($resourceidentity, $observedmodules[$resource->cmid]['managedidentity']);
        $this->assertSame('legacy-resource', $observedmodules[$resource->cmid]['idnumber']);
        try {
            module_unadoption::execute((int)$course->id, $identity, $course->idnumber, $chapteridentity,
                (int)$chapter->cmid, 'legacy-chapter');
            $this->fail('Dependent activities must be unmapped before their chapter');
        } catch (\moodle_exception $exception) {
            $this->assertSame('moduleunmapchildren', $exception->errorcode);
        }

        $content = '<html>Reviewed replacement</html>';
        $update = [(int)$course->id, (int)$chapter->cmid, $chapterid, 'Chapter', 'html', $resourceidentity,
            'tutorial.html', base64_encode($content), hash('sha256', $content)];
        $preview = primary_resource::run(...array_merge($update, [true, '', false]));
        $this->assertSame('update', $preview['action']);
        try {
            primary_resource::run(...array_merge($update, [false, $preview['planhash'], false]));
            $this->fail('Existing resources require explicit update approval');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primaryresourceupdatedisabled', $exception->errorcode);
        }
        $result = primary_resource::run(...array_merge($update, [false, $preview['planhash'], true]));
        $this->assertSame((int)$resource->cmid, $result['resourcecmid']);
        $files = get_file_storage()->get_area_files(\context_module::instance($resource->cmid)->id,
            'mod_resource', 'content', 0, 'id', false);
        $this->assertCount(1, $files);
        $this->assertSame($content, reset($files)->get_content());
        $this->assertSame('legacy-resource', $DB->get_field('course_modules', 'idnumber', ['id' => $resource->cmid]));
        $unmap = [(int)$course->id, $identity, $course->idnumber, $resourceidentity,
            (int)$resource->cmid, 'legacy-resource'];
        $preview = module_unadoption::execute(...$unmap);
        $DB->set_field('course_modules', 'idnumber', 'changed-by-admin', ['id' => $resource->cmid]);
        try {
            module_unadoption::execute(...array_merge($unmap, [false, $preview['planhash'], true]));
            $this->fail('A changed module must invalidate unmapping preview');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $preview = external_api::clean_returnvalue(module_unadoption::execute_returns(),
            module_unadoption::execute(...$unmap));
        module_unadoption::execute(...array_merge($unmap, [false, $preview['planhash'], true]));
        $this->assertFalse($DB->record_exists('local_bcm_modules', ['courseid' => $course->id,
            'identity' => $resourceidentity]));
        $this->assertSame('changed-by-admin', $DB->get_field('course_modules', 'idnumber', ['id' => $resource->cmid]));
        $this->assertSame($content, reset($files)->get_content());
    }

    public function test_mapping_rejects_stale_snapshot_and_wrong_parent(): void {
        global $DB;
        [$course, $identity, , $chapteridentity, , $chapter] = $this->fixture();
        $params = $this->params($course, $identity, $chapteridentity, (int)$chapter->cmid, 'subsection', 'physics');
        $DB->set_field('subsection', 'name', 'Changed', ['id' => $chapter->id]);
        try {
            endpoint::execute(...$params);
            $this->fail('Stale inspected state must not be used');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $params = $this->params($course, $identity, $chapteridentity, (int)$chapter->cmid, 'subsection', 'chemistry');
        $this->expectException(\moodle_exception::class);
        endpoint::execute(...$params);
    }

    public function test_mapping_requires_explicit_approval_and_rejects_duplicate_target(): void {
        global $DB;
        [$course, $identity, , $chapteridentity, , $chapter] = $this->fixture();
        $params = $this->params($course, $identity, $chapteridentity, (int)$chapter->cmid, 'subsection', 'physics');
        $preview = endpoint::execute(...$params);
        try {
            endpoint::execute(...array_merge($params, [false, $preview['planhash'], true]));
            $this->fail('Module adoption must be enabled');
        } catch (\moodle_exception $exception) {
            $this->assertSame('moduleadoptiondisabled', $exception->errorcode);
        }
        set_config('enablemoduleadoption', 1, 'local_bosonancecoursemanager');
        try {
            endpoint::execute(...array_merge($params, [false, $preview['planhash'], false]));
            $this->fail('Module adoption requires approval');
        } catch (\moodle_exception $exception) {
            $this->assertSame('subjectadoptionapproval', $exception->errorcode);
        }
        endpoint::execute(...array_merge($params, [false, $preview['planhash'], true]));
        $this->assertSame(1, $DB->count_records('local_bcm_modules', ['courseid' => $course->id]));
        $otheridentity = 'bcm:chapter:' . str_repeat('f', 32);
        $other = $this->params($course, $identity, $otheridentity, (int)$chapter->cmid, 'subsection', 'physics');
        $this->expectException(\moodle_exception::class);
        endpoint::execute(...$other);
    }

    public function test_mapping_preserves_null_native_id_and_detects_native_drift(): void {
        global $DB;
        [$course, $identity, , $chapteridentity, , $chapter] = $this->fixture();
        $DB->set_field('course_modules', 'idnumber', null, ['id' => $chapter->cmid]);
        set_config('enablemoduleadoption', 1, 'local_bosonancecoursemanager');
        $params = $this->params($course, $identity, $chapteridentity, (int)$chapter->cmid, 'subsection', 'physics');
        $preview = endpoint::execute(...$params);
        $this->assertSame('', $preview['nativeidnumber']);
        endpoint::execute(...array_merge($params, [false, $preview['planhash'], true]));
        $this->assertNull($DB->get_record('course_modules', ['id' => $chapter->cmid], '*', MUST_EXIST)->idnumber);
        $this->assertSame(1, (int)$DB->get_field('local_bcm_modules', 'nativeisnull',
            ['courseid' => $course->id, 'identity' => $chapteridentity]));
        $DB->set_field('course_modules', 'idnumber', '', ['id' => $chapter->cmid]);
        $this->expectException(\moodle_exception::class);
        inspect_managed::execute((int)$course->id);
    }

    public function test_mapping_never_repurposes_an_existing_native_managed_identity(): void {
        global $DB;
        [$course, $identity, , $chapteridentity, , $chapter] = $this->fixture();
        $DB->set_field('course_modules', 'idnumber', 'bcm:chapter:' . str_repeat('f', 32),
            ['id' => $chapter->cmid]);
        $params = $this->params($course, $identity, $chapteridentity, (int)$chapter->cmid, 'subsection', 'physics');
        $this->expectException(\moodle_exception::class);
        endpoint::execute(...$params);
    }
}
