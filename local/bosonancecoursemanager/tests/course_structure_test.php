<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class course_structure_test extends \advanced_testcase {
    public function test_chapter_group_plan_accepts_more_than_four_chapters(): void {
        $parse = new \ReflectionMethod(course_structure::class, 'parse_desired');
        $desired = [
            'course_identity' => 'bosonance-course-neet-ug-ncert-class11-physics-english-online',
            'layout' => 'chapter-groups',
            'sections' => [],
            'assessment_sections' => [],
        ];
        foreach (range(1, 5) as $number) {
            $chapterid = 'neet-ug:ncert:class11:physics:keph10' . $number;
            $groups = [];
            foreach ([
                'notes' => 'Chapter Notes/Tutorials',
                'practice' => 'Chapter Practice/Mock Tests',
                'exemplar' => 'NCERT Exemplar Test',
            ] as $id => $title) {
                $groups[] = [
                    'id' => $id,
                    'title' => $title,
                    'idnumber' => 'bcm:group:' . substr(hash('sha256', $chapterid . ':english:' . $id), 0, 32),
                    'activities' => [],
                ];
            }
            $desired['sections'][] = [
                'id' => $chapterid, 'title' => 'Chapter ' . $number,
                'idnumber' => 'bcm:chapter:' . substr(hash('sha256', $chapterid . ':english'), 0, 32),
                'groups' => $groups,
            ];
        }
        $this->assertSame($desired, $parse->invoke(null, json_encode($desired, JSON_THROW_ON_ERROR)));
    }

    public function test_legacy_plan_still_rejects_more_than_four_subjects(): void {
        $parse = new \ReflectionMethod(course_structure::class, 'parse_desired');
        $desired = [
            'course_identity' => 'neet-ug:ncert:class11:english',
            'sections' => array_fill(0, 5, []),
            'assessment_sections' => [],
        ];
        $this->expectException(\moodle_exception::class);
        $parse->invoke(null, json_encode($desired, JSON_THROW_ON_ERROR));
    }

    public function test_creates_ordered_structure_for_new_managed_course(): void {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        $identity = 'neet-ug:ncert:class12:english';
        $idnumber = 'bcm:course:' . substr(hash('sha256', $identity), 0, 32);
        $course = $this->getDataGenerator()->create_course([
            'fullname' => 'NEET Class 12', 'shortname' => 'TEST-C12',
            'idnumber' => $idnumber, 'format' => 'topics', 'visible' => 0,
            'numsections' => 0,
        ]);
        $DB->insert_record('local_bcm_courses', (object)[
            'courseid' => $course->id, 'identity' => $identity, 'idnumber' => $idnumber,
        ]);
        $id = static fn(string $kind, string $key): string =>
            'bcm:' . $kind . ':' . substr(hash('sha256', $key), 0, 32);
        $desired = [
            'course_identity' => $identity,
            'sections' => [
                ['id' => 'biology', 'title' => 'Biology', 'chapters' => [[
                    'idnumber' => $id('chapter', 'chapter'), 'title' => 'First Chapter',
                    'activities' => [
                        ['idnumber' => $id('tutorial', 'html'), 'module' => 'resource', 'title' => 'HTML'],
                        ['idnumber' => $id('tutorial', 'pdf'), 'module' => 'resource', 'title' => 'PDF'],
                        ['idnumber' => $id('label', 'heading'), 'module' => 'label', 'title' => 'Chapter Mock Tests'],
                        ['idnumber' => $id('quiz-pattern', 'quiz'), 'module' => 'quiz', 'title' => 'Standard MCQ'],
                    ],
                ]]],
                ['id' => 'physics', 'title' => 'Physics', 'chapters' => [[
                    'idnumber' => $id('chapter', 'second'), 'title' => 'Second Chapter',
                    'activities' => [
                        ['idnumber' => $id('exemplar-quiz', 'exemplar'), 'module' => 'quiz',
                         'title' => 'NCERT Exemplar Mock'],
                    ],
                ]]],
                ['id' => 'chemistry', 'title' => 'Chemistry', 'chapters' => []],
            ],
            'assessment_sections' => [
                ['id' => 'full-length-mock-tests', 'title' => 'Full Length Mock Tests'],
                ['id' => 'previous-year-papers', 'title' => 'Previous Year Papers'],
            ],
        ];
        $json = json_encode($desired, JSON_THROW_ON_ERROR);
        $hash = str_repeat('a', 64);
        $preview = course_structure::run($course->id, $hash, $json, true, '');
        $this->assertSame([], $preview['blockers']);
        set_config('enablecoursestructure', 1, 'local_bosonancecoursemanager');
        $result = course_structure::run($course->id, $hash, $json, false, $preview['planhash']);
        $this->assertSame('applied', $result['action']);
        $this->assertSame('keep', course_structure::run($course->id, $hash, $json, true, '')['action']);
        $resourcecm = $DB->get_record('course_modules', [
            'course' => $course->id, 'idnumber' => $id('tutorial', 'html'),
        ], '*', MUST_EXIST);
        $chaptercm = $DB->get_record('course_modules', [
            'course' => $course->id, 'idnumber' => $id('chapter', 'chapter'),
        ], '*', MUST_EXIST);
        foreach ([$chaptercm, $resourcecm] as $cm) {
            $managedidentity = $cm->idnumber;
            $nativeidnumber = 'external-' . $cm->id;
            $DB->set_field('course_modules', 'idnumber', $nativeidnumber, ['id' => $cm->id]);
            $DB->insert_record('local_bcm_modules', (object)[
                'courseid' => $course->id, 'cmid' => $cm->id, 'identity' => $managedidentity,
                'nativeidnumber' => $nativeidnumber, 'sectionid' => $cm->section,
                'modname' => $DB->get_field('modules', 'name', ['id' => $cm->module], MUST_EXIST),
            ]);
        }
        $mapped = course_structure::run($course->id, $hash, $json, true, '');
        $this->assertSame('keep', $mapped['action']);
        $this->assertSame([], $mapped['blockers']);
        $DB->set_field('resource', 'name', 'Unexpected Name', ['id' => $resourcecm->instance]);
        $changed = course_structure::run($course->id, $hash, $json, true, '');
        $this->assertSame('blocked', $changed['action']);
        $this->assertContains('managed-activity-conflict:' . $id('tutorial', 'html'), $changed['blockers']);
    }
}
