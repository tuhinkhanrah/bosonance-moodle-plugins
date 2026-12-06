<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

use local_bosonancecoursemanager\external\catalog_operation as catalog_endpoint;

final class catalog_content_test extends \advanced_testcase {
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        foreach (['enablecatalogoperations', 'enableprimarystructure', 'enableprimarycontent',
                'enablecoursestructure', 'enableassessmentquiz'] as $setting) {
            set_config($setting, 1, 'local_bosonancecoursemanager');
        }
        $this->catalog(['kind' => 'category', 'identity' => 'bosonance-category-content',
            'idnumber' => 'bosonance-category-content', 'name' => 'Role content', 'parentid' => 0,
            'description' => '']);
    }

    private function catalog(array $data): array {
        $json = json_encode($data, JSON_THROW_ON_ERROR);
        $preview = catalog_endpoint::execute($json);
        return catalog_endpoint::execute($json, false, $preview['planhash']);
    }

    private function course(string $role = 'subject', array $overrides = []): \stdClass {
        global $DB;
        $identity = 'bosonance-course-content-' . $role;
        $data = array_replace([
            'kind' => 'course', 'identity' => $identity, 'idnumber' => $identity,
            'fullname' => 'Role ' . $role, 'shortname' => 'role-' . $role,
            'categoryid' => 'bosonance-category-content', 'role' => $role, 'exam' => 'neet-ug',
            'language' => 'english', 'deliveryprofile' => 'online',
            'sourceset' => $role === 'subject' ? 'ncert' : '',
            'curriculumclass' => $role === 'subject' ? 11 : null,
            'subject' => $role === 'subject' ? 'physics' : '', 'summary' => '', 'general' => '',
        ], $overrides);
        $created = $this->catalog($data);
        return $DB->get_record('course', ['id' => $created['objectid']], '*', MUST_EXIST);
    }

    private function structure(\stdClass $course, bool $assessment = false, string $subject = 'physics'): array {
        $desired = ['course_identity' => $course->idnumber,
            'sections' => $assessment ? [] : [['id' => $subject, 'title' => ucfirst($subject), 'chapters' => []]],
            'assessment_sections' => $assessment ? [
                ['id' => 'full-length-mock-tests', 'title' => 'Full Length Mock Tests'],
                ['id' => 'previous-year-papers', 'title' => 'Previous Year Papers'],
            ] : []];
        $json = json_encode($desired, JSON_THROW_ON_ERROR);
        $hash = str_repeat('a', 64);
        $preview = course_structure::run((int)$course->id, $hash, $json, true, '');
        $this->assertSame([], $preview['blockers']);
        return course_structure::run((int)$course->id, $hash, $json, false, $preview['planhash']);
    }

    private function chapter(\stdClass $course, string $language = 'english',
            string $chapterid = 'neet-ug:ncert:class11:physics:keph101',
            string $title = 'Units and Measurements'): array {
        $key = $chapterid . ':' . $language;
        $params = [(int)$course->id, str_repeat('a', 64), $chapterid, $title,
            'bcm:chapter:' . substr(hash('sha256', $key), 0, 32),
            'bcm:quiz:' . substr(hash('sha256', $key), 0, 32)];
        $preview = primary_chapter::run(...array_merge($params, [true, '', false]));
        $created = primary_chapter::run(...array_merge($params, [false, $preview['planhash'], false]));
        return [$params, $created];
    }

    private function groupedStructure(string $identity, string $chapterid, string $title,
            string $chapteridentity, array $activities = []): array {
        $groups = [];
        foreach ([
            ['notes', 'Chapter Notes/Tutorials', $activities],
            ['practice', 'Chapter Practice/Mock Tests', []],
            ['exemplar', 'NCERT Exemplar Test', []],
        ] as [$groupid, $grouptitle, $groupactivities]) {
            $groups[] = [
                'id' => $groupid, 'title' => $grouptitle,
                'idnumber' => 'bcm:group:' . substr(
                    hash('sha256', $chapterid . ':english:' . $groupid), 0, 32),
                'activities' => $groupactivities,
            ];
        }
        return [
            'course_identity' => $identity, 'layout' => 'chapter-groups',
            'sections' => [[
                'id' => $chapterid, 'title' => $title, 'idnumber' => $chapteridentity, 'groups' => $groups,
            ]],
            'assessment_sections' => [],
        ];
    }

    private function import(string $path): array {
        global $CFG, $DB, $USER;
        require_once($CFG->libdir . '/questionlib.php');
        $bankcourse = $this->getDataGenerator()->create_course();
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $bankcourse->id]);
        $context = \context_module::instance($bank->cmid);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = question_get_top_category($context->id, true);
        foreach (explode('/', $path) as $segment) {
            $category = $generator->create_question_category([
                'name' => $segment, 'parent' => $category->id, 'contextid' => $context->id,
            ]);
        }
        $question = $generator->create_question('multichoice', null, [
            'category' => $category->id, 'defaultmark' => 4,
        ]);
        $sha = hash('sha256', $path);
        $id = $DB->insert_record('local_bosonanceqbank_import', (object)[
            'previewid' => 0, 'userid' => $USER->id, 'contextid' => $context->id,
            'categoryid' => $category->id, 'sha256' => $sha, 'filename' => 'role-source.xml',
            'questioncount' => 1, 'questionids' => json_encode([(int)$question->id]),
            'duplicateoverride' => 0, 'timecreated' => time(),
        ]);
        return [(int)$context->id, (int)$id, $sha];
    }

    public function test_class11_english_offering_subjects_and_assessments(): void {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/enrol/meta/locallib.php');
        set_config('enrol_plugins_enabled', 'manual,meta');
        $summary = '<p>English HTML/PDF tutorials and online tests.</p>';
        $general = '<p>Start with the subject tutorials, then attempt the tests.</p>';
        $makecourse = function(string $role, string $shortname, array $selection = []) use ($summary, $general) {
            $identity = 'bosonance-course-' . $shortname;
            return $this->course($role, array_replace([
                'identity' => $identity, 'idnumber' => $identity, 'shortname' => $shortname,
                'fullname' => $shortname, 'summary' => $summary, 'general' => $general,
            ], $selection));
        };
        $hub = $makecourse('hub', 'neet-ug-class11-english-online');
        $sample = $makecourse('sample', 'neet-ug-free-sample-english-online');
        $targets = [];
        $questions = [];
        foreach ([
            [11, 'biology', 'kebo101', 'The Living World'],
            [11, 'physics', 'keph101', 'Units and Measurements'],
            [11, 'chemistry', 'kech101', 'Some Basic Concepts of Chemistry'],
            [12, 'biology', 'lebo101', 'Sexual Reproduction in Flowering Plants'],
            [12, 'physics', 'leph101', 'Electric Charges and Fields'],
            [12, 'chemistry', 'lech101', 'Solutions'],
        ] as [$level, $subject, $code, $title]) {
            $course = $makecourse('subject', "neet-ug-ncert-class{$level}-{$subject}-english-online",
                ['curriculumclass' => $level, 'subject' => $subject]);
            $targets[] = $course;
            $this->structure($course, false, $subject);
            $chapterid = "neet-ug:ncert:class{$level}:{$subject}:{$code}";
            [$chapter, $created] = $this->chapter($course, 'english', $chapterid, $title);
            foreach (['html' => '<html><body>English tutorial fixture</body></html>',
                    'pdf' => "%PDF-1.4\n%%EOF\n"] as $role => $content) {
                $params = [(int)$course->id, $created['chaptercmid'], $chapterid, $title, $role,
                    'bcm:tutorial:' . substr(hash('sha256', $chapterid . ':english:' . $role), 0, 32),
                    'tutorial.' . $role, base64_encode($content), hash('sha256', $content)];
                $preview = primary_resource::run(...array_merge($params, [true, '', false]));
                $result = primary_resource::run(...array_merge($params, [false, $preview['planhash'], false]));
                $this->assertSame('create', $result['action']);
                $this->assertSame('keep', primary_resource::run(...array_merge($params, [true, '', false]))['action']);
            }
            $path = "chapterwise-question-bank/neet-ug/ncert/class{$level}/{$subject}/mcq/{$code}/english";
            [$context, $importid, $sha] = $this->import($path);
            $questions[] = (int)json_decode($DB->get_field(
                'local_bosonanceqbank_import', 'questionids', ['id' => $importid]), true)[0];
            $params = [(int)$course->id, $created['chaptercmid'], $chapterid, $title,
                $chapter[5], $title . ' - Chapter Quiz', $context, $path,
                [['importid' => $importid, 'sha256' => $sha]]];
            $preview = primary_quiz::run(...array_merge($params, [true, '']));
            $result = primary_quiz::run(...array_merge($params, [false, $preview['planhash']]));
            $this->assertSame('populate', $result['action']);
            $this->assertEquals(4, $result['questions'][0]['maxmark']);
            $this->assertSame('keep', primary_quiz::run(...array_merge($params, [true, '']))['action']);
            $this->assertSame([$subject], array_values($DB->get_fieldset_select(
                'local_bcm_subjects', 'subjectkey', 'courseid = ?', [$course->id])));
            $this->assertEquals(1, $DB->count_records('quiz', ['course' => $course->id]));
        }
        $assessment = $makecourse('assessment', 'neet-ug-english-exam-assessments-online');
        $targets[] = $assessment;
        $this->structure($assessment, true);
        foreach ([
            ['full-mock', 'full-length-mock-papers/neet-ug/2027/english/test_001/full_paper'],
            ['previous-year', 'previous-year-question-bank/neet-ug/2026/neet-ug-2026/english'],
        ] as [$kind, $path]) {
            [$context, $importid, $sha] = $this->import($path);
            $questionid = (int)json_decode($DB->get_field(
                'local_bosonanceqbank_import', 'questionids', ['id' => $importid]), true)[0];
            $questions[] = $questionid;
            $DB->set_field('question', 'penalty', 0, ['id' => $questionid]);
            $wronganswer = $DB->get_record_sql(
                'SELECT * FROM {question_answers} WHERE question = ? AND fraction = 0 ORDER BY id',
                [$questionid], IGNORE_MULTIPLE);
            $DB->set_field('question_answers', 'fraction', -0.25, ['id' => $wronganswer->id]);
            $answers = $DB->get_records('question_answers', ['question' => $questionid], 'id', 'id,fraction');
            $id = 'bcm:assessment:' . substr(hash('sha256', $assessment->idnumber . ':' . $kind . ':' . $path), 0, 32);
            $params = [(int)$assessment->id, $kind, $path, 'English ' . $kind, $id,
                $context, $importid, $sha, 60, 60];
            $preview = assessment_quiz::run(...array_merge($params, [true, '']));
            $result = assessment_quiz::run(...array_merge($params, [false, $preview['planhash']]));
            $this->assertSame('populate', $result['action']);
            $this->assertEquals(4, $result['questions'][0]['maxmark']);
            $this->assertSame('keep', assessment_quiz::run(...array_merge($params, [true, '']))['action']);
            $this->assertEquals(0, $DB->get_field('question', 'penalty', ['id' => $questionid]));
            $this->assertEquals($answers,
                $DB->get_records('question_answers', ['question' => $questionid], 'id', 'id,fraction'));
        }
        $this->assertEquals(2, $DB->count_records('quiz', ['course' => $assessment->id]));
        foreach (array_merge([$hub, $sample], $targets) as $course) {
            $this->assertEquals(0, $course->visible);
            $this->assertSame($summary, $course->summary);
            $this->assertSame($general, $DB->get_field(
                'course_sections', 'summary', ['course' => $course->id, 'section' => 0]));
        }
        foreach ($targets as $course) {
            $link = ['kind' => 'link', 'sourceid' => $hub->idnumber, 'targetid' => $course->idnumber];
            $created = $this->catalog($link);
            $this->assertSame('keep', $this->catalog($link)['action']);
            $instance = $DB->get_record('enrol', ['id' => $created['objectid']], '*', MUST_EXIST);
            $this->assertEquals($course->id, $instance->courseid);
            $this->assertEquals($hub->id, $instance->customint1);
        }
        $this->assertEquals(7, $DB->count_records('enrol', ['enrol' => 'meta', 'customint1' => $hub->id]));
        foreach ([$hub, $sample] as $course) {
            $this->assertEquals(0, $DB->count_records('quiz', ['course' => $course->id]));
            $this->assertEquals(0, $DB->count_records('enrol', ['enrol' => 'meta', 'courseid' => $course->id]));
        }
        $subscriber = $this->getDataGenerator()->create_user();
        $sampleuser = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($subscriber->id, $hub->id, 'student');
        $this->getDataGenerator()->enrol_user($sampleuser->id, $sample->id, 'student');
        foreach ($targets as $course) {
            enrol_meta_sync((int)$course->id, false);
            $context = \context_course::instance($course->id);
            $this->assertTrue(is_enrolled($context, $subscriber, '', true));
            $this->assertFalse(is_enrolled($context, $sampleuser, '', true));
        }
        $this->assertCount(8, array_unique($questions));
    }

    public function test_subject_uses_explicit_selection_without_combined_identity_or_other_sections(): void {
        global $DB;
        $course = $this->course('subject', ['language' => 'english-hindi']);
        $this->structure($course);
        [$params, $created] = $this->chapter($course, 'english+hindi');
        $this->assertSame('create', $created['action']);
        $this->assertSame('keep', primary_chapter::run(...array_merge($params, [true, '', false]))['action']);
        $this->assertSame(['physics'], array_values($DB->get_fieldset_select(
            'local_bcm_subjects', 'subjectkey', 'courseid = ?', [$course->id])));
        $this->assertFalse($DB->record_exists('local_bcm_courses', ['courseid' => $course->id]));
        $this->assertSame($course->idnumber, $DB->get_field('course', 'idnumber', ['id' => $course->id]));
        $this->assertSame(['physics', 'english+hindi'],
            primary_content::chapter_identity($course, $params[2]));
        $snapshot = external\inspect_managed::execute((int)$course->id);
        $snapshot = \core_external\external_api::clean_returnvalue(external\inspect_managed::execute_returns(), $snapshot);
        $this->assertSame($course->idnumber, $snapshot['course']['idnumber']);
        $this->assertSame([], $snapshot['warnings']);
        $this->assertCount(1, $snapshot['subjects']);
        $owner = $DB->get_record('local_bcm_catalog', ['kind' => 'course', 'objectid' => $course->id]);
        $DB->set_field('local_bcm_catalog', 'metadata',
            json_encode(json_decode($owner->metadata), JSON_PRETTY_PRINT), ['id' => $owner->id]);
        $this->assertNotSame($snapshot['snapshotsha256'],
            external\inspect_managed::execute((int)$course->id)['snapshotsha256']);
    }

    public function test_subject_rejects_mismatched_exam_source_class_and_subject(): void {
        $course = $this->course();
        foreach (['jee-main:ncert:class11:physics:keph101', 'neet-ug:syllabus:class11:physics:keph101',
                'neet-ug:ncert:class12:physics:keph101', 'neet-ug:ncert:class11:chemistry:kech101'] as $id) {
            try {
                primary_content::chapter_identity($course, $id);
                $this->fail('A chapter outside the explicit subject selection was accepted');
            } catch (\moodle_exception $e) {
                $this->assertSame('primarychapterinvalid', $e->errorcode);
            }
        }
    }

    public function test_role_structure_rejects_combined_layout(): void {
        $course = $this->course();
        $desired = ['course_identity' => $course->idnumber, 'sections' => [
            ['id' => 'physics', 'title' => 'Physics', 'chapters' => []],
            ['id' => 'chemistry', 'title' => 'Chemistry', 'chapters' => []],
        ], 'assessment_sections' => []];
        $preview = course_structure::run((int)$course->id, str_repeat('a', 64),
            json_encode($desired), true, '');
        $this->assertContains('unsupported-or-mismatched-course-layout', $preview['blockers']);
    }

    public function test_subject_chapter_groups_migrate_legacy_chapter_and_move_tutorial(): void {
        global $DB;
        $identity = 'bosonance-course-neet-ug-ncert-class11-physics-english-online';
        $course = $this->course('subject', [
            'identity' => $identity, 'idnumber' => $identity, 'shortname' => 'neet-physics-class11',
        ]);
        $chapterid = 'neet-ug:ncert:class11:physics:keph101';
        $title = 'Units and Measurements';
        $chapteridentity = 'bcm:chapter:' . substr(hash('sha256', $chapterid . ':english'), 0, 32);
        $quizid = 'bcm:quiz-pattern:' . substr(hash('sha256', $chapterid . ':english:standard_mcq'), 0, 32);
        $exemplarid = 'bcm:exemplar-quiz:' . substr(hash('sha256', $chapterid . ':english'), 0, 32);

        $content = '<html><body>Reviewed tutorial fixture</body></html>';
        $tutorialid = 'bcm:tutorial:' . substr(hash('sha256', $chapterid . ':english:html'), 0, 32);
        $pdfid = 'bcm:tutorial:' . substr(hash('sha256', $chapterid . ':english:pdf'), 0, 32);
        $legacydesired = [
            'course_identity' => $identity,
            'sections' => [['id' => 'physics', 'title' => 'Physics', 'chapters' => [[
                'idnumber' => $chapteridentity, 'title' => $title, 'activities' => [
                    ['idnumber' => $tutorialid, 'module' => 'resource', 'title' => 'HTML'],
                    ['idnumber' => $quizid, 'module' => 'quiz', 'title' => 'Standard MCQ'],
                ],
            ]]]],
            'assessment_sections' => [],
        ];
        $legacyjson = json_encode($legacydesired, JSON_THROW_ON_ERROR);
        $hash = str_repeat('a', 64);
        $legacypreview = course_structure::run((int)$course->id, $hash, $legacyjson, true, '');
        $this->assertSame([], $legacypreview['blockers']);
        course_structure::run((int)$course->id, $hash, $legacyjson, false, $legacypreview['planhash']);
        $legacychapter = module_identity::find((int)$course->id, $chapteridentity);
        $this->assertCount(1, $legacychapter);
        $tutorialparams = [(int)$course->id, (int)reset($legacychapter)->id, $chapterid, $title, 'html',
            $tutorialid, 'tutorial.html', base64_encode($content), hash('sha256', $content)];
        $tutorialpreview = primary_resource::run(...array_merge($tutorialparams, [true, '', false]));
        primary_resource::run(...array_merge($tutorialparams, [false, $tutorialpreview['planhash'], false]));
        $originaltutorial = module_identity::find((int)$course->id, $tutorialid);
        $originaltutorialid = (int)reset($originaltutorial)->id;
        $originalquiz = module_identity::find((int)$course->id, $quizid);
        $originalquizid = (int)reset($originalquiz)->id;

        $desired = $this->groupedStructure($identity, $chapterid, $title, $chapteridentity, [
            ['idnumber' => $tutorialid, 'module' => 'resource', 'title' => 'HTML'],
            ['idnumber' => $pdfid, 'module' => 'resource', 'title' => 'PDF'],
        ]);
        $desired['sections'][0]['groups'][1]['activities'][] =
            ['idnumber' => $quizid, 'module' => 'quiz', 'title' => 'Standard MCQ'];
        $desired['sections'][0]['groups'][2]['activities'][] =
            ['idnumber' => $exemplarid, 'module' => 'quiz', 'title' => 'NCERT Exemplar Mock'];
        $groups = $desired['sections'][0]['groups'];
        $json = json_encode($desired, JSON_THROW_ON_ERROR);
        $templatehash = str_repeat('e', 64);
        $preview = course_structure::run((int)$course->id, $templatehash, $json, true, '');
        $this->assertSame([], $preview['blockers']);
        $this->assertContains('move-chapter-activity:' . $tutorialid, $preview['operations']);
        $result = course_structure::run(
            (int)$course->id, $templatehash, $json, false, $preview['planhash']);
        $this->assertSame('applied', $result['action']);

        $chaptersection = $DB->get_record('course_sections', [
            'course' => $course->id, 'name' => $title, 'component' => null,
        ], '*', MUST_EXIST);
        $notescmid = module_identity::find((int)$course->id, $groups[0]['idnumber']);
        $notesmodule = reset($notescmid);
        $this->assertSame((int)$chaptersection->id, (int)$notesmodule->section);
        $noteschild = $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $notesmodule->instance,
        ], '*', MUST_EXIST);
        $tutorialcm = module_identity::find((int)$course->id, $tutorialid);
        $this->assertCount(1, $tutorialcm);
        $this->assertSame($originaltutorialid, (int)reset($tutorialcm)->id);
        $this->assertSame((int)$noteschild->id, (int)reset($tutorialcm)->section);
        $files = get_file_storage()->get_area_files(
            \context_module::instance($originaltutorialid)->id, 'mod_resource', 'content', 0, 'id', false);
        $this->assertCount(1, $files);
        $this->assertSame(hash('sha256', $content), hash('sha256', reset($files)->get_content()));
        $pdfcm = module_identity::find((int)$course->id, $pdfid);
        $this->assertCount(1, $pdfcm);
        $this->assertSame((int)$noteschild->id, (int)reset($pdfcm)->section);
        $practicecm = module_identity::find((int)$course->id, $groups[1]['idnumber']);
        $practice = reset($practicecm);
        $practicechild = $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $practice->instance,
        ], '*', MUST_EXIST);
        $quizcm = module_identity::find((int)$course->id, $quizid);
        $this->assertCount(1, $quizcm);
        $this->assertSame($originalquizid, (int)reset($quizcm)->id);
        $this->assertSame((int)$practicechild->id, (int)reset($quizcm)->section);
        $exemplarcm = module_identity::find((int)$course->id, $groups[2]['idnumber']);
        $exemplar = reset($exemplarcm);
        $exemplarchild = $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $exemplar->instance,
        ], '*', MUST_EXIST);
        $newquiz = module_identity::find((int)$course->id, $exemplarid);
        $this->assertCount(1, $newquiz);
        $this->assertSame((int)$exemplarchild->id, (int)reset($newquiz)->section);
        $tutorialparams[1] = (int)$notesmodule->id;
        $this->assertSame('keep', primary_resource::run(...array_merge($tutorialparams, [true, '', false]))['action']);
        $pdf = "%PDF-1.4\n%%EOF\n";
        $pdfparams = [(int)$course->id, (int)$notesmodule->id, $chapterid, $title, 'pdf',
            $pdfid, 'tutorial.pdf', base64_encode($pdf), hash('sha256', $pdf)];
        $pdfpreview = primary_resource::run(...array_merge($pdfparams, [true, '', false]));
        $this->assertSame('fill',
            primary_resource::run(...array_merge($pdfparams, [false, $pdfpreview['planhash'], false]))['action']);
        $path = 'chapterwise-question-bank/neet-ug/ncert/class11/physics/mcq/keph101/english';
        [$context, $importid, $sha] = $this->import($path);
        $quizparams = [(int)$course->id, (int)$practice->id, $chapterid, $title, $quizid, 'Standard MCQ',
            $context, $path, [['importid' => $importid, 'sha256' => $sha]]];
        $quizpreview = primary_quiz::run(...array_merge($quizparams, [true, '', 'pattern', 0, 0, 'standard_mcq']));
        $quizresult = primary_quiz::run(...array_merge(
            $quizparams, [false, $quizpreview['planhash'], 'pattern', 0, 0, 'standard_mcq']));
        $this->assertSame('populate', $quizresult['action']);
        $this->assertSame(1, $quizresult['questioncount']);
        $this->assertSame([], $DB->get_records('local_bcm_subjects', ['courseid' => $course->id]));
        $again = course_structure::run((int)$course->id, $templatehash, $json, true, '');
        $this->assertSame('keep', $again['action']);
        $this->assertSame('keep', course_structure::run(
            (int)$course->id, $templatehash, $json, false, $again['planhash'])['action']);
    }

    public function test_subject_chapter_groups_migrate_multiple_chapters_in_order(): void {
        global $DB;

        $identity = 'bosonance-course-neet-ug-ncert-class11-physics-english-online';
        $course = $this->course('subject', ['identity' => $identity, 'idnumber' => $identity]);
        $legacychapters = [];
        $groupedchapters = [];
        for ($index = 1; $index <= 5; $index++) {
            $chapterid = 'neet-ug:ncert:class11:physics:keph' . (100 + $index);
            $title = 'Chapter ' . $index;
            $chapteridentity = 'bcm:chapter:' . substr(hash('sha256', $chapterid . ':english'), 0, 32);
            $tutorialid = 'bcm:tutorial:' . substr(hash('sha256', $chapterid . ':english:html'), 0, 32);
            $tutorial = ['idnumber' => $tutorialid, 'module' => 'resource', 'title' => 'HTML'];
            $legacychapters[] = ['idnumber' => $chapteridentity, 'title' => $title, 'activities' => [$tutorial]];
            $groupedchapters[] = $this->groupedStructure(
                $identity, $chapterid, $title, $chapteridentity, [$tutorial])['sections'][0];
        }
        $legacy = ['course_identity' => $identity,
            'sections' => [['id' => 'physics', 'title' => 'Physics', 'chapters' => $legacychapters]],
            'assessment_sections' => []];
        $hash = str_repeat('a', 64);
        $json = json_encode($legacy, JSON_THROW_ON_ERROR);
        $preview = course_structure::run((int)$course->id, $hash, $json, true, '');
        $this->assertSame([], $preview['blockers']);
        course_structure::run((int)$course->id, $hash, $json, false, $preview['planhash']);
        $grouped = ['course_identity' => $identity, 'layout' => 'chapter-groups',
            'sections' => $groupedchapters, 'assessment_sections' => []];
        $json = json_encode($grouped, JSON_THROW_ON_ERROR);
        $preview = course_structure::run((int)$course->id, $hash, $json, true, '');
        $this->assertSame([], $preview['blockers']);
        course_structure::run((int)$course->id, $hash, $json, false, $preview['planhash']);
        $this->assertSame(5, $DB->count_records('local_bcm_chapters', ['courseid' => $course->id]));
        $again = course_structure::run((int)$course->id, $hash, $json, true, '');
        $this->assertSame('keep', $again['action']);
        $this->assertSame([], $again['blockers']);
    }

    public function test_subject_chapter_groups_block_existing_dual_mapping(): void {
        global $DB;

        $identity = 'bosonance-course-neet-ug-ncert-class11-physics-english-online';
        $course = $this->course('subject', ['identity' => $identity, 'idnumber' => $identity]);
        $this->structure($course);
        $chapterid = 'neet-ug:ncert:class11:physics:keph101';
        $title = 'Units and Measurements';
        [$chapter] = $this->chapter($course, 'english', $chapterid, $title);
        $section = course_create_section($course);
        course_update_section($course, $section, ['name' => $title, 'visible' => 0]);
        $DB->insert_record('local_bcm_chapters', (object)[
            'courseid' => $course->id, 'identity' => $chapter[4], 'sectionid' => $section->id,
        ]);
        $desired = $this->groupedStructure($identity, $chapterid, $title, $chapter[4]);
        $json = json_encode($desired, JSON_THROW_ON_ERROR);
        $hash = str_repeat('a', 64);
        $preview = course_structure::run((int)$course->id, $hash, $json, true, '');
        $this->assertContains('legacy-chapter-module-conflict:' . $chapter[4], $preview['blockers']);
        $this->expectException(\moodle_exception::class);
        course_structure::run((int)$course->id, $hash, $json, false, $preview['planhash']);
    }

    public function test_subject_chapter_groups_block_unmanaged_legacy_content(): void {
        global $DB;
        $identity = 'bosonance-course-neet-ug-ncert-class11-physics-english-online';
        $course = $this->course('subject', [
            'identity' => $identity, 'idnumber' => $identity, 'shortname' => 'neet-physics-class11',
        ]);
        $this->structure($course);
        $chapterid = 'neet-ug:ncert:class11:physics:keph101';
        [$chapter] = $this->chapter($course, 'english', $chapterid);

        $subject = $DB->get_record('local_bcm_subjects', [
            'courseid' => $course->id, 'subjectkey' => 'physics',
        ], '*', MUST_EXIST);
        $section = $DB->get_record('course_sections', ['id' => $subject->sectionid], '*', MUST_EXIST);
        $unmanaged = create_module(chapter_pilot::module_data(
            (int)$course->id, (int)$section->section, 'label', 'Unmanaged content', ''));

        $desired = $this->groupedStructure($identity, $chapterid, 'Units and Measurements', $chapter[4]);
        $preview = course_structure::run(
            (int)$course->id, str_repeat('f', 64), json_encode($desired, JSON_THROW_ON_ERROR), true, '');
        $this->assertSame('blocked', $preview['action']);
        $this->assertContains(
            'unmanaged-module-in-legacy-subject-section:' . $unmanaged->coursemodule, $preview['blockers']);
    }

    public function test_subject_tutorial_reuses_checksum_and_provenance_bound_hash_guards(): void {
        global $DB;
        $course = $this->course();
        [$chapter, $created] = $this->chapter($course);
        $html = '<html><body>Reviewed tutorial</body></html>';
        $params = [(int)$course->id, $created['chaptercmid'], $chapter[2], $chapter[3], 'html',
            'bcm:tutorial:' . substr(hash('sha256', $chapter[2] . ':english:html'), 0, 32),
            'tutorial.html', base64_encode($html), hash('sha256', $html)];
        $preview = primary_resource::run(...array_merge($params, [true, '', false]));
        $owner = $DB->get_record('local_bcm_catalog', ['kind' => 'course', 'objectid' => $course->id]);
        $DB->set_field('local_bcm_catalog', 'metadata',
            json_encode(json_decode($owner->metadata), JSON_PRETTY_PRINT), ['id' => $owner->id]);
        try {
            primary_resource::run(...array_merge($params, [false, $preview['planhash'], false]));
            $this->fail('A changed ownership snapshot did not invalidate the tutorial preview');
        } catch (\moodle_exception $e) {
            $this->assertSame('pilotstale', $e->errorcode);
        }
        $preview = primary_resource::run(...array_merge($params, [true, '', false]));
        $result = primary_resource::run(...array_merge($params, [false, $preview['planhash'], false]));
        $this->assertSame('create', $result['action']);
        $this->assertSame('keep', primary_resource::run(...array_merge($params, [true, '', false]))['action']);
        $params[8] = str_repeat('0', 64);
        $this->expectException(\moodle_exception::class);
        primary_resource::run(...array_merge($params, [true, '', false]));
    }

    public function test_subject_quiz_reuses_import_audit_marks_and_attempt_guard(): void {
        $course = $this->course();
        [$chapter, $created] = $this->chapter($course);
        $path = 'chapterwise-question-bank/neet-ug/ncert/class11/physics/mcq/keph101/english';
        [$context, $importid, $sha] = $this->import($path);
        $params = [(int)$course->id, $created['chaptercmid'], $chapter[2], $chapter[3],
            $chapter[5], $chapter[3] . ' - Chapter Quiz', $context, $path,
            [['importid' => $importid, 'sha256' => $sha]]];
        $preview = primary_quiz::run(...array_merge($params, [true, '']));
        $this->assertSame(1, $preview['questioncount']);
        $result = primary_quiz::run(...array_merge($params, [false, $preview['planhash']]));
        $this->assertSame('populate', $result['action']);
        $this->assertEquals(4, $result['questions'][0]['maxmark']);
        $this->assertSame('keep', primary_quiz::run(...array_merge($params, [true, '']))['action']);
        $invalid = $params;
        $invalid[8][0]['sha256'] = str_repeat('0', 64);
        try {
            primary_quiz::run(...array_merge($invalid, [true, '']));
            $this->fail('An unaudited source checksum was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('sharedquizimports', $e->errorcode);
        }
        $cm = get_coursemodule_from_id('quiz', $created['quizcmid'], $course->id);
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_attempt($cm->instance, $student->id);
        $this->expectException(\moodle_exception::class);
        primary_quiz::run(...array_merge($params, [true, '']));
    }

    public function test_standalone_assessment_reuses_audit_and_real_course_identity(): void {
        global $DB;
        $course = $this->course('assessment', ['exam' => 'jee-main', 'language' => 'english-hindi']);
        $this->structure($course, true);
        foreach ([
            ['previous-year', 'previous-year-question-bank/jee-main/2026/jee-main-2026/english_hindi'],
            ['full-mock', 'full-length-mock-papers/jee-main/2027/english_hindi/test_001/full_paper'],
        ] as [$kind, $path]) {
            [$context, $importid, $sha] = $this->import($path);
            $id = 'bcm:assessment:' . substr(hash('sha256', $course->idnumber . ':' . $kind . ':' . $path), 0, 32);
            $params = [(int)$course->id, $kind, $path, 'Reviewed ' . $kind, $id, $context, $importid, $sha, 60, 60];
            $preview = assessment_quiz::run(...array_merge($params, [true, '']));
            $this->assertSame('create', $preview['action']);
            $result = assessment_quiz::run(...array_merge($params, [false, $preview['planhash']]));
            $this->assertSame('populate', $result['action']);
            $this->assertEquals(4, $result['questions'][0]['maxmark']);
            $this->assertSame('keep', assessment_quiz::run(...array_merge($params, [true, '']))['action']);
        }
        $this->assertFalse($DB->record_exists('local_bcm_courses', ['courseid' => $course->id]));
        $this->assertSame($course->idnumber, $DB->get_field('course', 'idnumber', ['id' => $course->id]));
    }

    public function test_assessment_year_migration_preserves_attempts_and_quiz_identity(): void {
        global $DB;
        $course = $this->course('assessment', ['exam' => 'jee-main']);
        $this->structure($course, true);
        $path = 'previous-year-question-bank/jee-main/2025/22-01-2025/shift-1/paper/english';
        [$context, $importid, $sha] = $this->import($path);
        $id = 'bcm:assessment:' . substr(hash('sha256', $course->idnumber . ':previous-year:' . $path), 0, 32);
        $params = [(int)$course->id, 'previous-year', $path, '2025 - 22 Jan - Shift 1', $id,
            $context, $importid, $sha, 60, 60];
        $preview = assessment_quiz::run(...array_merge($params, [true, '']));
        $created = assessment_quiz::run(...array_merge($params, [false, $preview['planhash']]));
        $cm = get_coursemodule_from_id('quiz', $created['quizcmid'], $course->id, false, MUST_EXIST);
        $mockpath = 'full-length-mock-papers/jee-main/2028/english/test_001/paper1';
        [$mockcontext, $mockimport, $mocksha] = $this->import($mockpath);
        $mockid = 'bcm:assessment:' . substr(hash('sha256', $course->idnumber . ':full-mock:' . $mockpath), 0, 32);
        $mockparams = [(int)$course->id, 'full-mock', $mockpath, 'Mock Test 1', $mockid,
            $mockcontext, $mockimport, $mocksha, 60, 60];
        $mockpreview = assessment_quiz::run(...array_merge($mockparams, [true, '']));
        $mockresult = assessment_quiz::run(...array_merge($mockparams, [false, $mockpreview['planhash']]));
        $student = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_attempt($cm->instance, $student->id);
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $DB->insert_record('quiz_grades', (object)[
            'quiz' => $quiz->id, 'userid' => $student->id, 'grade' => 3, 'timemodified' => time(),
        ]);
        grade_update('mod/quiz', $course->id, 'mod', 'quiz', $quiz->id, 0,
            (object)['userid' => $student->id, 'rawgrade' => 3]);
        $gradeitem = $DB->get_record('grade_items', [
            'courseid' => $course->id, 'itemmodule' => 'quiz', 'iteminstance' => $quiz->id,
        ], '*', MUST_EXIST);
        $gradebook = $DB->get_records('grade_grades', ['itemid' => $gradeitem->id]);
        $attempts = $DB->get_records('quiz_attempts', ['quiz' => $quiz->id]);
        $slots = $DB->get_records('quiz_slots', ['quizid' => $quiz->id]);
        $grades = $DB->get_records('quiz_grades', ['quiz' => $quiz->id]);
        $groupid = assessment_year_structure::year_identity($course->idnumber, 'previous-year', '2025');
        $desired = ['course_identity' => $course->idnumber, 'layout' => 'assessment-years', 'sections' => [],
            'assessment_sections' => [
                ['id' => 'full-length-mock-tests', 'title' => 'Full Length Mock Tests', 'years' => [[
                    'year' => '2028',
                    'idnumber' => assessment_year_structure::year_identity($course->idnumber, 'full-mock', '2028'),
                    'activities' => [['idnumber' => $mockid, 'title' => 'Mock Test 1', 'categorypath' => $mockpath,
                        'expected_sha256' => $mocksha]],
                ]]],
                ['id' => 'previous-year-papers', 'title' => 'Previous Year Papers', 'years' => [[
                    'year' => '2025', 'idnumber' => $groupid,
                    'activities' => [['idnumber' => $id, 'title' => $params[3], 'categorypath' => $path,
                        'expected_sha256' => $sha]],
                ]]],
            ]];
        $json = json_encode($desired, JSON_THROW_ON_ERROR);
        $template = str_repeat('a', 64);
        $migration = course_structure::run((int)$course->id, $template, $json, true, '');
        $this->assertSame([], $migration['blockers']);
        $this->assertContains('move-assessment-quiz:' . $id, $migration['operations']);
        $DB->set_field('quiz', 'intro', 'Changed after preview', ['id' => $quiz->id]);
        try {
            course_structure::run((int)$course->id, $template, $json, false, $migration['planhash']);
            $this->fail('A stale migration preview must be rejected');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $migration = course_structure::run((int)$course->id, $template, $json, true, '');
        $quiz = $DB->get_record('quiz', ['id' => $quiz->id], '*', MUST_EXIST);
        $result = course_structure::run((int)$course->id, $template, $json, false, $migration['planhash']);
        $this->assertSame('applied', $result['action']);
        $matches = module_identity::find((int)$course->id, $groupid);
        $group = reset($matches);
        $child = $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $group->instance,
        ], '*', MUST_EXIST);
        $this->assertEquals($child->id, $DB->get_field('course_modules', 'section', ['id' => $cm->id]));
        $this->assertEquals($attempts, $DB->get_records('quiz_attempts', ['quiz' => $quiz->id]));
        $this->assertEquals($slots, $DB->get_records('quiz_slots', ['quizid' => $quiz->id]));
        $this->assertEquals($grades, $DB->get_records('quiz_grades', ['quiz' => $quiz->id]));
        $this->assertEquals($quiz, $DB->get_record('quiz', ['id' => $quiz->id], '*', MUST_EXIST));
        $this->assertEquals($gradeitem, $DB->get_record('grade_items', ['id' => $gradeitem->id], '*', MUST_EXIST));
        $this->assertEquals($gradebook, $DB->get_records('grade_grades', ['itemid' => $gradeitem->id]));
        $this->assertSame('keep', course_structure::run((int)$course->id, $template, $json, true, '')['action']);
        $this->assertSame('keep', assessment_quiz::run(...array_merge($params, [true, '']))['action']);
        $this->assertSame('keep', assessment_quiz::run(...array_merge($mockparams, [true, '']))['action']);
        $mockgroup = module_identity::find((int)$course->id, $desired['assessment_sections'][0]['years'][0]['idnumber']);
        $mockgroup = reset($mockgroup);
        $mockchild = $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $mockgroup->instance,
        ], '*', MUST_EXIST);
        $this->assertEquals($mockchild->id,
            $DB->get_field('course_modules', 'section', ['id' => $mockresult['quizcmid']]));
        $this->assertSame('keep', course_structure::run((int)$course->id, $template, $json, true, '')['action']);
        $this->getDataGenerator()->create_module('label', [
            'course' => $course->id, 'section' => $child->section, 'name' => 'Unmanaged',
        ]);
        $this->assertSame('blocked', course_structure::run((int)$course->id, $template, $json, true, '')['action']);
    }

    public function test_new_assessment_quizzes_are_created_in_reviewed_year_subsections(): void {
        global $DB;
        $course = $this->course('assessment', ['exam' => 'jee-advanced']);
        $params = [];
        $years = [];
        foreach ([['2026', '2026-2 english: test', '2026 - Paper 2'],
                ['2026', '2026-1-english', '2026 - Paper 1'],
                ['2025', '2025-1-english', '2025 - Paper 1']] as [$year, $paper, $name]) {
            $path = "previous-year-question-bank/jee-advanced/{$year}/{$paper}/english";
            [$context, $importid, $sha] = $this->import($path);
            $id = 'bcm:assessment:' . substr(hash('sha256', $course->idnumber . ':previous-year:' . $path), 0, 32);
            $params[] = [(int)$course->id, 'previous-year', $path, $name, $id, $context, $importid, $sha, 60, 60];
            if (!isset($years[$year])) {
                $years[$year] = ['year' => $year,
                    'idnumber' => assessment_year_structure::year_identity($course->idnumber, 'previous-year', $year),
                    'activities' => []];
            }
            $years[$year]['activities'][] = [
                'idnumber' => $id, 'title' => $name, 'categorypath' => $path, 'expected_sha256' => $sha,
            ];
        }
        $desired = ['course_identity' => $course->idnumber, 'layout' => 'assessment-years', 'sections' => [],
            'assessment_sections' => [
                ['id' => 'full-length-mock-tests', 'title' => 'Full Length Mock Tests', 'years' => []],
                ['id' => 'previous-year-papers', 'title' => 'Previous Year Papers', 'years' => array_values($years)],
            ]];
        $json = json_encode($desired, JSON_THROW_ON_ERROR);
        $template = str_repeat('a', 64);
        $preview = course_structure::run((int)$course->id, $template, $json, true, '');
        $this->assertSame([], $preview['blockers']);
        course_structure::run((int)$course->id, $template, $json, false, $preview['planhash']);
        foreach ($params as $quizparams) {
            $preview = assessment_quiz::run(...array_merge($quizparams, [true, '']));
            $result = assessment_quiz::run(...array_merge($quizparams, [false, $preview['planhash']]));
            $this->assertSame('populate', $result['action']);
        }
        $this->assertSame('keep', course_structure::run((int)$course->id, $template, $json, true, '')['action']);
        $map = $DB->get_record('local_bcm_subjects', [
            'courseid' => $course->id, 'subjectkey' => 'assessment:previous-year-papers',
        ], '*', MUST_EXIST);
        $sequence = $DB->get_field('course_sections', 'sequence', ['id' => $map->sectionid], MUST_EXIST);
        $ids = array_map('intval', explode(',', $sequence));
        $expected = [];
        foreach ($years as $group) {
            $matches = module_identity::find((int)$course->id, $group['idnumber']);
            $expected[] = (int)reset($matches)->id;
        }
        $this->assertSame($expected, $ids);
    }

    public function test_grouped_quiz_rejects_missing_year_and_binds_preview(): void {
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        $course = $this->course('assessment');
        $path = 'previous-year-question-bank/neet-ug/2026/paper/english';
        [$context, $importid, $sha] = $this->import($path);
        $id = 'bcm:assessment:' . substr(hash('sha256', $course->idnumber . ':previous-year:' . $path), 0, 32);
        $groupid = assessment_year_structure::year_identity($course->idnumber, 'previous-year', '2026');
        $params = [(int)$course->id, 'previous-year', $path, '2026', $id, $context, $importid, $sha, 60, 60];
        $desired = ['course_identity' => $course->idnumber, 'layout' => 'assessment-years', 'sections' => [],
            'assessment_sections' => [
                ['id' => 'full-length-mock-tests', 'title' => 'Full Length Mock Tests', 'years' => []],
                ['id' => 'previous-year-papers', 'title' => 'Previous Year Papers', 'years' => [
                    ['year' => '2026', 'idnumber' => $groupid, 'activities' => [
                        ['idnumber' => $id, 'title' => '2026', 'categorypath' => $path, 'expected_sha256' => $sha],
                    ]],
                ]],
            ]];
        $json = json_encode($desired, JSON_THROW_ON_ERROR);
        $preview = course_structure::run((int)$course->id, str_repeat('a', 64), $json, true, '');
        course_structure::run((int)$course->id, str_repeat('a', 64), $json, false, $preview['planhash']);
        $flatpreview = assessment_quiz::run(...array_merge($params, [true, '']));
        $grouppreview = assessment_quiz::run(...array_merge($params, [true, '', '', true]));
        $this->assertNotSame($flatpreview['planhash'], $grouppreview['planhash']);
        try {
            assessment_quiz::run(...array_merge($params, [false, $flatpreview['planhash'], '', true]));
            $this->fail('A preview with a different placement requirement was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('pilotstale', $e->errorcode);
        }
        $matches = module_identity::find((int)$course->id, $groupid);
        \core_courseformat\formatactions::cm($course->id)->delete((int)reset($matches)->id);
        try {
            assessment_quiz::run(...array_merge($params, [true, '', '', true]));
            $this->fail('A missing year subsection was accepted');
        } catch (\moodle_exception $e) {
            $this->assertSame('pilotquizconflict', $e->errorcode);
        }
    }

    public function test_assessment_rejects_cross_exam_or_language_source_before_import(): void {
        $course = $this->course('assessment');
        foreach (['previous-year-question-bank/jee-main/2026/paper/english',
                'previous-year-question-bank/neet-ug/2026/paper/english_hindi'] as $path) {
            $id = 'bcm:assessment:' . substr(hash('sha256', $course->idnumber . ':previous-year:' . $path), 0, 32);
            try {
                assessment_quiz::run((int)$course->id, 'previous-year', $path, '2026', $id,
                    1, 1, str_repeat('a', 64), 60, 60, true, '');
                $this->fail('A cross-exam/language assessment source was accepted');
            } catch (\moodle_exception $e) {
                $this->assertSame('sharedquizimports', $e->errorcode);
            }
        }
    }

    public function test_hubs_and_samples_reject_all_content_entrypoints(): void {
        foreach (['hub', 'sample'] as $role) {
            $course = $this->course($role);
            foreach ([['subject'], ['assessment'], ['subject', 'assessment']] as $roles) {
                try {
                    primary_chapter::guard_course((int)$course->id, true, $roles);
                    $this->fail('An unselected role accepted content');
                } catch (\moodle_exception $e) {
                    $this->assertSame('primarychapterconflict', $e->errorcode);
                }
            }
        }
    }
}
