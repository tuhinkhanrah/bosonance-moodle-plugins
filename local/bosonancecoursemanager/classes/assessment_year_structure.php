<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class assessment_year_structure {
    public static function validate(array $desired): void {
        if ($desired['sections'] || count($desired['assessment_sections']) !== 2) {
            self::invalid();
        }
        $seen = [];
        foreach ($desired['assessment_sections'] as $section) {
            if (!isset($section['years']) || !is_array($section['years']) || !array_is_list($section['years'])
                    || isset($seen[$section['id']])) {
                self::invalid();
            }
            $seen[$section['id']] = true;
            $previous = null;
            $kind = $section['id'] === 'full-length-mock-tests' ? 'full-mock' : 'previous-year';
            foreach ($section['years'] as $group) {
                if (!is_array($group) || array_is_list($group)
                        || array_diff(array_keys($group), ['year', 'idnumber', 'activities'])
                        || !isset($group['year'], $group['idnumber'], $group['activities'])
                        || !is_string($group['year']) || !preg_match('/^[0-9]{4}$/D', $group['year'])
                        || ($previous !== null && $group['year'] >= $previous)
                        || !is_string($group['idnumber'])
                        || $group['idnumber'] !== self::year_identity($desired['course_identity'], $kind, $group['year'])
                        || !is_array($group['activities']) || !array_is_list($group['activities'])
                        || !$group['activities'] || isset($seen[$group['idnumber']])) {
                    self::invalid();
                }
                $previous = $group['year'];
                $seen[$group['idnumber']] = true;
                foreach ($group['activities'] as $activity) {
                    if (!is_array($activity) || array_is_list($activity)
                            || array_diff(array_keys($activity), ['idnumber', 'title', 'categorypath', 'expected_sha256'])
                            || !isset($activity['idnumber'], $activity['title'], $activity['categorypath'],
                                $activity['expected_sha256'])
                            || !is_string($activity['idnumber']) || !is_string($activity['title'])
                            || !is_string($activity['categorypath']) || !is_string($activity['expected_sha256'])
                            || !preg_match('/^[0-9a-f]{64}$/D', $activity['expected_sha256'])
                            || $activity['title'] === ''
                            || trim($activity['title']) !== $activity['title']
                            || mb_strlen($activity['title']) > 255
                            || clean_param($activity['title'], PARAM_TEXT) !== $activity['title']
                            || preg_match('/[\x00-\x1f\x7f]/', $activity['title'])
                            || !preg_match('~^[^/]+/[^/]+/' . $group['year'] . '(?:-(?:pi|pii))?/~D',
                                $activity['categorypath'])
                            || $activity['idnumber'] !== 'bcm:assessment:' . substr(hash('sha256',
                                $desired['course_identity'] . ':' . $kind . ':' . $activity['categorypath']), 0, 32)
                            || isset($seen[$activity['idnumber']])) {
                        self::invalid();
                    }
                    $seen[$activity['idnumber']] = true;
                }
            }
        }
    }

    public static function year_identity(string $courseidentity, string $kind, string $year): string {
        return 'bcm:assessment-year:' . substr(hash('sha256',
            $courseidentity . ':' . $kind . ':' . $year), 0, 32);
    }

    public static function bank_contexts(\stdClass $course, array $desired): array {
        global $DB;
        if (!$DB->get_manager()->table_exists('local_bosonanceqbank_import')) {
            self::conflict();
        }
        $contexts = [];
        foreach ($desired['assessment_sections'] as $section) {
            foreach ($section['years'] as $group) {
                foreach ($group['activities'] as $activity) {
                    if (!module_identity::find((int)$course->id, $activity['idnumber'])) {
                        continue;
                    }
                    foreach ($DB->get_records('local_bosonanceqbank_import', [
                        'sha256' => $activity['expected_sha256'], 'duplicateoverride' => 0,
                    ], 'id ASC') as $audit) {
                        $contexts[(int)$audit->contextid] = (int)$audit->contextid;
                    }
                }
            }
        }
        sort($contexts, SORT_NUMERIC);
        return $contexts;
    }

    public static function inspect(\stdClass $course, \stdClass $owner, array $desired): array {
        global $DB;

        $catalog = catalog_provenance::course((int)$course->id, ['assessment']);
        if (!$catalog || $catalog['owner']->identity !== $owner->identity) {
            self::conflict();
        }
        $exam = $catalog['metadata']['exam'];
        $language = str_replace('+', '_', catalog_provenance::language($catalog['metadata']));
        $groups = [];
        $activities = [];
        $blockers = [];
        $changes = [];
        $records = [];
        foreach ($desired['assessment_sections'] as $section) {
            $kind = $section['id'] === 'full-length-mock-tests' ? 'full-mock' : 'previous-year';
            $mapping = $DB->get_record('local_bcm_subjects', [
                'courseid' => $course->id, 'subjectkey' => 'assessment:' . $section['id'],
            ]);
            $parentid = $mapping ? (int)$mapping->sectionid : 0;
            $allowedparent = [];
            $grouporder = [];
            foreach ($section['years'] as $group) {
                $allowedparent[] = $group['idnumber'];
                $matches = module_identity::find((int)$course->id, $group['idnumber']);
                $cm = count($matches) === 1 ? reset($matches) : false;
                if (count($matches) > 1 || ($cm && (
                        $DB->get_field('modules', 'name', ['id' => $cm->module], MUST_EXIST) !== 'subsection'
                        || !$parentid || (int)$cm->section !== $parentid || $cm->visible || $cm->deletioninprogress))) {
                    $blockers[] = 'assessment-year-conflict:' . $group['idnumber'];
                    $cm = false;
                }
                $child = $cm ? $DB->get_record('course_sections', [
                    'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $cm->instance,
                ]) : false;
                if ($cm && (!$child || !$child->section || $child->visible || $child->name !== $group['year']
                        || $DB->get_field('subsection', 'name', ['id' => $cm->instance]) !== $group['year'])) {
                    $blockers[] = 'assessment-year-child-conflict:' . $group['idnumber'];
                    $child = false;
                }
                if (!$cm && $parentid && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                        JOIN {modules} m ON m.id = cm.module JOIN {subsection} s ON s.id = cm.instance
                        WHERE cm.course = ? AND cm.section = ? AND m.name = ? AND s.name = ?',
                        [$course->id, $parentid, 'subsection', $group['year']])) {
                    $blockers[] = 'unmanaged-assessment-year-namesake:' . $group['idnumber'];
                }
                if (!$cm) {
                    $changes[] = 'create-assessment-year:' . $group['idnumber'];
                } else {
                    $grouporder[] = (int)$cm->id;
                }
                $childid = $child ? (int)$child->id : 0;
                $groups[] = ['idnumber' => $group['idnumber'], 'year' => $group['year'],
                    'parentid' => $parentid, 'cmid' => $cm ? (int)$cm->id : 0, 'childid' => $childid];
                $allowedchild = [];
                $childorder = [];
                foreach ($group['activities'] as $activity) {
                    $allowedparent[] = $activity['idnumber'];
                    $allowedchild[] = $activity['idnumber'];
                    $pattern = $kind === 'full-mock'
                        ? assessment_quiz::mock_category_pattern($exam, $language)
                        : assessment_quiz::previous_category_pattern($exam, $language);
                    if (!preg_match($pattern, $activity['categorypath'])
                            || array_intersect(explode('/', $activity['categorypath']), ['.', '..'])) {
                        $blockers[] = 'assessment-category-conflict:' . $activity['idnumber'];
                    }
                    $matches = module_identity::find((int)$course->id, $activity['idnumber']);
                    $quizcm = count($matches) === 1 ? reset($matches) : false;
                    $quiz = $quizcm && $DB->get_field('modules', 'name', ['id' => $quizcm->module]) === 'quiz'
                        ? $DB->get_record('quiz', ['id' => $quizcm->instance, 'course' => $course->id]) : false;
                    if (count($matches) > 1 || ($quizcm && (!$quiz || $quizcm->visible || $quizcm->deletioninprogress
                            || !in_array((int)$quizcm->section, array_filter([$parentid, $childid]), true)
                            || $quiz->name !== $activity['title']))) {
                        $blockers[] = 'assessment-quiz-conflict:' . $activity['idnumber'];
                        $quizcm = false;
                    }
                    if (!$quizcm && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                            JOIN {modules} m ON m.id = cm.module JOIN {quiz} q ON q.id = cm.instance
                            WHERE cm.course = ? AND cm.section IN (?, ?) AND m.name = ? AND q.name = ?',
                            [$course->id, $parentid ?: -1, $childid ?: -1, 'quiz', $activity['title']])) {
                        $blockers[] = 'unmanaged-assessment-quiz-namesake:' . $activity['idnumber'];
                    }
                    if ($quizcm && (int)$quizcm->section === $parentid) {
                        $changes[] = 'move-assessment-quiz:' . $activity['idnumber'];
                    } else if ($quizcm && $childid) {
                        $childorder[] = (int)$quizcm->id;
                    }
                    if ($quizcm) {
                        $audited = self::audited_quiz($quizcm, $quiz, $activity);
                        $gradeitems = $DB->get_records('grade_items', [
                            'courseid' => $course->id, 'itemtype' => 'mod', 'itemmodule' => 'quiz',
                            'iteminstance' => $quiz->id,
                        ], 'id ASC');
                        $gradebook = [];
                        foreach ($gradeitems as $item) {
                            $gradebook[$item->id] = $DB->get_records('grade_grades', ['itemid' => $item->id], 'id ASC');
                        }
                        $records[] = [$quizcm, $quiz,
                            $DB->get_records('quiz_slots', ['quizid' => $quiz->id], 'id ASC'),
                            $DB->get_records('quiz_attempts', ['quiz' => $quiz->id], 'id ASC'),
                            $DB->get_records('quiz_grades', ['quiz' => $quiz->id], 'id ASC'),
                            $gradeitems, $gradebook, $audited];
                    }
                    $activities[] = ['idnumber' => $activity['idnumber'], 'cmid' => $quizcm ? (int)$quizcm->id : 0,
                        'parentid' => $parentid, 'childid' => $childid];
                }
                if ($childid) {
                    self::check_contents($course, $childid, $allowedchild, $blockers);
                    if (self::sequence($course->id, $childid) !== $childorder) {
                        $changes[] = 'reorder-assessment-quizzes:' . $group['idnumber'];
                    }
                }
            }
            if ($parentid) {
                self::check_contents($course, $parentid, $allowedparent, $blockers);
                $current = array_values(array_filter(self::sequence($course->id, $parentid),
                    static fn(int $id): bool => in_array($id, $grouporder, true)));
                if ($current !== $grouporder) {
                    $changes[] = 'reorder-assessment-years:' . $section['id'];
                }
            }
        }
        return ['groups' => $groups, 'activities' => $activities, 'records' => $records,
            'changes' => array_values(array_unique($changes)), 'blockers' => array_values(array_unique($blockers))];
    }

    private static function audited_quiz(\stdClass $cm, \stdClass $quiz, array $activity): array {
        global $CFG, $DB;
        require_once($CFG->libdir . '/questionlib.php');
        if (!$DB->get_manager()->table_exists('local_bosonanceqbank_import')) {
            self::conflict();
        }
        $slots = quiz_pilot::slots((int)$quiz->id, \context_module::instance($cm->id)->id);
        $questionids = [];
        foreach ($slots as $slot) {
            if (!$slot->questionbankentryid || !$slot->version) {
                self::conflict();
            }
            $questionids[] = (int)$DB->get_field('question_versions', 'questionid', [
                'questionbankentryid' => $slot->questionbankentryid, 'version' => $slot->version,
            ], MUST_EXIST);
        }
        $candidates = [];
        foreach ($DB->get_records('local_bosonanceqbank_import', [
            'sha256' => $activity['expected_sha256'], 'duplicateoverride' => 0,
        ], 'id ASC') as $audit) {
            $ids = json_decode($audit->questionids, true, 512, JSON_THROW_ON_ERROR);
            if ($questionids && $ids === $questionids) {
                $candidates[] = $audit;
            }
        }
        if (count($candidates) !== 1) {
            self::conflict();
        }
        $audit = $candidates[0];
        [$questions, $sources] = quiz_pilot::questions([(int)$audit->id], (int)$audit->contextid,
            $activity['categorypath'], $activity['expected_sha256'], [], ['multichoice', 'match', 'numerical'], 250);
        quiz_pilot::check_slots($quiz, $questions, $slots, $activity['title'], $activity['title']);
        return [$audit, $sources, $questions, $slots];
    }

    public static function apply(\stdClass $course, \stdClass $owner, array $desired): void {
        global $DB;
        $state = self::inspect($course, $owner, $desired);
        if ($state['blockers']) {
            self::conflict();
        }
        foreach ($state['groups'] as $group) {
            if (!$group['cmid']) {
                $section = $DB->get_record('course_sections', [
                    'id' => $group['parentid'], 'course' => $course->id,
                ], '*', MUST_EXIST);
                create_module(chapter_pilot::module_data(
                    $course->id, (int)$section->section, 'subsection', $group['year'], $group['idnumber']));
            }
        }
        $state = self::inspect($course, $owner, $desired);
        if ($state['blockers']) {
            self::conflict();
        }
        $actions = \core_courseformat\formatactions::cm($course);
        foreach ($state['activities'] as $activity) {
            if ($activity['cmid'] && $activity['childid']
                    && $DB->get_field('course_modules', 'section', ['id' => $activity['cmid']]) != $activity['childid']) {
                if (!$actions->move_end_section($activity['cmid'], $activity['childid'])) {
                    self::conflict();
                }
                $DB->set_field('local_bcm_modules', 'sectionid', $activity['childid'], [
                    'courseid' => $course->id, 'cmid' => $activity['cmid'],
                ]);
            }
        }
        $state = self::inspect($course, $owner, $desired);
        if ($state['blockers']) {
            self::conflict();
        }
        foreach ($desired['assessment_sections'] as $section) {
            $sectiongroups = array_values(array_filter($state['groups'], static fn(array $group): bool =>
                in_array($group['idnumber'], array_column($section['years'], 'idnumber'), true)));
            if ($sectiongroups) {
                self::reorder($course, $actions, $sectiongroups[0]['parentid'], array_column($sectiongroups, 'cmid'));
            }
            foreach ($sectiongroups as $group) {
                $ids = array_column(array_filter($state['activities'], static fn(array $activity): bool =>
                    $activity['cmid'] && $activity['childid'] === $group['childid']), 'cmid');
                self::reorder($course, $actions, $group['childid'], $ids);
            }
        }
    }

    private static function check_contents(\stdClass $course, int $sectionid, array $allowed, array &$blockers): void {
        global $DB;
        foreach ($DB->get_records('course_modules', ['course' => $course->id, 'section' => $sectionid]) as $cm) {
            if (!in_array(module_identity::identity((int)$course->id, $cm), $allowed, true)) {
                $blockers[] = 'unmanaged-assessment-content:' . $cm->id;
            }
        }
    }

    private static function sequence(int $courseid, int $sectionid): array {
        global $DB;
        $sequence = $DB->get_field('course_sections', 'sequence', ['course' => $courseid, 'id' => $sectionid], MUST_EXIST);
        if ($sequence === '') {
            return [];
        }
        $ids = explode(',', $sequence);
        foreach ($ids as $id) {
            if (!ctype_digit($id) || (int)$id < 1) {
                self::conflict();
            }
        }
        return array_map('intval', $ids);
    }

    private static function reorder(\stdClass $course, object $actions, int $sectionid, array $desired): void {
        $current = self::sequence($course->id, $sectionid);
        for ($index = 0; $index < count($desired); $index++) {
            if (($current[$index] ?? null) === $desired[$index]) {
                continue;
            }
            $from = array_search($desired[$index], $current, true);
            if ($from === false || !isset($current[$index]) || !$actions->move_before($desired[$index], $current[$index])) {
                self::conflict();
            }
            array_splice($current, $from, 1);
            array_splice($current, $index, 0, [$desired[$index]]);
        }
    }

    private static function invalid(): never {
        throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
    }

    private static function conflict(): never {
        throw new \moodle_exception('coursestructureconflict', 'local_bosonancecoursemanager');
    }
}
