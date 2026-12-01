<?php
namespace local_bosonancecoursemanager;

use core_external\external_api;
use local_bosonancecoursemanager\external\primary_chapter as endpoint;

defined('MOODLE_INTERNAL') || die();

class primary_chapter_test extends \advanced_testcase {
    private function fixture(): array {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        $category = $this->getDataGenerator()->create_category();
        $identity = 'neet-ug:ncert:class11:english';
        $idnumber = 'bcm:course:' . substr(hash('sha256', $identity), 0, 32);
        $course = $this->getDataGenerator()->create_course([
            'category' => $category->id, 'fullname' => 'NEET Class 11 (English)',
            'shortname' => 'NEET-C11-LOCAL', 'idnumber' => $idnumber,
            'format' => 'topics', 'visible' => 0,
        ]);
        $DB->insert_record('local_bcm_courses', (object)[
            'courseid' => $course->id, 'identity' => $identity, 'idnumber' => $idnumber,
        ]);
        $chapterid = 'neet-ug:ncert:class11:physics:keph101';
        $moduleidentity = $chapterid . ':english';
        return [
            'course' => $course,
            'params' => [
                (int)$course->id, str_repeat('a', 64), $chapterid, 'Units and Measurements',
                'bcm:chapter:' . substr(hash('sha256', $moduleidentity), 0, 32),
                'bcm:quiz:' . substr(hash('sha256', $moduleidentity), 0, 32),
            ],
        ];
    }

    private function call(array $params, bool $dryrun = true, string $hash = '', bool $allowupdate = false,
            array $previouschapters = []): array {
        return external_api::clean_returnvalue(endpoint::execute_returns(),
            endpoint::execute(...array_merge($params, [$dryrun, $hash, $allowupdate, $previouschapters])));
    }

    public function test_case_only_migration_requires_approval_and_a_fresh_preview(): void {
        global $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        $params[3] = 'UNITS AND MEASUREMENTS';
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $created = $this->call($params, false, $this->call($params)['planhash']);
        $quizcm = get_coursemodule_from_id('quiz', $created['quizcmid'], $course->id, false, MUST_EXIST);
        $DB->set_field('quiz', 'name', 'UNITS AND MEASUREMENTS - Chapter quiz', ['id' => $quizcm->instance]);
        rebuild_course_cache($course->id, true);
        $params[3] = 'Units and Measurements';
        $preview = $this->call($params);
        $this->assertSame('update', $preview['action']);
        $this->assertSame('UNITS AND MEASUREMENTS', $preview['currenttitle']);
        $this->assertSame('UNITS AND MEASUREMENTS - Chapter quiz', $preview['currentquizname']);
        try {
            $this->call($params, false, $preview['planhash']);
            $this->fail('A case-only update must require approval');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarychapterupdateapproval', $exception->errorcode);
        }
        $DB->set_field('quiz', 'name', 'UNITS AND MEASUREMENTS - Chapter Quiz', ['id' => $quizcm->instance]);
        rebuild_course_cache($course->id, true);
        try {
            $this->call($params, false, $preview['planhash'], true);
            $this->fail('A changed quiz name must invalidate the preview');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $updated = $this->call($params, false, $this->call($params)['planhash'], true);
        $this->assertSame('update', $updated['action']);
        $this->assertSame($created['chaptercmid'], $updated['chaptercmid']);
        $this->assertSame($created['quizcmid'], $updated['quizcmid']);
        $this->assertSame('Units and Measurements', $updated['currenttitle']);
        $this->assertSame('Units and Measurements - Chapter Quiz', $updated['currentquizname']);
        $chapter = get_coursemodule_from_id('subsection', $created['chaptercmid'], $course->id, false, MUST_EXIST);
        $this->assertSame('Units and Measurements', $DB->get_field('course_sections', 'name', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $chapter->instance,
        ], MUST_EXIST));
        $this->assertFalse($DB->record_exists('quiz_slots', ['quizid' => $quizcm->instance]));
        $this->assertSame('keep', $this->call($params)['action']);
    }

    public function test_quiz_name_case_alone_requires_reviewed_update(): void {
        global $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $created = $this->call($params, false, $this->call($params)['planhash']);
        $quiz = get_coursemodule_from_id('quiz', $created['quizcmid'], $course->id, false, MUST_EXIST);
        $DB->set_field('quiz', 'name', $params[3] . ' - Chapter quiz', ['id' => $quiz->instance]);
        rebuild_course_cache($course->id, true);
        $preview = $this->call($params);
        $this->assertSame('update', $preview['action']);
        try {
            $this->call($params, false, $preview['planhash']);
            $this->fail('A quiz-only case update must require approval');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarychapterupdateapproval', $exception->errorcode);
        }
        $this->assertSame('update', $this->call($params, false, $preview['planhash'], true)['action']);
        $this->assertSame('keep', $this->call($params)['action']);
    }

    public function test_quiz_only_case_update_rejects_unmanaged_namesake(): void {
        global $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $created = $this->call($params, false, $this->call($params)['planhash']);
        $quiz = get_coursemodule_from_id('quiz', $created['quizcmid'], $course->id, false, MUST_EXIST);
        $DB->set_field('quiz', 'name', $params[3] . ' - Chapter quiz', ['id' => $quiz->instance]);
        $chapter = get_coursemodule_from_id('subsection', $created['chaptercmid'], $course->id, false, MUST_EXIST);
        $child = $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $chapter->instance,
        ], '*', MUST_EXIST);
        $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id, 'section' => $child->section, 'name' => $params[3] . ' - Chapter Quiz',
        ]);
        rebuild_course_cache($course->id, true);
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_case_update_rejects_different_content_and_unexpected_quiz_name(): void {
        global $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        $params[3] = 'UNITS AND MEASUREMENTS';
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $created = $this->call($params, false, $this->call($params)['planhash']);
        $params[3] = 'Another Title';
        try {
            $this->call($params);
            $this->fail('Different content is not a case-only update');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarychapterconflict', $exception->errorcode);
        }
        $quizcm = get_coursemodule_from_id('quiz', $created['quizcmid'], $course->id, false, MUST_EXIST);
        $DB->set_field('quiz', 'name', 'Unrelated Quiz', ['id' => $quizcm->instance]);
        rebuild_course_cache($course->id, true);
        $params[3] = 'Units and Measurements';
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_case_update_rejects_an_unmanaged_quiz_namesake(): void {
        global $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        $params[3] = 'UNITS AND MEASUREMENTS';
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $created = $this->call($params, false, $this->call($params)['planhash']);
        $chapter = get_coursemodule_from_id('subsection', $created['chaptercmid'], $course->id, false, MUST_EXIST);
        $child = $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $chapter->instance,
        ], '*', MUST_EXIST);
        $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id, 'section' => $child->section, 'name' => 'Units and Measurements - Chapter Quiz',
        ]);
        $params[3] = 'Units and Measurements';
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_preview_create_and_keep_are_hash_bound_and_idempotent(): void {
        global $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        $before = [
            $DB->count_records('course_sections', ['course' => $course->id]),
            $DB->count_records('course_modules', ['course' => $course->id]),
            $DB->count_records('local_bcm_subjects', ['courseid' => $course->id]),
        ];
        $preview = $this->call($params);
        $this->assertSame('create', $preview['action']);
        $this->assertSame(0, $preview['subjectsectionid']);
        $this->assertSame($before, [
            $DB->count_records('course_sections', ['course' => $course->id]),
            $DB->count_records('course_modules', ['course' => $course->id]),
            $DB->count_records('local_bcm_subjects', ['courseid' => $course->id]),
        ]);
        try {
            $this->call($params, false, $preview['planhash']);
            $this->fail('Writes are disabled by default');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarystructuredisabled', $exception->errorcode);
        }

        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $params[3] = 'Changed after preview';
        try {
            $this->call($params, false, $preview['planhash']);
            $this->fail('Changed reviewed data must invalidate the plan');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $params[3] = 'Units and Measurements';
        $created = $this->call($params, false, $preview['planhash']);
        $this->assertSame('create', $created['action']);
        $this->assertGreaterThan(0, $created['subjectsectionid']);
        $this->assertGreaterThan(0, $created['chaptercmid']);
        $this->assertGreaterThan(0, $created['quizcmid']);
        $this->assertSame('keep', $this->call($params)['action']);
        $this->assertSame('keep', $this->call($params, false, $this->call($params)['planhash'])['action']);

        $mapping = $DB->get_record('local_bcm_subjects', [
            'courseid' => $course->id, 'subjectkey' => 'physics',
        ], '*', MUST_EXIST);
        $chapter = get_coursemodule_from_id('subsection', $created['chaptercmid'], $course->id, false, MUST_EXIST);
        $child = $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $chapter->instance,
        ], '*', MUST_EXIST);
        $quizcm = get_coursemodule_from_id('quiz', $created['quizcmid'], $course->id, false, MUST_EXIST);
        $quiz = $DB->get_record('quiz', ['id' => $quizcm->instance], '*', MUST_EXIST);
        $this->assertSame((int)$mapping->sectionid, (int)$chapter->section);
        $this->assertSame((int)$child->id, (int)$quizcm->section);
        $this->assertFalse($DB->record_exists('quiz_slots', ['quizid' => $quiz->id]));
        $this->assertSame('Units and Measurements - Chapter Quiz', $quiz->name);
        $DB->set_field('quiz', 'name', 'Units and Measurements - Chapter quiz', ['id' => $quiz->id]);
        rebuild_course_cache($course->id, true);
        $legacy = $this->call($params);
        $this->assertSame('update', $legacy['action']);
        $this->assertSame($created['quizcmid'], $legacy['quizcmid']);
        $this->assertSame('Units and Measurements - Chapter quiz', $DB->get_field('quiz', 'name', ['id' => $quiz->id]));
    }

    public function test_namesakes_are_not_adopted_and_unowned_courses_are_rejected(): void {
        global $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        $section = course_create_section($course);
        course_update_section($course, $section, ['name' => 'Physics']);
        try {
            $this->call($params);
            $this->fail('An unmanaged subject namesake must not be adopted');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarychapterconflict', $exception->errorcode);
        }

        $DB->delete_records('local_bcm_courses', ['courseid' => $course->id]);
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_owned_chapter_accepts_guarded_tutorial_and_rejects_lost_ownership(): void {
        global $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $chapter = $this->call($params, false, $this->call($params)['planhash']);
        $content = '<html><body>Tutorial</body></html>';
        $resourceparams = [
            (int)$course->id, $chapter['chaptercmid'], $params[2], $params[3], 'html',
            'bcm:tutorial:' . substr(hash('sha256', $params[2] . ':english:html'), 0, 32),
            'tutorial.html', base64_encode($content), hash('sha256', $content),
        ];
        $preview = primary_resource::run(...array_merge($resourceparams, [true, '', false]));
        $this->assertSame('create', $preview['action']);
        set_config('enableprimarycontent', 1, 'local_bosonancecoursemanager');
        $created = primary_resource::run(...array_merge($resourceparams, [false, $preview['planhash'], false]));
        $this->assertSame('create', $created['action']);
        $this->assertSame('keep', primary_resource::run(...array_merge($resourceparams, [true, '', false]))['action']);
        $deleteparams = [
            (int)$course->id, $chapter['chaptercmid'], $params[2], $created['resourcecmid'],
            $resourceparams[5], hash('sha256', $content),
        ];
        $deletepreview = primary_resource_delete::run(...array_merge($deleteparams, [true, '', false]));
        $this->assertSame('delete', $deletepreview['action']);
        $DB->delete_records('local_bcm_subjects', ['courseid' => $course->id, 'subjectkey' => 'physics']);
        try {
            primary_resource::run(...array_merge($resourceparams, [true, '', false]));
            $this->fail('A missing owned subject mapping must be rejected');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarychapterconflict', $exception->errorcode);
        }
        try {
            primary_resource_delete::run(...array_merge($deleteparams, [false, $deletepreview['planhash'], true]));
            $this->fail('Deletion must reject a missing owned subject mapping');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarychapterconflict', $exception->errorcode);
        }
        $DB->delete_records('local_bcm_courses', ['courseid' => $course->id]);
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        primary_resource::run(...array_merge($resourceparams, [true, '', false]));
    }

    public function test_chapter_creation_requires_the_reviewed_preceding_order(): void {
        global $DB;

        ['course' => $course, 'params' => $first] = $this->fixture();
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $created = $this->call($first, false, $this->call($first)['planhash']);
        $firstkeep = $this->call($first);
        $second = $first;
        $second[2] = 'neet-ug:ncert:class11:physics:keph102';
        $second[3] = 'Motion in a Straight Line';
        $second[4] = 'bcm:chapter:' . substr(hash('sha256', $second[2] . ':english'), 0, 32);
        $second[5] = 'bcm:quiz:' . substr(hash('sha256', $second[2] . ':english'), 0, 32);
        try {
            $this->call($second);
            $this->fail('A missing preceding chapter list must not append another chapter');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarychapterconflict', $exception->errorcode);
        }
        $previous = [$first[4]];
        $preview = $this->call($second, true, '', false, $previous);
        $this->assertSame('create', $preview['action']);
        $new = $this->call($second, false, $preview['planhash'], false, $previous);
        $this->assertSame('create', $new['action']);
        $this->assertSame('keep', $this->call($second, true, '', false, $previous)['action']);
        $this->assertSame('keep', $this->call($first)['action']);
        try {
            $this->call($first, false, $firstkeep['planhash']);
            $this->fail('Adding a later chapter must invalidate an earlier preview');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $DB->set_field('course_modules', 'visible', 1, ['id' => $created['chaptercmid']]);
        try {
            $this->call($second, true, '', false, $previous);
            $this->fail('A visible predecessor must not count as a managed hidden chapter');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarychapterconflict', $exception->errorcode);
        }
        $DB->set_field('course_modules', 'visible', 0, ['id' => $created['chaptercmid']]);
        $sectionid = $created['subjectsectionid'];
        $DB->set_field('course_sections', 'sequence',
            $new['chaptercmid'] . ',' . $created['chaptercmid'], ['id' => $sectionid]);
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        $this->call($second, true, '', false, $previous);
    }

    public function test_invalid_preceding_chapters_are_rejected(): void {
        ['params' => $params] = $this->fixture();
        $idnumber = 'bcm:chapter:' . str_repeat('a', 32);
        foreach ([[$idnumber, $idnumber], [['unexpected']]] as $invalid) {
            try {
                primary_chapter::run(...array_merge($params, [true, '', false, $invalid]));
                $this->fail('Invalid preceding chapter lists must be rejected');
            } catch (\moodle_exception $exception) {
                $this->assertSame('primarychapterinvalid', $exception->errorcode);
            }
        }
    }

    public function test_unmanaged_activity_in_subject_blocks_new_chapter(): void {
        global $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $created = $this->call($params, false, $this->call($params)['planhash']);
        $section = $DB->get_record('course_sections', ['id' => $created['subjectsectionid']], '*', MUST_EXIST);
        $this->getDataGenerator()->create_module('page', [
            'course' => $course->id, 'section' => $section->section, 'name' => 'Unmanaged',
        ]);
        $next = $params;
        $next[2] = 'neet-ug:ncert:class11:physics:keph102';
        $next[4] = 'bcm:chapter:' . substr(hash('sha256', $next[2] . ':english'), 0, 32);
        $next[5] = 'bcm:quiz:' . substr(hash('sha256', $next[2] . ':english'), 0, 32);
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        $this->call($next, true, '', false, [$params[4]]);
    }

    public function test_external_previous_chapters_default_is_empty(): void {
        ['params' => $params] = $this->fixture();
        $values = array_combine(
            ['courseid', 'templatehash', 'chapterid', 'title', 'chapteridnumber', 'quizidnumber'], $params);
        $validated = external_api::validate_parameters(endpoint::execute_parameters(), $values);
        $this->assertSame([], $validated['previouschapters']);
    }

    public function test_remote_preview_is_readonly_and_missing_course_context_is_rejected_safely(): void {
        global $CFG, $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        $CFG->wwwroot = 'https://example.invalid';
        $preview = $this->call($params);
        $this->assertTrue($preview['dryrun']);
        $this->assertSame('create', $preview['action']);

        $CFG->wwwroot = 'http://localhost';
        $context = \context_course::instance($course->id);
        $DB->delete_records('context', ['id' => $context->id]);
        \context_helper::reset_caches();
        $count = $DB->count_records('context');
        try {
            $this->call($params);
            $this->fail('Missing context must fail');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarychapterconflict', $exception->errorcode);
            $this->assertSame($count, $DB->count_records('context'));
        }
    }

    public function test_owned_bilingual_class12_chapter_is_bound_to_course_and_language(): void {
        global $DB;

        ['course' => $course, 'params' => $params] = $this->fixture();
        $identity = 'wbjee:syllabus:class12:english+bengali';
        $courseidnumber = 'bcm:course:' . substr(hash('sha256', $identity), 0, 32);
        $DB->set_field('course', 'idnumber', $courseidnumber, ['id' => $course->id]);
        $DB->set_field('local_bcm_courses', 'identity', $identity, ['courseid' => $course->id]);
        $DB->set_field('local_bcm_courses', 'idnumber', $courseidnumber, ['courseid' => $course->id]);
        $chapterid = 'wbjee:syllabus:class12:mathematics:some-special-series';
        $moduleidentity = $chapterid . ':english+bengali';
        $params[2] = $chapterid;
        $params[3] = 'Some Special Series';
        $params[4] = 'bcm:chapter:' . substr(hash('sha256', $moduleidentity), 0, 32);
        $params[5] = 'bcm:quiz:' . substr(hash('sha256', $moduleidentity), 0, 32);
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $preview = $this->call($params);
        $this->assertSame('create', $preview['action']);
        $created = $this->call($params, false, $preview['planhash']);
        $this->assertSame('create', $created['action']);
        $this->assertSame('keep', $this->call($params)['action']);
        $this->assertSame('Mathematics', $DB->get_field('course_sections', 'name',
            ['id' => $created['subjectsectionid']]));

        $wronglanguage = $params;
        $wronglanguage[4] = 'bcm:chapter:' . substr(hash('sha256', $chapterid . ':english'), 0, 32);
        try {
            $this->call($wronglanguage);
            $this->fail('A different language identity must not match');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primarychapterinvalid', $exception->errorcode);
        }
        $wrongcourse = $params;
        $wrongcourse[2] = 'jee-main:syllabus:class12:mathematics:some-special-series';
        $wrongcourse[4] = 'bcm:chapter:' . substr(hash('sha256', $wrongcourse[2] . ':english+bengali'), 0, 32);
        $wrongcourse[5] = 'bcm:quiz:' . substr(hash('sha256', $wrongcourse[2] . ':english+bengali'), 0, 32);
        $this->expectExceptionMessage(get_string('primarychapterinvalid', 'local_bosonancecoursemanager'));
        $this->call($wrongcourse);
    }
}
