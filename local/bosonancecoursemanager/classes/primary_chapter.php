<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class primary_chapter {
    public static function run(int $courseid, string $templatehash, string $chapterid, string $title,
            string $chapteridnumber, string $quizidnumber, bool $dryrun, string $expectedhash, bool $allowupdate,
            array $previouschapters = []): array {
        global $CFG, $DB, $USER;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        $course = self::guard_course($courseid, $dryrun);
        $owner = catalog_provenance::owner($courseid);
        [$subjectkey, $language] = primary_content::chapter_identity($course, $chapterid);
        $moduleidentity = $chapterid . ':' . $language;
        if (!preg_match('/^[0-9a-f]{64}$/D', $templatehash)
                || $chapteridnumber !== 'bcm:chapter:' . substr(hash('sha256', $moduleidentity), 0, 32)
                || $quizidnumber !== 'bcm:quiz:' . substr(hash('sha256', $moduleidentity), 0, 32)
                || !array_is_list($previouschapters) || count($previouschapters) > 1000
                || in_array($chapteridnumber, $previouschapters, true)
                || $title === '' || trim($title) !== $title || mb_strlen($title) > 200
                || clean_param($title, PARAM_TEXT) !== $title
                || preg_match('/[\x00-\x1f\x7f]/', $title)
                || (!$dryrun && !preg_match('/^[0-9a-f]{64}$/D', $expectedhash))) {
            throw new \moodle_exception('primarychapterinvalid', 'local_bosonancecoursemanager');
        }
        foreach ($previouschapters as $previous) {
            if (!is_string($previous) || !preg_match('/^bcm:chapter:[0-9a-f]{32}$/D', $previous)) {
                throw new \moodle_exception('primarychapterinvalid', 'local_bosonancecoursemanager');
            }
        }
        if (count(array_unique($previouschapters)) !== count($previouschapters)) {
            throw new \moodle_exception('primarychapterinvalid', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enableprimarystructure')) {
            throw new \moodle_exception('primarystructuredisabled', 'local_bosonancecoursemanager');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        try {
            $course = self::guard_course($courseid, $dryrun);
            $currentowner = catalog_provenance::owner($courseid);
            if ($currentowner != $owner) {
                self::conflict();
            }
            $state = self::inspect($course, $subjectkey, $chapterid, $title, $chapteridnumber, $quizidnumber,
                $previouschapters);
            $hash = hash('sha256', json_encode(
                [$CFG->wwwroot, (int)$USER->id, $course, $currentowner, $state, $templatehash, $chapterid, $title,
                    $chapteridnumber, $quizidnumber, $previouschapters],
                JSON_THROW_ON_ERROR));
            if ($dryrun) {
                return self::result(true, $hash, $courseid, $chapterid, $chapteridnumber, $quizidnumber, $state);
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if ($state['action'] === 'update' && !$allowupdate) {
                throw new \moodle_exception('primarychapterupdateapproval', 'local_bosonancecoursemanager');
            }
            if ($state['action'] === 'create') {
                $plannedaction = $state['action'];
                $transaction = $DB->start_delegated_transaction();
                $subject = $state['subject'];
                if (!$subject) {
                    $subject = course_create_section($course);
                    course_update_section($course, $subject, ['name' => $state['subjectname'], 'visible' => 0]);
                    $DB->insert_record('local_bcm_subjects', (object)[
                        'courseid' => $courseid, 'subjectkey' => $subjectkey, 'sectionid' => $subject->id,
                    ]);
                }
                $chapter = $state['chapter'];
                if (!$chapter) {
                    $created = create_module(chapter_pilot::module_data(
                        $courseid, (int)$subject->section, 'subsection', $title, $chapteridnumber));
                    $chapter = get_coursemodule_from_id('subsection', $created->coursemodule,
                        $courseid, false, MUST_EXIST);
                }
                $child = $DB->get_record('course_sections', [
                    'course' => $courseid, 'component' => 'mod_subsection', 'itemid' => $chapter->instance,
                ], '*', MUST_EXIST);
                if (!$state['quizcm']) {
                    create_module(chapter_pilot::quiz_data(
                        $courseid, (int)$child->section, $title . ' - Chapter Quiz', $quizidnumber));
                }
                $state = self::inspect($course, $subjectkey, $chapterid, $title, $chapteridnumber, $quizidnumber,
                    $previouschapters);
                $transaction->allow_commit();
                $state['action'] = $plannedaction;
            } else if ($state['action'] === 'update') {
                $transaction = $DB->start_delegated_transaction();
                $actions = \core_courseformat\formatactions::cm($course);
                $actions->rename($state['chapter']->id, $title);
                $actions->rename($state['quizcm']->id, $title . ' - Chapter Quiz');
                $state = self::inspect($course, $subjectkey, $chapterid, $title, $chapteridnumber, $quizidnumber,
                    $previouschapters);
                if ($state['action'] !== 'keep') {
                    self::conflict();
                }
                $transaction->allow_commit();
                $state['action'] = 'update';
            }
            return self::result(false, $hash, $courseid, $chapterid, $chapteridnumber, $quizidnumber, $state);
        } finally {
            $lock->release();
        }
    }

    public static function guard_course(int $courseid, bool $dryrun = true,
            array $roles = ['subject'], bool $allowexistingusage = false): \stdClass {
        global $CFG, $DB;

        external\access::require_admin();
        site_policy::require_write_host($dryrun);
        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $catalog = catalog_provenance::course($courseid, $roles);
        $owner = $DB->get_record('local_bcm_courses', ['courseid' => $courseid]);
        if ($course->id == SITEID || (!$catalog && (!$owner
                || !preg_match('/^(neet-ug|jee-main|jee-advanced|wbjee):[a-z0-9-]+:class(11|12):'
                    . 'english(?:\\+(bengali|hindi))?$/D', $owner->identity)
                || (str_starts_with($owner->identity, 'jee-advanced:') && str_ends_with($owner->identity, '+bengali'))
                || (str_starts_with($owner->identity, 'wbjee:') && str_ends_with($owner->identity, '+hindi'))
                || $owner->idnumber !== 'bcm:course:' . substr(hash('sha256', $owner->identity), 0, 32)
                || !course_adoption::matches($course, $owner))) || $course->visible
                || $course->format !== 'topics'
                || (!$allowexistingusage && self::has_existing_usage($courseid))) {
            throw new \moodle_exception('primarychapterconflict', 'local_bosonancecoursemanager');
        }
        $contextid = $DB->get_field('context', 'id', [
            'contextlevel' => CONTEXT_COURSE, 'instanceid' => $courseid,
        ]);
        if (!$contextid) {
            self::conflict();
        }
        $context = \context::instance_by_id($contextid, MUST_EXIST);
        \core_external\external_api::validate_context($context);
        require_capability('moodle/course:update', $context);
        require_capability('moodle/course:manageactivities', $context);
        foreach (['subsection', 'quiz'] as $module) {
            if (!course_allowed_module($course, $module)) {
                throw new \moodle_exception('moduledisable', 'error', '', $module);
            }
            require_capability('mod/' . $module . ':addinstance', $context);
        }
        return $course;
    }

    public static function has_existing_usage(int $courseid): bool {
        global $DB;
        return $DB->record_exists_sql('SELECT 1 FROM {user_enrolments} ue
                JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?', [$courseid])
            || $DB->record_exists_sql('SELECT 1 FROM {quiz_attempts} qa
                JOIN {quiz} q ON q.id = qa.quiz WHERE q.course = ?', [$courseid]);
    }

    public static function chapter_identity(string $courseidentity, string $chapterid): array {
        $courseparts = explode(':', $courseidentity);
        if (count($courseparts) !== 4
                || !preg_match('~^(neet-ug|jee-main|jee-advanced|wbjee):([a-z0-9-]+):class(11|12):'
                    . '(physics|chemistry|biology|mathematics):([a-z0-9]+(?:-[a-z0-9]+)*)$~D', $chapterid, $parts)
                || implode(':', array_slice($courseparts, 0, 3)) !== implode(':', array_slice(explode(':', $chapterid), 0, 3))
                || !in_array($parts[4], $courseparts[0] === 'neet-ug'
                    ? ['physics', 'chemistry', 'biology'] : ['physics', 'chemistry', 'mathematics'], true)) {
            throw new \moodle_exception('primarychapterinvalid', 'local_bosonancecoursemanager');
        }
        return [$parts[4], $courseparts[3]];
    }

    private static function inspect(\stdClass $course, string $subjectkey, string $chapterid, string $title,
            string $chapteridnumber, string $quizidnumber, array $previouschapters): array {
        global $DB;

        $subjectname = ucfirst($subjectkey);
        $mapping = $DB->get_record('local_bcm_subjects', [
            'courseid' => $course->id, 'subjectkey' => $subjectkey,
        ]);
        $subject = $mapping ? $DB->get_record('course_sections', ['id' => $mapping->sectionid]) : false;
        if ($mapping && (!$subject || $subject->course != $course->id || $subject->component !== null
                || !$subject->section || $subject->name !== $subjectname || $subject->visible)) {
            self::conflict();
        }
        if (!$mapping && $DB->record_exists('course_sections', [
                'course' => $course->id, 'name' => $subjectname,
        ])) {
            self::conflict();
        }

        $chaptercms = module_identity::find((int)$course->id, $chapteridnumber);
        if (count($chaptercms) > 1) {
            self::conflict();
        }
        $chapter = $chaptercms ? get_coursemodule_from_id(
            'subsection', reset($chaptercms)->id, $course->id, false, MUST_EXIST) : false;
        if (!$chapter && $subject && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                JOIN {modules} m ON m.id=cm.module JOIN {subsection} s ON s.id=cm.instance
                WHERE cm.course=? AND cm.section=? AND m.name=? AND s.name=?',
                [$course->id, $subject->id, 'subsection', $title])) {
            self::conflict();
        }
        $child = $chapter ? $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $chapter->instance,
        ]) : false;
        if ($chapter && (!$subject || !$child || $chapter->section != $subject->id
                || $chapter->visible || $chapter->deletioninprogress
                || $child->name !== $chapter->name
                || mb_strtolower($chapter->name) !== mb_strtolower($title))) {
            self::conflict();
        }
        self::check_order($course, $subject, $chapter, $chapteridnumber, $previouschapters);

        $quizcms = $DB->get_records('course_modules', ['course' => $course->id, 'idnumber' => $quizidnumber]);
        if (count($quizcms) > 1) {
            self::conflict();
        }
        $quizcm = $quizcms ? get_coursemodule_from_id(
            'quiz', reset($quizcms)->id, $course->id, false, MUST_EXIST) : false;
        $quiz = $quizcm ? $DB->get_record('quiz', ['id' => $quizcm->instance, 'course' => $course->id]) : false;
        if (!$quizcm && $child && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                JOIN {modules} m ON m.id=cm.module JOIN {quiz} q ON q.id=cm.instance
                WHERE cm.course=? AND cm.section=? AND m.name=? AND q.name IN (?, ?)',
                [$course->id, $child->id, 'quiz', $title . ' - Chapter Quiz', $title . ' - Chapter quiz'])) {
            self::conflict();
        }
        if ($quizcm && (!$chapter || !$child || !$quiz || $quizcm->section != $child->id
                || $quizcm->visible || $quizcm->deletioninprogress || $quizcm->idnumber !== $quizidnumber
                || !in_array($quiz->name, [$chapter->name . ' - Chapter Quiz', $chapter->name . ' - Chapter quiz'], true)
                || $quiz->preferredbehaviour !== 'deferredfeedback')) {
            self::conflict();
        }
        $needsupdate = $chapter && $quiz
            && ($chapter->name !== $title || $quiz->name !== $title . ' - Chapter Quiz');
        if ($quiz) {
            $hasslots = $DB->record_exists('quiz_slots', ['quizid' => $quiz->id]);
            if (($needsupdate && $hasslots)
                    || (!$hasslots && ((float)$quiz->grade !== 0.0 || (float)$quiz->sumgrades !== 0.0))
                    || ($needsupdate && ((float)$quiz->grade !== 0.0 || (float)$quiz->sumgrades !== 0.0))) {
                self::conflict();
            }
        }
        if ($quizcm) {
            require_capability('mod/quiz:manage', \context_module::instance($quizcm->id));
        }
        if ($chapter && $chapter->name !== $title && !$quizcm) {
            self::conflict();
        }
        if (($chapter && $chapter->name !== $title
                && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                    JOIN {modules} m ON m.id=cm.module JOIN {subsection} s ON s.id=cm.instance
                    WHERE cm.course=? AND cm.section=? AND m.name=? AND s.name=? AND cm.id<>?',
                    [$course->id, $subject->id, 'subsection', $title, $chapter->id]))
                || ($needsupdate && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                    JOIN {modules} m ON m.id=cm.module JOIN {quiz} q ON q.id=cm.instance
                    WHERE cm.course=? AND cm.section=? AND m.name=? AND q.name=? AND cm.id<>?',
                    [$course->id, $child->id, 'quiz', $title . ' - Chapter Quiz', $quizcm->id]))) {
            self::conflict();
        }
        $action = $mapping && $chapter && $quizcm
            ? ($needsupdate ? 'update' : 'keep') : 'create';
        return compact('subject', 'subjectname', 'chapter', 'child', 'quizcm', 'quiz', 'action');
    }

    private static function check_order(\stdClass $course, $subject, $chapter, string $chapteridnumber,
            array $previouschapters): void {
        global $DB;

        $actual = [];
        if ($subject && !is_string($subject->sequence)) {
            self::conflict();
        }
        if ($subject && $subject->sequence !== '') {
            foreach (explode(',', $subject->sequence) as $cmid) {
                if (!ctype_digit($cmid) || (int)$cmid < 1) {
                    self::conflict();
                }
                $cm = $DB->get_record('course_modules', ['id' => (int)$cmid, 'course' => $course->id], '*', MUST_EXIST);
                $identity = module_identity::identity((int)$course->id, $cm);
                if ($cm->section != $subject->id || $cm->visible || $cm->deletioninprogress
                        || $DB->get_field('modules', 'name', ['id' => $cm->module], MUST_EXIST) !== 'subsection'
                        || !preg_match('/^bcm:chapter:[0-9a-f]{32}$/D', $identity)
                        || count(module_identity::find((int)$course->id, $identity)) !== 1) {
                    self::conflict();
                }
                $actual[] = $identity;
            }
        }
        if (count($actual) !== count(array_unique($actual))) {
            self::conflict();
        }
        $expected = $previouschapters;
        if ($chapter) {
            $expected[] = $chapteridnumber;
            if (array_slice($actual, 0, count($expected)) !== $expected) {
                self::conflict();
            }
        } else if ($actual !== $expected) {
            self::conflict();
        }
    }

    private static function result(bool $dryrun, string $hash, int $courseid, string $chapterid,
            string $chapteridnumber, string $quizidnumber, array $state): array {
        return [
            'dryrun' => $dryrun, 'planhash' => $hash, 'courseid' => $courseid,
            'subjectsectionid' => $state['subject'] ? (int)$state['subject']->id : 0,
            'chaptercmid' => $state['chapter'] ? (int)$state['chapter']->id : 0,
            'quizcmid' => $state['quizcm'] ? (int)$state['quizcm']->id : 0,
            'chapterid' => $chapterid, 'chapteridnumber' => $chapteridnumber, 'quizidnumber' => $quizidnumber,
            'currenttitle' => $state['chapter'] ? $state['chapter']->name : '',
            'currentquizname' => $state['quiz'] ? $state['quiz']->name : '',
            'action' => $state['action'],
        ];
    }

    private static function conflict(): never {
        throw new \moodle_exception('primarychapterconflict', 'local_bosonancecoursemanager');
    }
}
