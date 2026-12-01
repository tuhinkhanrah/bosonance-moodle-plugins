<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class shared_chapter {
    public static function run(int $courseid, int $bankcontextid, int $importid, string $sourcesha256,
            string $categorypath, string $chapterid, string $title, bool $dryrun, string $expectedhash): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/questionlib.php');
        $course = shared_quiz::guard_course($courseid);
        if (!preg_match('~^neet-ug:ncert:class11:(physics|chemistry|biology):[a-z0-9]+$~D', $chapterid, $parts)
                || !preg_match('~^ncert-exemplar-question-bank/class11/(physics|chemistry|biology)/keep[0-9]{3}/english$~D',
                    $categorypath, $categoryparts)
                || $parts[1] !== $categoryparts[1] || $title === '' || trim($title) !== $title
                || mb_strlen($title) > 200 || !preg_match('/^[0-9a-f]{64}$/D', $sourcesha256) || $importid < 1) {
            throw new \moodle_exception('sharedquizimports', 'local_bosonancecoursemanager');
        }
        foreach (['subsection', 'quiz'] as $module) {
            if (!course_allowed_module($course, $module)) {
                throw new \moodle_exception('moduledisable', 'error', '', $module);
            }
            require_capability('mod/' . $module . ':addinstance', \context_course::instance($courseid));
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablesharedchapters')) {
            throw new \moodle_exception('sharedchaptersdisabled', 'local_bosonancecoursemanager');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        $banklock = null;
        try {
            $course = shared_quiz::guard_course($courseid);
            $bank = shared_quiz::bank($bankcontextid);
            $banklock = \core\lock\lock_config::get_lock_factory('local_bosonanceqbank_import')
                ->get_lock('context_' . $bankcontextid, 10);
            if (!$banklock) {
                throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
            }
            [$questions, $sources] = quiz_pilot::questions([$importid], $bankcontextid, $categorypath, $sourcesha256);
            $state = self::inspect($course, $parts[1], $chapterid, $categorypath, $title, $questions);
            $files = $DB->get_records('files', ['contextid' => $bankcontextid], 'id',
                'id,component,filearea,itemid,filepath,filename,contenthash');
            $hash = hash('sha256', json_encode(
                [$course, $bank, $chapterid, $categorypath, $title, $sources, $questions, $state, $files], JSON_THROW_ON_ERROR));
            if ($dryrun) {
                return self::result(true, $hash, $courseid, $title, $state);
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            $transaction = $DB->start_delegated_transaction();
            $subject = $state['subject'];
            if (!$subject) {
                $subject = course_create_section($course);
                course_update_section($course, $subject, [
                    'name' => self::subject_name($parts[1]), 'visible' => 0,
                ]);
                $DB->insert_record('local_bcm_subjects', (object)[
                    'courseid' => $courseid, 'subjectkey' => 'shared:' . $parts[1], 'sectionid' => $subject->id,
                ]);
            }
            $chapter = $state['chapter'];
            if (!$chapter) {
                $created = create_module(chapter_pilot::module_data($courseid, (int)$subject->section, 'subsection',
                    $title, 'bcm:shared-chapter:' . $chapterid));
                $chapter = get_coursemodule_from_id('subsection', $created->coursemodule, $courseid, false, MUST_EXIST);
            }
            $section = $DB->get_record('course_sections', [
                'course' => $courseid, 'component' => 'mod_subsection', 'itemid' => $chapter->instance,
            ], '*', MUST_EXIST);
            $quizcm = $state['quizcm'];
            if (!$quizcm) {
                $module = chapter_pilot::quiz_data($courseid, (int)$section->section,
                    self::quiz_name($title), 'bcm:shared-bank:' . str_replace('/', ':', $categorypath));
                create_module($module);
            } else if ($state['organize']) {
                set_coursemodule_name($quizcm->id, self::quiz_name($title));
                \core_courseformat\formatactions::cm($course)->move_end_section($quizcm->id, $section->id);
            }
            $state = self::inspect($course, $parts[1], $chapterid, $categorypath, $title, $questions);
            $transaction->allow_commit();
            return self::result(false, $hash, $courseid, $title, $state);
        } finally {
            if ($banklock) {
                $banklock->release();
            }
            $lock->release();
        }
    }

    private static function inspect(\stdClass $course, string $subjectkey, string $chapterid,
            string $categorypath, string $title, array $questions): array {
        global $DB;

        $map = $DB->get_record('local_bcm_subjects', ['courseid' => $course->id, 'subjectkey' => 'shared:' . $subjectkey]);
        $subject = $map ? $DB->get_record('course_sections', ['id' => $map->sectionid]) : false;
        if ($map && (!$subject || $subject->course != $course->id || $subject->component !== null
                || !$subject->section || $subject->name !== self::subject_name($subjectkey) || $subject->visible)) {
            self::conflict();
        }
        if (!$map && $DB->record_exists('course_sections', [
                'course' => $course->id, 'name' => self::subject_name($subjectkey)])) {
            self::conflict();
        }
        $chapter = self::cm((int)$course->id, 'bcm:shared-chapter:' . $chapterid, 'subsection');
        if (!$chapter && $subject && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                JOIN {modules} m ON m.id=cm.module JOIN {subsection} s ON s.id=cm.instance
                WHERE cm.course=? AND cm.section=? AND m.name=? AND s.name=?',
                [$course->id, $subject->id, 'subsection', $title])) {
            self::conflict();
        }
        $section = $chapter ? $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $chapter->instance,
        ]) : false;
        if ($chapter && (!$subject || !$section || $chapter->section != $subject->id || $chapter->name !== $title)) {
            self::conflict();
        }
        $quizcm = self::cm((int)$course->id, 'bcm:shared-bank:' . str_replace('/', ':', $categorypath), 'quiz');
        if (!$quizcm && $section && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                JOIN {modules} m ON m.id=cm.module JOIN {quiz} q ON q.id=cm.instance
                WHERE cm.course=? AND cm.section=? AND m.name=? AND q.name=?',
                [$course->id, $section->id, 'quiz', self::quiz_name($title)])) {
            self::conflict();
        }
        $quiz = $quizcm ? $DB->get_record('quiz', ['id' => $quizcm->instance], '*', MUST_EXIST) : false;
        $slots = $quiz ? quiz_pilot::slots((int)$quiz->id, \context_module::instance($quizcm->id)->id) : [];
        $organize = false;
        if ($quizcm) {
            require_capability('mod/quiz:manage', \context_module::instance($quizcm->id));
            $currentsection = $DB->get_record('course_sections', ['id' => $quizcm->section, 'course' => $course->id]);
            $organize = $quiz->name === shared_quiz::NAME && $currentsection && (int)$currentsection->section === 0;
            if ($quiz->preferredbehaviour !== 'deferredfeedback'
                    || (!$organize && (!$section || $quizcm->section != $section->id
                        || $quiz->name !== self::quiz_name($title)))) {
                self::conflict();
            }
            quiz_pilot::check_slots($quiz, $questions, $slots, $quiz->name, $quiz->name);
        }
        return compact('subject', 'chapter', 'section', 'quizcm', 'quiz', 'slots', 'organize');
    }

    private static function cm(int $courseid, string $key, string $module): \stdClass|false {
        global $DB;

        $cms = $DB->get_records('course_modules', ['course' => $courseid, 'idnumber' => $key]);
        if (count($cms) > 1) {
            self::conflict();
        }
        if (!$cms) {
            return false;
        }
        $cm = get_coursemodule_from_id($module, reset($cms)->id, $courseid, false, MUST_EXIST);
        if ($cm->visible || $cm->deletioninprogress) {
            self::conflict();
        }
        return $cm;
    }

    private static function subject_name(string $subject): string {
        return ['physics' => 'Physics', 'chemistry' => 'Chemistry', 'biology' => 'Biology'][$subject];
    }

    private static function quiz_name(string $title): string {
        return 'NCERT Exemplar - ' . $title;
    }

    private static function result(bool $dryrun, string $hash, int $courseid, string $title, array $state): array {
        return ['dryrun' => $dryrun, 'planhash' => $hash, 'courseid' => $courseid,
            'subjectsectionid' => $state['subject'] ? (int)$state['subject']->id : 0,
            'chaptercmid' => $state['chapter'] ? (int)$state['chapter']->id : 0,
            'quizcmid' => $state['quizcm'] ? (int)$state['quizcm']->id : 0,
            'quizname' => self::quiz_name($title),
            'action' => !$state['quizcm'] || !$state['chapter'] ? 'create' : ($state['organize'] ? 'organize' : 'keep')];
    }

    private static function conflict(): never {
        throw new \moodle_exception('pilotconflict', 'local_bosonancecoursemanager');
    }
}
