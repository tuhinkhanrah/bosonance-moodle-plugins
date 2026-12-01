<?php
namespace local_bosonancecoursemanager;

use core_external\external_api;
use local_bosonancecoursemanager\external\list_catalog;
use local_bosonancecoursemanager\external\pilot_chapter;
use local_bosonancecoursemanager\external\pilot_quiz;
use local_bosonancecoursemanager\external\shared_bank_quiz;
use local_bosonancecoursemanager\external\shared_bank_chapter;
use local_bosonancecoursemanager\external\inspect_managed;
use local_bosonancecoursemanager\external\primary_bank_quiz;
use local_bosonancecoursemanager\external\primary_tutorial_resource;
use local_bosonancecoursemanager\external\primary_tutorial_resource_delete;

defined('MOODLE_INTERNAL') || die();

class external_test extends \advanced_testcase {
    private function inspection(int $courseid): array {
        return external_api::clean_returnvalue(inspect_managed::execute_returns(), inspect_managed::execute($courseid));
    }

    public function test_inspection_reads_pinned_references_and_resource_bytes_without_content_writes(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $plan = $this->shared_plan($fixture);
        $this->shared_plan($fixture, false, $plan['planhash']);
        $resource = $this->getDataGenerator()->create_module('resource', [
            'course' => $fixture[0]->id, 'name' => 'Guide', 'idnumber' => 'custom:guide',
        ]);
        $DB->set_field('course_modules', 'idnumber', null, ['id' => $resource->cmid]);
        $content = '<html>Existing guide</html>';
        get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($resource->cmid)->id,
            'component' => 'mod_resource', 'filearea' => 'content', 'itemid' => 0,
            'filepath' => '/', 'filename' => 'guide.html',
        ], $content);
        $DB->set_field('question', 'questiontext', 'DO_NOT_EXPOSE_QUESTION_TEXT', ['id' => $fixture[6]->id]);
        $before = [$DB->get_records('question'), $DB->get_records('quiz_slots'), $DB->get_records('question_references')];
        $result = $this->inspection($fixture[0]->id);
        $this->assertEquals($before, [
            $DB->get_records('question'), $DB->get_records('quiz_slots'), $DB->get_records('question_references'),
        ]);
        $file = array_values(array_filter($result['files'], fn($f) => $f['filename'] === 'guide.html'))[0];
        $this->assertSame(hash('sha256', $content), $file['sha256']);
        $this->assertSame(strlen($content), $file['filesize']);
        $module = array_values(array_filter($result['modules'], fn($m) => $m['id'] === $resource->cmid))[0];
        $this->assertSame('', $module['idnumber']);
        $this->assertNull($DB->get_field('course_modules', 'idnumber', ['id' => $resource->cmid]));
        $this->assertSame($fixture[2]->id, $result['quizzes'][0]['slots'][0]['sourcecontextid']);
        $this->assertSame('pinned', $result['quizzes'][0]['slots'][0]['referencekind']);
        $this->assertSame(1, $result['quizzes'][0]['slots'][0]['version']);
        $this->assertStringNotContainsString('DO_NOT_EXPOSE_QUESTION_TEXT', json_encode($result));
        $this->assertSame($result, $this->inspection($fixture[0]->id));
    }

    public function test_inspection_reports_latest_references_as_unresolved_without_guessing(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $plan = $this->shared_plan($fixture);
        $result = $this->shared_plan($fixture, false, $plan['planhash']);
        $DB->set_field('question_references', 'version', null, ['itemid' => $result['questions'][0]['slotid']]);
        $snapshot = $this->inspection($fixture[0]->id);
        $slot = $snapshot['quizzes'][0]['slots'][0];
        $this->assertSame('latest', $slot['referencekind']);
        $this->assertSame(0, $slot['questionid']);
        $this->assertNotEmpty($snapshot['warnings']);
    }

    public function test_inspection_rejects_site_home_and_non_administrators(): void {
        $fixture = $this->shared_fixture();
        try {
            $this->inspection(SITEID);
            $this->fail('Site-home is not an adoption target');
        } catch (\invalid_parameter_exception $error) {
            $this->assertStringContainsString('non-site-home', $error->getMessage());
        }
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectExceptionMessage(get_string('adminrequired', 'local_bosonancecoursemanager'));
        $this->inspection($fixture[0]->id);
    }

    public function test_inspection_refuses_resource_metadata_above_the_file_limit(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $resource = $this->getDataGenerator()->create_module('resource', ['course' => $fixture[0]->id]);
        $file = get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($resource->cmid)->id,
            'component' => 'mod_resource', 'filearea' => 'content', 'itemid' => 0,
            'filepath' => '/', 'filename' => 'oversized.pdf',
        ], 'x');
        $DB->set_field('files', 'filesize', 20 * 1024 * 1024 + 1, ['id' => $file->get_id()]);
        $this->expectExceptionMessage(get_string('inspectionlimit', 'local_bosonancecoursemanager'));
        $this->inspection($fixture[0]->id);
    }

    public function test_inspection_never_creates_missing_module_contexts(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $DB->delete_records('context', ['contextlevel' => CONTEXT_MODULE, 'instanceid' => $fixture[1]->cmid]);
        $count = $DB->count_records('context');
        try {
            $this->inspection($fixture[0]->id);
            $this->fail('Missing context must fail explicitly');
        } catch (\dml_missing_record_exception $error) {
            $this->assertSame($count, $DB->count_records('context'));
        }
    }

    private function chapter_plan(array $fixture, bool $dryrun = true, string $hash = ''): array {
        [$course, , $context, $importid, $sha, $path] = $fixture;
        return external_api::clean_returnvalue(shared_bank_chapter::execute_returns(),
            shared_bank_chapter::execute($course->id, $context->id, $importid, $sha, $path,
                'neet-ug:ncert:class11:physics:keph103', 'Motion in a Straight Line', $dryrun, $hash));
    }

    public function test_shared_chapter_organizes_existing_quiz_without_changing_its_slots(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $preview = $this->shared_plan($fixture);
        $populated = $this->shared_plan($fixture, false, $preview['planhash']);
        $before = $DB->count_records('course_modules', ['course' => $fixture[0]->id]);
        $plan = $this->chapter_plan($fixture);
        $this->assertSame($before, $DB->count_records('course_modules', ['course' => $fixture[0]->id]));
        set_config('enablesharedchapters', 1, 'local_bosonancecoursemanager');
        $result = $this->chapter_plan($fixture, false, $plan['planhash']);
        $this->assertSame($fixture[1]->cmid, $result['quizcmid']);
        $chapter = get_coursemodule_from_id('subsection', $result['chaptercmid']);
        $quiz = get_coursemodule_from_id('quiz', $result['quizcmid']);
        $section = $DB->get_record('course_sections', ['id' => $quiz->section], '*', MUST_EXIST);
        $this->assertSame('mod_subsection', $section->component);
        $this->assertEquals($chapter->instance, $section->itemid);
        $this->assertEquals($result['subjectsectionid'], $chapter->section);
        $this->assertSame('NCERT Exemplar - Motion in a Straight Line', $quiz->name);
        $slots = quiz_pilot::slots($fixture[1]->id, \context_module::instance($quiz->id)->id);
        $this->assertEquals(array_column($populated['questions'], 'slotid'), array_column($slots, 'id'));
        $fresh = $this->chapter_plan($fixture);
        $again = $this->chapter_plan($fixture, false, $fresh['planhash']);
        $this->assertSame($result['quizcmid'], $again['quizcmid']);
        $this->assertSame($result['chaptercmid'], $again['chaptercmid']);
        $this->assertSame('keep', $again['action']);
        $named = external_api::clean_returnvalue(shared_bank_quiz::execute_returns(),
            shared_bank_quiz::execute($quiz->id, $fixture[2]->id, $fixture[3], $fixture[4], $fixture[5],
                true, '', $result['quizname']));
        $this->assertSame('keep', $named['action']);
    }

    public function test_shared_chapter_creates_empty_shell_without_copying_questions(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $DB->set_field('course_modules', 'idnumber', 'unrelated-existing-quiz', ['id' => $fixture[1]->cmid]);
        $count = $DB->count_records('question');
        $plan = $this->chapter_plan($fixture);
        $this->assertSame(0, $plan['quizcmid']);
        set_config('enablesharedchapters', 1, 'local_bosonancecoursemanager');
        $result = $this->chapter_plan($fixture, false, $plan['planhash']);
        $this->assertNotSame($fixture[1]->cmid, $result['quizcmid']);
        $this->assertSame($count, $DB->count_records('question'));
        $quiz = get_coursemodule_from_id('quiz', $result['quizcmid']);
        $this->assertFalse($DB->record_exists('quiz_slots', ['quizid' => $quiz->instance]));
        $this->assertEquals(0, $DB->get_field('quiz', 'grade', ['id' => $quiz->instance]));
    }

    public function test_shared_chapter_disabled_and_stale_plans_do_not_create_content(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $plan = $this->chapter_plan($fixture);
        try {
            $this->chapter_plan($fixture, false, $plan['planhash']);
            $this->fail('Provisioning must be disabled by default');
        } catch (\moodle_exception $error) {
            $this->assertSame('sharedchaptersdisabled', $error->errorcode);
        }
        set_config('enablesharedchapters', 1, 'local_bosonancecoursemanager');
        $answers = $DB->get_records('question_answers', ['question' => $fixture[6]->id], 'id');
        $DB->set_field('question_answers', 'feedback', 'Changed', ['id' => reset($answers)->id]);
        $this->expectExceptionMessage(get_string('pilotstale', 'local_bosonancecoursemanager'));
        $this->chapter_plan($fixture, false, $plan['planhash']);
    }

    public function test_shared_chapter_refuses_unmanaged_matching_subject(): void {
        $fixture = $this->shared_fixture();
        $section = course_create_section($fixture[0]);
        course_update_section($fixture[0], $section, ['name' => 'Physics']);
        $this->expectExceptionMessage(get_string('pilotconflict', 'local_bosonancecoursemanager'));
        $this->chapter_plan($fixture);
    }

    public function test_shared_chapter_allows_matching_titles_in_another_subject(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $subject = course_create_section($fixture[0]);
        course_update_section($fixture[0], $subject, ['name' => 'Chemistry', 'visible' => 0]);
        $chapter = create_module(chapter_pilot::module_data($fixture[0]->id, (int)$subject->section,
            'subsection', 'Motion in a Straight Line', 'unrelated-chapter'));
        $section = $DB->get_record('course_sections', [
            'course' => $fixture[0]->id, 'component' => 'mod_subsection', 'itemid' => $chapter->instance,
        ], '*', MUST_EXIST);
        create_module(chapter_pilot::quiz_data($fixture[0]->id, (int)$section->section,
            'NCERT Exemplar - Motion in a Straight Line', 'unrelated-quiz'));
        set_config('enablesharedchapters', 1, 'local_bosonancecoursemanager');
        $preview = $this->chapter_plan($fixture);
        $result = $this->chapter_plan($fixture, false, $preview['planhash']);
        $this->assertNotSame($subject->id, $result['subjectsectionid']);
        $this->assertNotSame($chapter->coursemodule, $result['chaptercmid']);
        $this->assertSame('keep', $result['action']);
    }

    public function test_shared_chapter_refuses_unmanaged_matching_children_in_the_same_parent(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        set_config('enablesharedchapters', 1, 'local_bosonancecoursemanager');
        $preview = $this->chapter_plan($fixture);
        $result = $this->chapter_plan($fixture, false, $preview['planhash']);
        $DB->set_field('course_modules', 'idnumber', 'unmanaged-chapter', ['id' => $result['chaptercmid']]);
        try {
            $this->chapter_plan($fixture);
            $this->fail('Matching unmanaged chapter in the same subject must fail');
        } catch (\moodle_exception $error) {
            $this->assertSame('pilotconflict', $error->errorcode);
        }
        $DB->set_field('course_modules', 'idnumber', 'bcm:shared-chapter:neet-ug:ncert:class11:physics:keph103',
            ['id' => $result['chaptercmid']]);
        $DB->set_field('course_modules', 'idnumber', 'unmanaged-quiz', ['id' => $result['quizcmid']]);
        $this->expectExceptionMessage(get_string('pilotconflict', 'local_bosonancecoursemanager'));
        $this->chapter_plan($fixture);
    }

    private function shared_fixture(): array {
        global $CFG, $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        require_once($CFG->libdir . '/questionlib.php');
        set_config('enablesharedquiz', 1, 'local_bosonancecoursemanager');
        $course = $this->getDataGenerator()->create_course([
            'format' => 'topics', 'visible' => 0, 'idnumber' => shared_quiz::COURSE_IDNUMBER,
        ]);
        $path = 'ncert-exemplar-question-bank/class11/physics/keep304/english';
        $quiz = $this->getDataGenerator()->create_module('quiz', [
            'course' => $course->id, 'name' => shared_quiz::NAME, 'visible' => 0, 'grade' => 0,
            'preferredbehaviour' => 'deferredfeedback', 'idnumber' => 'bcm:shared-bank:' . str_replace('/', ':', $path),
        ]);
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => SITEID]);
        $context = \context_module::instance($bank->cmid);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = question_get_top_category($context->id, true);
        foreach (explode('/', $path) as $name) {
            $category = $generator->create_question_category([
                'name' => $name, 'parent' => $category->id, 'contextid' => $context->id,
            ]);
        }
        $mcq = $generator->create_question('multichoice', null, ['category' => $category->id, 'defaultmark' => 4]);
        $match = $generator->create_question('match', null, ['category' => $category->id, 'defaultmark' => 2]);
        $sha = hash('sha256', 'shared-fixture');
        $importid = $DB->insert_record('local_bosonanceqbank_import', (object)[
            'previewid' => 0, 'userid' => $USER->id, 'contextid' => $context->id,
            'categoryid' => $category->id, 'sha256' => $sha, 'filename' => 'fixture.xml',
            'questioncount' => 2, 'questionids' => json_encode([(int)$mcq->id, (int)$match->id]),
            'duplicateoverride' => 0, 'timecreated' => time(),
        ]);
        return [$course, $quiz, $context, (int)$importid, $sha, $path, $mcq];
    }

    public function test_question_loader_binds_multiple_import_hashes_and_accepts_numerical(): void {
        global $DB, $USER;

        $fixture = $this->shared_fixture();
        $entryid = $DB->get_field('question_versions', 'questionbankentryid', ['questionid' => $fixture[6]->id]);
        $categoryid = $DB->get_field('question_bank_entries', 'questioncategoryid', ['id' => $entryid]);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $numerical = $generator->create_question('numerical', null, [
            'category' => $categoryid, 'defaultmark' => 4,
        ]);
        $numericalhash = hash('sha256', 'primary-numerical-fixture');
        $numericalimportid = $DB->insert_record('local_bosonanceqbank_import', (object)[
            'previewid' => 0, 'userid' => $USER->id, 'contextid' => $fixture[2]->id,
            'categoryid' => $categoryid, 'sha256' => $numericalhash, 'filename' => 'numerical.xml',
            'questioncount' => 1, 'questionids' => json_encode([(int)$numerical->id]),
            'duplicateoverride' => 0, 'timecreated' => time(),
        ]);
        $sourcehashes = [$fixture[3] => $fixture[4], $numericalimportid => $numericalhash];
        [$questions, $sources] = quiz_pilot::questions(
            [$fixture[3], $numericalimportid], $fixture[2]->id, $fixture[5], '',
            $sourcehashes, ['multichoice', 'match', 'numerical'], 3);

        $this->assertSame(['multichoice', 'match', 'numerical'], array_column($questions, 'qtype'));
        $this->assertSame([$fixture[3], $numericalimportid], array_column($sources, 0));
        $this->assertEquals([4, 2, 4], array_column($questions, 'maxmark'));

        try {
            quiz_pilot::questions(
                [$fixture[3], $numericalimportid], $fixture[2]->id, $fixture[5], '',
                $sourcehashes, ['multichoice', 'match', 'numerical'], 2);
            $this->fail('The requested question cap must be enforced');
        } catch (\moodle_exception $exception) {
            $this->assertSame('sharedquizimports', $exception->errorcode);
        }
    }

    public function test_primary_bank_quiz_populates_numerical_shared_questions_and_is_idempotent(): void {
        $this->check_primary_bank_quiz('');
    }

    public function test_primary_bank_quiz_populates_owned_chapter_shell_and_is_idempotent(): void {
        $this->check_primary_bank_quiz('neet-ug:ncert:class11:english');
    }

    public function test_primary_content_supports_owned_bilingual_class12(): void {
        $this->check_primary_bank_quiz('neet-ug:ncert:class12:english+bengali');
    }

    public function test_owned_class12_exemplar_quiz_is_separate_and_idempotent(): void {
        $this->check_primary_bank_quiz('neet-ug:ncert:class12:english+bengali', 'exemplar');
    }

    public function test_owned_question_pattern_quiz_uses_its_exact_question_type_category(): void {
        $this->check_primary_bank_quiz('neet-ug:ncert:class11:english', 'pattern');
    }

    public function test_owned_question_pattern_quiz_accepts_kebab_case_catalog_name(): void {
        $this->check_primary_bank_quiz('neet-ug:ncert:class11:english', 'pattern', false, 'conceptual-mcq');
    }

    public function test_owned_chapter_quiz_applies_reviewed_timing_to_empty_shell(): void {
        $this->check_primary_bank_quiz('neet-ug:ncert:class11:english', 'chapter', true);
    }

    public function test_owned_exemplar_quiz_creates_with_reviewed_timing(): void {
        $this->check_primary_bank_quiz('neet-ug:ncert:class12:english+bengali', 'exemplar', true);
    }

    private function check_primary_bank_quiz(string $identity, string $kind = 'chapter', bool $timed = false,
            string $questiontype = 'standard_mcq'): void {
        global $CFG, $DB, $USER;

        $fixture = $this->shared_fixture();
        $course = $fixture[0];
        $context = $fixture[2];
        $owned = $identity !== '';
        $bilingual = $identity === 'neet-ug:ncert:class12:english+bengali';
        $chapterid = $bilingual ? 'neet-ug:ncert:class12:physics:leph103' : 'neet-ug:ncert:class11:physics:keph103';
        $categorypath = $bilingual
            ? 'chapterwise-question-bank/neet-ug/ncert/class12/physics/leph1dd/leph103/english_bengali'
            : 'chapterwise-question-bank/neet-ug/ncert/class11/physics/keph1dd/keph103/english';
        if ($kind === 'pattern') {
            $categorypath = 'chapterwise-question-bank/neet-ug/ncert/class11/physics/keph1dd/keph103/english';
        }
        if ($kind === 'exemplar') {
            $categorypath = 'ncert-exemplar-question-bank/class12/physics/leep103/english_bengali';
        }
        $language = $bilingual ? 'english+bengali' : 'english';
        $category = question_get_top_category($context->id, true);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        foreach (explode('/', $categorypath) as $segment) {
            $category = $generator->create_question_category([
                'name' => $segment, 'parent' => $category->id, 'contextid' => $context->id,
            ]);
        }
        $mcq = $generator->create_question('multichoice', null, [
            'category' => $category->id, 'defaultmark' => 4,
        ]);
        $numerical = $generator->create_question('numerical', null, [
            'category' => $category->id, 'defaultmark' => 2,
        ]);
        $sha1 = hash('sha256', 'primary-mcq-fixture');
        $sha2 = hash('sha256', 'primary-numerical-fixture');
        $importids = [];
        foreach ([[$mcq, $sha1], [$numerical, $sha2]] as [$question, $sha]) {
            $importids[] = $DB->insert_record('local_bosonanceqbank_import', (object)[
                'previewid' => 0, 'userid' => $USER->id, 'contextid' => $context->id,
                'categoryid' => $category->id, 'sha256' => $sha, 'filename' => 'primary.xml',
                'questioncount' => 1, 'questionids' => json_encode([(int)$question->id]),
                'duplicateoverride' => 0, 'timecreated' => time(),
            ]);
        }
        $quizidnumber = 'bcm:quiz:' . str_repeat('a', 32);
        if ($owned) {
            $course->idnumber = 'bcm:course:' . substr(hash('sha256', $identity), 0, 32);
            $DB->set_field('course', 'idnumber', $course->idnumber, ['id' => $course->id]);
            $DB->insert_record('local_bcm_courses', (object)[
                'courseid' => $course->id, 'identity' => $identity, 'idnumber' => $course->idnumber,
            ]);
            $quizidnumber = 'bcm:quiz:' . substr(hash('sha256', $chapterid . ':' . $language), 0, 32);
            $structure = [
                (int)$course->id, str_repeat('a', 64), $chapterid, 'Motion in a Straight Line',
                'bcm:chapter:' . substr(hash('sha256', $chapterid . ':' . $language), 0, 32), $quizidnumber,
            ];
            set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
            $preview = primary_chapter::run(...array_merge($structure, [true, '', false]));
            $created = primary_chapter::run(...array_merge($structure, [false, $preview['planhash'], false]));
            $chaptercmid = $created['chaptercmid'];
            if ($kind === 'exemplar') {
                $quizidnumber = 'bcm:exemplar-quiz:' . substr(hash('sha256', $chapterid . ':' . $language), 0, 32);
            } else if ($kind === 'pattern') {
                $quizidnumber = 'bcm:quiz-pattern:' . substr(
                    hash('sha256', $chapterid . ':' . $language . ':' . $questiontype), 0, 32);
            }
        } else {
            $subject = course_create_section($course);
            course_update_section($course, $subject, ['name' => 'Physics', 'visible' => 0]);
            $chapter = create_module(chapter_pilot::module_data($course->id, (int)$subject->section,
                'subsection', 'Motion in a Straight Line', 'bcm:shared-chapter:' . $chapterid));
            $chaptercmid = $chapter->coursemodule;
        }
        $imports = [
            ['importid' => (int)$importids[0], 'sha256' => $sha1],
            ['importid' => (int)$importids[1], 'sha256' => $sha2],
        ];
        $parameters = [
            $course->id, $chaptercmid, $chapterid, 'Motion in a Straight Line',
            $quizidnumber, $kind === 'pattern' ? 'Standard MCQ'
                : ($kind === 'exemplar' ? 'NCERT Exemplar Mock'
                    : 'Motion in a Straight Line - Chapter Quiz'),
            $context->id, $categorypath, $imports,
        ];
        $timing = $timed ? [60, 60] : [0, 0];
        $dryrun = external_api::clean_returnvalue(primary_bank_quiz::execute_returns(),
            primary_bank_quiz::execute(...array_merge($parameters, [true, '', $kind], $timing,
                $kind === 'pattern' ? [$questiontype] : [])));
        $this->assertSame($owned && $kind === 'chapter' ? 'populate' : 'create', $dryrun['action']);
        $this->assertSame(2, $dryrun['questioncount']);
        $this->assertEquals([4, 2], array_column($dryrun['questions'], 'maxmark'));
        $this->assertSame($owned ? 3 : 2, $DB->count_records('course_modules', ['course' => $course->id]));

        set_config('enableprimarycontent', 1, 'local_bosonancecoursemanager');
        $populated = external_api::clean_returnvalue(primary_bank_quiz::execute_returns(),
            primary_bank_quiz::execute(...array_merge($parameters, [false, $dryrun['planhash'], $kind], $timing,
                $kind === 'pattern' ? [$questiontype] : [])));
        $this->assertSame('populate', $populated['action']);
        $this->assertSame(['multichoice', 'numerical'], array_column($populated['questions'], 'qtype'));
        $this->assertEquals(6, $DB->get_field('quiz', 'grade', ['id' => $DB->get_field(
            'course_modules', 'instance', ['id' => $populated['quizcmid']])]));
        if ($timed) {
            $quizid = $DB->get_field('course_modules', 'instance', ['id' => $populated['quizcmid']]);
            $quiz = $DB->get_record('quiz', ['id' => $quizid], '*', MUST_EXIST);
            $this->assertSame(120, (int)$quiz->timelimit);
            $this->assertSame(0, (int)$quiz->attempts);
            $this->assertSame('graceperiod', $quiz->overduehandling);
            $this->assertSame(60, (int)$quiz->graceperiod);
            try {
                primary_bank_quiz::execute(...array_merge($parameters, [true, '', $kind, 90, 60]));
                $this->fail('A populated quiz must not be silently retimed');
            } catch (\moodle_exception $exception) {
                $this->assertSame('pilotquizconflict', $exception->errorcode);
            }
        }

        $repeat = external_api::clean_returnvalue(primary_bank_quiz::execute_returns(),
            primary_bank_quiz::execute(...array_merge($parameters, [true, '', $kind], $timing,
                $kind === 'pattern' ? [$questiontype] : [])));
        $this->assertSame('keep', $repeat['action']);
        $this->assertSame($populated['quizcmid'], $repeat['quizcmid']);
        if ($owned) {
            $this->assertSame('keep', primary_chapter::run(...array_merge($structure, [true, '', false]))['action']);
        }
        if ($bilingual) {
            $wrongcategory = $parameters;
            $wrongcategory[7] = str_replace('english_bengali', 'english', $categorypath);
            try {
                primary_bank_quiz::execute(...array_merge($wrongcategory, [true, '', $kind]));
                $this->fail('A different language question-bank category must be rejected');
            } catch (\moodle_exception $exception) {
                $this->assertSame('sharedquizimports', $exception->errorcode);
            }
            if ($kind === 'exemplar') {
                $wrongcategory[7] = str_replace('/physics/', '/chemistry/', $categorypath);
                try {
                    primary_bank_quiz::execute(...array_merge($wrongcategory, [true, '', $kind]));
                    $this->fail('A different subject question-bank category must be rejected');
                } catch (\moodle_exception $exception) {
                    $this->assertSame('sharedquizimports', $exception->errorcode);
                }
            }
            $content = '<html>Bilingual tutorial</html>';
            $resourceparams = [
                (int)$course->id, (int)$chaptercmid, $chapterid, 'Motion in a Straight Line', 'html',
                'bcm:tutorial:' . substr(hash('sha256', $chapterid . ':' . $language . ':html'), 0, 32),
                'leph103_neet_ug_english_bengali.html', base64_encode($content), hash('sha256', $content),
            ];
            $resourcepreview = primary_resource::run(...array_merge($resourceparams, [true, '', false]));
            $this->assertSame('create', $resourcepreview['action']);
            $resource = primary_resource::run(...array_merge($resourceparams, [false, $resourcepreview['planhash'], false]));
            $this->assertSame('create', $resource['action']);
            $this->assertSame('keep', primary_resource::run(...array_merge($resourceparams, [true, '', false]))['action']);
            $deleteparams = [
                (int)$course->id, (int)$chaptercmid, $chapterid, $resource['resourcecmid'],
                $resourceparams[5], hash('sha256', $content),
            ];
            $deletepreview = primary_resource_delete::run(...array_merge($deleteparams, [true, '', false]));
            $deleted = primary_resource_delete::run(...array_merge(
                $deleteparams, [false, $deletepreview['planhash'], true]));
            $this->assertSame('delete', $deleted['action']);
            $this->assertFalse($DB->record_exists('course_modules', ['id' => $resource['resourcecmid']]));
            $resourceparams[5] = 'bcm:tutorial:' . substr(hash('sha256', $chapterid . ':english:html'), 0, 32);
            $this->expectExceptionMessage(get_string('primaryresourceinvalid', 'local_bosonancecoursemanager'));
            primary_resource::run(...array_merge($resourceparams, [true, '', false]));
        }
    }

    public function test_primary_tutorial_resource_is_guarded_checksum_bound_and_idempotent(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $course = $fixture[0];
        $chapterid = 'neet-ug:ncert:class11:physics:keph103';
        $chaptertitle = 'Motion in a Straight Line';
        $subject = course_create_section($course);
        course_update_section($course, $subject, ['name' => 'Physics', 'visible' => 0]);
        $created = create_module(chapter_pilot::module_data($course->id, (int)$subject->section,
            'subsection', $chaptertitle, 'bcm:shared-chapter:' . $chapterid));
        $chaptercm = get_coursemodule_from_id('subsection', $created->coursemodule, $course->id, false, MUST_EXIST);
        $content = '<html><body>Verified tutorial</body></html>';
        $sha256 = hash('sha256', $content);
        $parameters = [
            $course->id, $chaptercm->id, $chapterid, $chaptertitle, 'html',
            'bcm:tutorial:' . str_repeat('d', 32), 'keph103_neet_ug_english.html',
            base64_encode($content), $sha256,
        ];
        $before = $DB->count_records('course_modules', ['course' => $course->id]);
        $preview = external_api::clean_returnvalue(primary_tutorial_resource::execute_returns(),
            primary_tutorial_resource::execute(...$parameters));
        $this->assertSame('create', $preview['action']);
        $this->assertSame(0, $preview['resourcecmid']);
        $this->assertSame($before, $DB->count_records('course_modules', ['course' => $course->id]));

        set_config('enableprimarycontent', 1, 'local_bosonancecoursemanager');
        $result = external_api::clean_returnvalue(primary_tutorial_resource::execute_returns(),
            primary_tutorial_resource::execute(...array_merge($parameters, [false, $preview['planhash']])));
        $this->assertSame('create', $result['action']);
        $this->assertGreaterThan(0, $result['resourcecmid']);
        $resource = get_coursemodule_from_id('resource', $result['resourcecmid'], $course->id, false, MUST_EXIST);
        $file = get_file_storage()->get_area_files(
            \context_module::instance($resource->id)->id, 'mod_resource', 'content', 0, 'id', false);
        $this->assertCount(1, $file);
        $this->assertSame($content, reset($file)->get_content());

        $fresh = external_api::clean_returnvalue(primary_tutorial_resource::execute_returns(),
            primary_tutorial_resource::execute(...$parameters));
        $this->assertSame('keep', $fresh['action']);
        $this->assertSame($result['resourcecmid'], $fresh['resourcecmid']);
        $repeat = external_api::clean_returnvalue(primary_tutorial_resource::execute_returns(),
            primary_tutorial_resource::execute(...array_merge($parameters, [false, $fresh['planhash']])));
        $this->assertSame('keep', $repeat['action']);

        $changed = $parameters;
        $changedcontent = '<html><body>Updated tutorial</body></html>';
        $changed[7] = base64_encode($changedcontent);
        $changed[8] = hash('sha256', $changedcontent);
        $updatepreview = external_api::clean_returnvalue(primary_tutorial_resource::execute_returns(),
            primary_tutorial_resource::execute(...$changed));
        $this->assertSame('update', $updatepreview['action']);
        $this->assertSame($result['resourcecmid'], $updatepreview['resourcecmid']);
        try {
            primary_tutorial_resource::execute(...array_merge($changed, [false, str_repeat('f', 64), true]));
            $this->fail('A stale update plan must fail');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        try {
            primary_tutorial_resource::execute(...array_merge($changed, [false, $updatepreview['planhash']]));
            $this->fail('Updates must require explicit approval');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primaryresourceupdatedisabled', $exception->errorcode);
        }
        $updated = external_api::clean_returnvalue(primary_tutorial_resource::execute_returns(),
            primary_tutorial_resource::execute(...array_merge($changed, [false, $updatepreview['planhash'], true])));
        $this->assertSame('update', $updated['action']);
        $this->assertSame($result['resourcecmid'], $updated['resourcecmid']);
        $newfile = get_file_storage()->get_area_files(
            \context_module::instance($resource->id)->id, 'mod_resource', 'content', 0, 'id', false);
        $this->assertCount(1, $newfile);
        $this->assertSame($changedcontent, reset($newfile)->get_content());
        $afterupdate = external_api::clean_returnvalue(primary_tutorial_resource::execute_returns(),
            primary_tutorial_resource::execute(...$changed));
        $this->assertSame('keep', $afterupdate['action']);
    }

    public function test_primary_tutorial_deletion_requires_exact_identity_hash_and_approval(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $course = $fixture[0];
        $chapterid = 'neet-ug:ncert:class11:physics:keph103';
        $chaptertitle = 'Motion in a Straight Line';
        $subject = course_create_section($course);
        course_update_section($course, $subject, ['name' => 'Physics', 'visible' => 0]);
        $created = create_module(chapter_pilot::module_data($course->id, (int)$subject->section,
            'subsection', $chaptertitle, 'bcm:shared-chapter:' . $chapterid));
        $chaptercm = get_coursemodule_from_id('subsection', $created->coursemodule, $course->id, false, MUST_EXIST);
        $content = '<html><body>Managed tutorial</body></html>';
        $sha256 = hash('sha256', $content);
        $parameters = [
            $course->id, $chaptercm->id, $chapterid, $chaptertitle, 'html',
            'bcm:tutorial:' . str_repeat('f', 32), 'keph103_neet_ug_english.html',
            base64_encode($content), $sha256,
        ];
        set_config('enableprimarycontent', 1, 'local_bosonancecoursemanager');
        $resourcepreview = primary_tutorial_resource::execute(...$parameters);
        $createdresource = external_api::clean_returnvalue(primary_tutorial_resource::execute_returns(),
            primary_tutorial_resource::execute(...array_merge($parameters, [false, $resourcepreview['planhash']])));
        $deleteparameters = [
            $course->id, $chaptercm->id, $chapterid, $createdresource['resourcecmid'],
            $parameters[5], $sha256,
        ];
        $before = $DB->count_records('course_modules', ['course' => $course->id]);
        $wronghash = $deleteparameters;
        $wronghash[5] = str_repeat('a', 64);
        try {
            primary_tutorial_resource_delete::execute(...$wronghash);
            $this->fail('Deletion must reject an unreviewed content hash');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primaryresourcedeleteconflict', $exception->errorcode);
        }
        $unmanaged = $deleteparameters;
        $unmanaged[4] = 'custom:guide';
        try {
            primary_tutorial_resource_delete::execute(...$unmanaged);
            $this->fail('Deletion must reject an unmanaged idnumber');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primaryresourcedeleteconflict', $exception->errorcode);
        }
        $preview = external_api::clean_returnvalue(primary_tutorial_resource_delete::execute_returns(),
            primary_tutorial_resource_delete::execute(...$deleteparameters));
        $this->assertSame('delete', $preview['action']);
        $this->assertSame($before, $DB->count_records('course_modules', ['course' => $course->id]));
        try {
            primary_tutorial_resource_delete::execute(...array_merge(
                $deleteparameters, [false, $preview['planhash']]));
            $this->fail('Deletion must require explicit approval');
        } catch (\moodle_exception $exception) {
            $this->assertSame('primaryresourcedeletedisabled', $exception->errorcode);
        }
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $createdresource['resourcecmid']]));
        $childsectionid = $DB->get_field('course_sections', 'id', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $chaptercm->instance,
        ]);
        $DB->set_field('course_sections', 'name', 'Changed chapter', ['id' => $childsectionid]);
        try {
            primary_tutorial_resource_delete::execute(...array_merge(
                $deleteparameters, [false, $preview['planhash'], true]));
            $this->fail('A stale deletion plan must fail');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $DB->set_field('course_sections', 'name', $chaptertitle, ['id' => $childsectionid]);
        $freshpreview = primary_tutorial_resource_delete::execute(...$deleteparameters);
        $deleted = external_api::clean_returnvalue(primary_tutorial_resource_delete::execute_returns(),
            primary_tutorial_resource_delete::execute(...array_merge(
                $deleteparameters, [false, $freshpreview['planhash'], true])));
        $this->assertSame('delete', $deleted['action']);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $createdresource['resourcecmid']]));
    }

    public function test_primary_tutorial_resource_rejects_stale_or_disabled_writes(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $course = $fixture[0];
        $chapterid = 'neet-ug:ncert:class11:physics:keph103';
        $subject = course_create_section($course);
        course_update_section($course, $subject, ['name' => 'Physics', 'visible' => 0]);
        $created = create_module(chapter_pilot::module_data($course->id, (int)$subject->section,
            'subsection', 'Motion in a Straight Line', 'bcm:shared-chapter:' . $chapterid));
        $chaptercm = get_coursemodule_from_id('subsection', $created->coursemodule, $course->id, false, MUST_EXIST);
        $content = '<html><body>Verified tutorial</body></html>';
        $parameters = [
            $course->id, $chaptercm->id, $chapterid, 'Motion in a Straight Line', 'html',
            'bcm:tutorial:' . str_repeat('e', 32), 'keph103_neet_ug_english.html',
            base64_encode($content), hash('sha256', $content),
        ];
        $preview = external_api::clean_returnvalue(primary_tutorial_resource::execute_returns(),
            primary_tutorial_resource::execute(...$parameters));
        try {
            primary_tutorial_resource::execute(...array_merge($parameters, [false, $preview['planhash']]));
            $this->fail('Disabled tutorial writes must fail');
        } catch (\moodle_exception $exception) {
            $this->assertSame('sharedquizdisabled', $exception->errorcode);
        }
        set_config('enableprimarycontent', 1, 'local_bosonancecoursemanager');
        try {
            primary_tutorial_resource::execute(...array_merge($parameters, [false, str_repeat('f', 64)]));
            $this->fail('A stale tutorial plan must fail');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $this->assertFalse($DB->record_exists('resource', [
            'course' => $course->id, 'name' => 'Motion in a Straight Line (HTML)',
        ]));
    }

    private function shared_plan(array $fixture, bool $dryrun = true, string $hash = ''): array {
        [, $quiz, $context, $importid, $sha, $path] = $fixture;
        return external_api::clean_returnvalue(shared_bank_quiz::execute_returns(),
            shared_bank_quiz::execute($quiz->cmid, $context->id, $importid, $sha, $path, $dryrun, $hash));
    }

    public function test_shared_bank_population_reuses_entries_and_pins_versions_idempotently(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        [, $quiz, $bank] = $fixture;
        $count = $DB->count_records('question');
        $plan = $this->shared_plan($fixture);
        $this->assertFalse($DB->record_exists('quiz_slots', ['quizid' => $quiz->id]));
        $this->assertEquals([4, 2], array_column($plan['questions'], 'maxmark'));
        $result = $this->shared_plan($fixture, false, $plan['planhash']);
        $this->assertSame('keep', $result['action']);
        $this->assertEquals([1, 1], array_column($result['questions'], 'version'));
        $this->assertSame($count, $DB->count_records('question'));
        $using = \context_module::instance($quiz->cmid);
        $this->assertNotEquals($bank->id, $using->id);
        $references = $DB->get_records('question_references', ['usingcontextid' => $using->id]);
        $this->assertEqualsCanonicalizing(array_column($result['questions'], 'entryid'),
            array_column($references, 'questionbankentryid'));
        $this->assertEquals(6, $DB->get_field('quiz', 'grade', ['id' => $quiz->id]));
        $fresh = $this->shared_plan($fixture);
        $again = $this->shared_plan($fixture, false, $fresh['planhash']);
        $this->assertSame($result['questions'], $again['questions']);
        $this->assertSame(2, $DB->count_records('quiz_slots', ['quizid' => $quiz->id]));
    }

    public function test_shared_bank_source_hash_mismatch_is_rejected(): void {
        $fixture = $this->shared_fixture();
        $fixture[4] = str_repeat('a', 64);
        $this->expectExceptionMessage(get_string('sharedquizimports', 'local_bosonancecoursemanager'));
        $this->shared_plan($fixture);
    }

    public function test_shared_bank_modified_answers_invalidate_preview(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $plan = $this->shared_plan($fixture);
        $answers = $DB->get_records('question_answers', ['question' => $fixture[6]->id], 'id');
        $answer = reset($answers);
        $DB->set_field('question_answers', 'feedback', 'Changed after preview', ['id' => $answer->id]);
        $this->expectExceptionMessage(get_string('pilotstale', 'local_bosonancecoursemanager'));
        $this->shared_plan($fixture, false, $plan['planhash']);
    }

    public function test_shared_bank_refuses_unmanaged_target_and_attempts(): void {
        global $DB;

        $fixture = $this->shared_fixture();
        $DB->set_field('course_modules', 'idnumber', 'unmanaged', ['id' => $fixture[1]->cmid]);
        try {
            $this->shared_plan($fixture);
            $this->fail('Unmanaged target must fail');
        } catch (\moodle_exception $error) {
            $this->assertSame('sharedquizlocalonly', $error->errorcode);
        }
        $DB->set_field('course_modules', 'idnumber', 'bcm:shared-bank:' . str_replace('/', ':', $fixture[5]),
            ['id' => $fixture[1]->cmid]);
        $plan = $this->shared_plan($fixture);
        $this->shared_plan($fixture, false, $plan['planhash']);
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_attempt(
            $fixture[1]->id, $this->getDataGenerator()->create_user()->id);
        $this->expectExceptionMessage(get_string('sharedquizlocalonly', 'local_bosonancecoursemanager'));
        $this->shared_plan($fixture);
    }

    public function test_shared_bank_write_flag_and_bank_scope_are_required(): void {
        $fixture = $this->shared_fixture();
        $plan = $this->shared_plan($fixture);
        set_config('enablesharedquiz', 0, 'local_bosonancecoursemanager');
        try {
            $this->shared_plan($fixture, false, $plan['planhash']);
            $this->fail('Disabled shared quiz writes must fail');
        } catch (\moodle_exception $error) {
            $this->assertSame('sharedquizdisabled', $error->errorcode);
        }
        $fixture[2] = \context_module::instance($fixture[1]->cmid);
        $this->expectException(\moodle_exception::class);
        $this->shared_plan($fixture);
    }

    private function quiz_fixture(): array {
        global $DB, $USER;

        $course = $this->pilot_course();
        $plan = $this->pilot((int)$course->id);
        $objects = $this->pilot((int)$course->id, false, $plan['planhash']);
        $ids = array_column($objects['objects'], 'id', 'key');
        $cm = get_coursemodule_from_id('quiz', $ids['quiz'], $course->id, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $parent = question_get_top_category($context->id, true);
        foreach (explode('/', 'chapterwise-question-bank/neet-ug/ncert-old/class11/physics/keph1dd/keph101/english') as $name) {
            $parent = $generator->create_question_category([
                'name' => $name, 'parent' => $parent->id, 'contextid' => $context->id,
            ]);
        }
        $mcq = $generator->create_question('multichoice', null, ['category' => $parent->id, 'defaultmark' => 4]);
        $match = $generator->create_question('match', null, ['category' => $parent->id, 'defaultmark' => 2]);
        $importid = $DB->insert_record('local_bosonanceqbank_import', (object)[
            'previewid' => 0, 'userid' => $USER->id, 'contextid' => $context->id,
            'categoryid' => $parent->id, 'sha256' => hash('sha256', 'fixture'),
            'filename' => 'fixture.xml', 'questioncount' => 2,
            'questionids' => json_encode([(int)$mcq->id, (int)$match->id]),
            'duplicateoverride' => 0, 'timecreated' => time(),
        ]);
        return [$course, $cm, (int)$importid, $mcq, $match];
    }

    private function quiz_plan(int $courseid, int $importid, bool $dryrun = true, string $hash = ''): array {
        return external_api::clean_returnvalue(pilot_quiz::execute_returns(),
            pilot_quiz::execute($courseid, [$importid], $dryrun, $hash));
    }

    public function test_quiz_preview_is_readonly_and_preserves_types_and_marks(): void {
        global $DB;

        [$course, $cm, $importid] = $this->quiz_fixture();
        $plan = $this->quiz_plan((int)$course->id, $importid);
        $this->assertSame('populate', $plan['action']);
        $this->assertSame(2, $plan['questioncount']);
        $this->assertEquals(6, $plan['totalmarks']);
        $this->assertSame(['multichoice', 'match'], array_column($plan['questions'], 'qtype'));
        $this->assertEquals([4, 2], array_column($plan['questions'], 'maxmark'));
        $this->assertFalse($DB->record_exists('quiz_slots', ['quizid' => $cm->instance]));
    }

    public function test_quiz_population_pins_versions_and_repeats_without_duplicates(): void {
        global $DB;

        [$course, $cm, $importid] = $this->quiz_fixture();
        $plan = $this->quiz_plan((int)$course->id, $importid);
        $result = $this->quiz_plan((int)$course->id, $importid, false, $plan['planhash']);
        $this->assertSame('keep', $result['action']);
        $this->assertEquals([1, 1], array_column($result['questions'], 'version'));
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $this->assertSame(quiz_pilot::NAME, $quiz->name);
        $this->assertEquals(6, $quiz->grade);
        $this->assertEquals(6, $quiz->sumgrades);
        $fresh = $this->quiz_plan((int)$course->id, $importid);
        $again = $this->quiz_plan((int)$course->id, $importid, false, $fresh['planhash']);
        $this->assertSame($result['questions'], $again['questions']);
        $this->assertSame(2, $DB->count_records('quiz_slots', ['quizid' => $quiz->id]));
        $chapter = $this->pilot((int)$course->id);
        $this->assertSame(['keep'], array_values(array_unique(array_column($chapter['objects'], 'action'))));
    }

    public function test_quiz_rejects_answer_edits_after_preview(): void {
        global $DB;

        [$course, $cm, $importid, $mcq] = $this->quiz_fixture();
        $plan = $this->quiz_plan((int)$course->id, $importid);
        $answers = $DB->get_records('question_answers', ['question' => $mcq->id], 'id');
        $DB->set_field('question_answers', 'feedback', 'Modified feedback', ['id' => reset($answers)->id]);
        try {
            $this->quiz_plan((int)$course->id, $importid, false, $plan['planhash']);
            $this->fail('Edited answer must invalidate reviewed plan');
        } catch (\moodle_exception $e) {
            $this->assertSame('pilotstale', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('quiz_slots', ['quizid' => $cm->instance]));
    }

    public function test_quiz_refuses_imports_from_another_context(): void {
        global $DB;

        [$course, $cm, $importid] = $this->quiz_fixture();
        $DB->set_field('local_bosonanceqbank_import', 'contextid', \context_system::instance()->id, ['id' => $importid]);
        $this->expectExceptionMessage(get_string('pilotimports', 'local_bosonancecoursemanager'));
        $this->quiz_plan((int)$course->id, $importid);
    }

    public function test_quiz_does_not_replace_drifted_slot_marks(): void {
        global $DB;

        [$course, $cm, $importid] = $this->quiz_fixture();
        $plan = $this->quiz_plan((int)$course->id, $importid);
        $this->quiz_plan((int)$course->id, $importid, false, $plan['planhash']);
        $DB->set_field('quiz_slots', 'maxmark', 1, ['quizid' => $cm->instance, 'slot' => 1]);
        $this->expectExceptionMessage(get_string('pilotquizconflict', 'local_bosonancecoursemanager'));
        $this->quiz_plan((int)$course->id, $importid);
    }

    public function test_quiz_refuses_courses_with_attempts_even_without_enrolments(): void {
        [$course, $cm, $importid] = $this->quiz_fixture();
        $plan = $this->quiz_plan((int)$course->id, $importid);
        $this->quiz_plan((int)$course->id, $importid, false, $plan['planhash']);
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_attempt(
            $cm->instance, $this->getDataGenerator()->create_user()->id);
        $this->expectExceptionMessage(get_string('pilotlocalonly', 'local_bosonancecoursemanager'));
        $this->quiz_plan((int)$course->id, $importid);
    }

    private function pilot_course(): \stdClass {
        global $CFG;

        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        set_config('enablepilot', 1, 'local_bosonancecoursemanager');
        return $this->getDataGenerator()->create_course([
            'format' => 'topics', 'numsections' => 1, 'visible' => 0,
            'idnumber' => chapter_pilot::COURSE_IDNUMBER,
        ]);
    }

    private function pilot(int $courseid, bool $dryrun = true, string $hash = ''): array {
        return external_api::clean_returnvalue(pilot_chapter::execute_returns(), pilot_chapter::execute(
            $courseid, base64_encode('<html><body>Pilot tutorial</body></html>'),
            base64_encode("%PDF-1.4\nPilot fixture"), $dryrun, $hash
        ));
    }

    public function test_pilot_dryrun_does_not_create_course_content(): void {
        global $DB;

        $course = $this->pilot_course();
        $sections = $DB->count_records('course_sections', ['course' => $course->id]);
        $events = $this->redirectEvents();
        $plan = $this->pilot((int)$course->id);
        $this->assertTrue($plan['dryrun']);
        $this->assertCount(5, $plan['objects']);
        $this->assertSame(['create'], array_values(array_unique(array_column($plan['objects'], 'action'))));
        $this->assertEquals($sections, $DB->count_records('course_sections', ['course' => $course->id]));
        $this->assertFalse($DB->record_exists('course_modules', ['course' => $course->id]));
        $this->assertFalse($DB->record_exists('local_bcm_subjects', ['courseid' => $course->id]));
        $this->assertCount(0, $events->get_events());
    }

    public function test_pilot_creates_nested_resources_and_empty_quiz_idempotently(): void {
        global $DB;

        $course = $this->pilot_course();
        $plan = $this->pilot((int)$course->id);
        $result = $this->pilot((int)$course->id, false, $plan['planhash']);
        $ids = array_column($result['objects'], 'id', 'key');
        $subject = $DB->get_record('course_sections', ['id' => $ids['subject']], '*', MUST_EXIST);
        $chaptercm = get_coursemodule_from_id('subsection', $ids['chapter'], $course->id, false, MUST_EXIST);
        $chapter = $DB->get_record('course_sections', [
            'component' => 'mod_subsection', 'itemid' => $chaptercm->instance,
        ], '*', MUST_EXIST);
        $this->assertEquals($subject->id, $chaptercm->section);
        foreach (['html', 'pdf', 'quiz'] as $key) {
            $cm = get_coursemodule_from_id('', $ids[$key], $course->id, false, MUST_EXIST);
            $this->assertEquals($chapter->id, $cm->section);
            $this->assertEquals(0, $cm->visible);
        }
        $file = get_file_storage()->get_file(\context_module::instance($ids['html'])->id,
            'mod_resource', 'content', 0, '/', 'keph101_neet_ug_english.html');
        $this->assertSame('<html><body>Pilot tutorial</body></html>', $file->get_content());
        $quizcm = get_coursemodule_from_id('quiz', $ids['quiz'], $course->id, false, MUST_EXIST);
        $this->assertFalse($DB->record_exists('quiz_slots', ['quizid' => $quizcm->instance]));
        $next = $this->pilot((int)$course->id);
        $this->assertSame(['keep'], array_values(array_unique(array_column($next['objects'], 'action'))));
        $again = $this->pilot((int)$course->id, false, $next['planhash']);
        $this->assertSame($result['objects'], $again['objects']);
        $this->assertEquals(4, $DB->count_records('course_modules', ['course' => $course->id]));
    }

    public function test_pilot_rejects_stale_plan_without_creating_modules(): void {
        global $DB;

        $course = $this->pilot_course();
        try {
            $this->pilot((int)$course->id, false, str_repeat('0', 64));
            $this->fail('Stale plan must be refused');
        } catch (\moodle_exception $e) {
            $this->assertSame('pilotstale', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('course_modules', ['course' => $course->id]));
    }

    public function test_pilot_writes_are_disabled_by_default(): void {
        $course = $this->pilot_course();
        unset_config('enablepilot', 'local_bosonancecoursemanager');
        $plan = $this->pilot((int)$course->id);
        $this->expectExceptionMessage(get_string('pilotdisabled', 'local_bosonancecoursemanager'));
        $this->pilot((int)$course->id, false, $plan['planhash']);
    }

    public function test_pilot_refuses_nonlocal_sites(): void {
        global $CFG;

        $course = $this->pilot_course();
        $CFG->wwwroot = 'https://example.invalid';
        $this->expectExceptionMessage(get_string('pilotlocalonly', 'local_bosonancecoursemanager'));
        $this->pilot((int)$course->id);
    }

    public function test_pilot_refuses_enrolled_courses(): void {
        $course = $this->pilot_course();
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $course->id);
        $this->expectExceptionMessage(get_string('pilotlocalonly', 'local_bosonancecoursemanager'));
        $this->pilot((int)$course->id);
    }

    public function test_pilot_refuses_visible_courses(): void {
        global $DB;

        $course = $this->pilot_course();
        $DB->set_field('course', 'visible', 1, ['id' => $course->id]);
        $this->expectExceptionMessage(get_string('pilotlocalonly', 'local_bosonancecoursemanager'));
        $this->pilot((int)$course->id);
    }

    public function test_pilot_rejects_different_assets_for_reviewed_plan(): void {
        global $DB;

        $course = $this->pilot_course();
        $plan = $this->pilot((int)$course->id);
        try {
            pilot_chapter::execute((int)$course->id, base64_encode('<html>Different tutorial</html>'),
                base64_encode("%PDF-1.4\nPilot fixture"), false, $plan['planhash']);
            $this->fail('Different assets must invalidate the plan');
        } catch (\moodle_exception $e) {
            $this->assertSame('pilotstale', $e->errorcode);
        }
        $this->assertFalse($DB->record_exists('course_modules', ['course' => $course->id]));
    }

    public function test_pilot_detects_modified_file_bytes(): void {
        $course = $this->pilot_course();
        $plan = $this->pilot((int)$course->id);
        $applied = $this->pilot((int)$course->id, false, $plan['planhash']);
        $ids = array_column($applied['objects'], 'id', 'key');
        $contextid = \context_module::instance($ids['html'])->id;
        $fs = get_file_storage();
        $fs->delete_area_files($contextid, 'mod_resource', 'content', 0);
        $fs->create_file_from_string([
            'contextid' => $contextid, 'component' => 'mod_resource', 'filearea' => 'content',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'keph101_neet_ug_english.html',
        ], '<html>Manual replacement</html>');
        $this->expectExceptionMessage(get_string('pilotconflict', 'local_bosonancecoursemanager'));
        $this->pilot((int)$course->id);
    }

    public function test_pilot_refuses_unmanaged_name_collisions(): void {
        global $DB;

        $course = $this->pilot_course();
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1]);
        course_update_section($course, $section, ['name' => 'Physics']);
        $this->expectExceptionMessage(get_string('pilotconflict', 'local_bosonancecoursemanager'));
        $this->pilot((int)$course->id);
    }

    public function test_pilot_does_not_overwrite_modified_resources(): void {
        global $DB;

        $course = $this->pilot_course();
        $plan = $this->pilot((int)$course->id);
        $applied = $this->pilot((int)$course->id, false, $plan['planhash']);
        $ids = array_column($applied['objects'], 'id', 'key');
        $cm = get_coursemodule_from_id('resource', $ids['html'], $course->id, false, MUST_EXIST);
        $DB->set_field('resource', 'name', 'Manually edited tutorial', ['id' => $cm->instance]);
        $this->expectExceptionMessage(get_string('pilotconflict', 'local_bosonancecoursemanager'));
        $this->pilot((int)$course->id);
    }

    public function test_non_admin_cannot_provision_pilot(): void {
        $course = $this->pilot_course();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectExceptionMessage(get_string('adminrequired', 'local_bosonancecoursemanager'));
        $this->pilot((int)$course->id);
    }

    public function test_list_catalog_returns_categories_and_courses(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $category = $this->getDataGenerator()->create_category([
            'name' => 'Course manager test category',
            'idnumber' => 'course-manager-test',
        ]);
        $course = $this->getDataGenerator()->create_course([
            'category' => $category->id,
            'fullname' => 'Course manager test course',
            'shortname' => 'course-manager-test',
            'idnumber' => 'course-manager-test-course',
            'lang' => 'en',
        ]);

        $result = external_api::clean_returnvalue(list_catalog::execute_returns(), list_catalog::execute());
        $categories = array_column($result['categories'], null, 'id');
        $courses = array_column($result['courses'], null, 'id');

        $this->assertArrayHasKey($category->id, $categories);
        $this->assertSame('course-manager-test', $categories[$category->id]['idnumber']);
        $this->assertArrayHasKey($course->id, $courses);
        $this->assertSame((int)$category->id, $courses[$course->id]['categoryid']);
        $this->assertSame('course-manager-test-course', $courses[$course->id]['idnumber']);
        $this->assertSame('en', $courses[$course->id]['lang']);
    }

    public function test_non_admin_cannot_list_catalog(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('adminrequired', 'local_bosonancecoursemanager'));
        list_catalog::execute();
    }
}
