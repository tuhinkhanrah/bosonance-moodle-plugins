<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class shared_quiz {
    public const COURSE_IDNUMBER = 'bosonance:automation:shared-bank-pilot';
    public const NAME = 'Exemplar quiz (shared-bank pilot)';

    public static function run(int $quizcmid, int $bankcontextid, int $importid,
            string $sourcesha256, string $categorypath, bool $dryrun, string $expectedhash,
            string $quizname = self::NAME): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/questionlib.php');
        external\access::require_admin();
        if (!preg_match('/^[0-9a-f]{64}$/D', $sourcesha256) || $importid < 1
                || !preg_match('~^ncert-exemplar-question-bank/class(?:11|12)/(?:physics|chemistry|biology)/'
                    . '(?:keep|leep)[0-9]{3}/english(?:_bengali|_hindi)?$~D', $categorypath)
                || !$DB->get_manager()->table_exists('local_bosonanceqbank_import')) {
            throw new \moodle_exception('sharedquizimports', 'local_bosonancecoursemanager');
        }
        [$cm, $course, $quiz, $bank] = self::target($quizcmid, $bankcontextid, $categorypath, $quizname);
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablesharedquiz')) {
            throw new \moodle_exception('sharedquizdisabled', 'local_bosonancecoursemanager');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $course->id, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        $banklock = null;
        try {
            [$cm, $course, $quiz, $bank] = self::target($quizcmid, $bankcontextid, $categorypath, $quizname);
            $banklock = \core\lock\lock_config::get_lock_factory('local_bosonanceqbank_import')
                ->get_lock('context_' . $bankcontextid, 10);
            if (!$banklock) {
                throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
            }
            [$questions, $sources] = quiz_pilot::questions([$importid], $bankcontextid, $categorypath, $sourcesha256);
            $slots = quiz_pilot::slots((int)$quiz->id, \context_module::instance($cm->id)->id);
            quiz_pilot::check_slots($quiz, $questions, $slots, $quizname, $quizname);
            $files = $DB->get_records('files', ['contextid' => $bankcontextid], 'id',
                'id,component,filearea,itemid,filepath,filename,contenthash');
            $hash = hash('sha256', json_encode(
                [$course, $cm, $quiz, $bank, $categorypath, $sources, $questions, $slots, $files], JSON_THROW_ON_ERROR));
            if ($dryrun) {
                return quiz_pilot::result(true, $hash, $cm, $questions, $slots);
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if (!$slots) {
                $transaction = $DB->start_delegated_transaction();
                $slots = quiz_pilot::populate($cm, $quiz, $questions, $quizname);
                $transaction->allow_commit();
            }
            return quiz_pilot::result(false, $hash, $cm, $questions, $slots);
        } finally {
            if ($banklock) {
                $banklock->release();
            }
            $lock->release();
        }
    }

    public static function guard_course(int $courseid): \stdClass {
        global $CFG, $DB;

        external\access::require_admin();
        $host = strtolower(parse_url($CFG->wwwroot, PHP_URL_HOST) ?? '');
        if (!in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            throw new \moodle_exception('sharedquizlocalonly', 'local_bosonancecoursemanager');
        }
        $course = get_course($courseid);
        if ($course->id == SITEID || $course->idnumber !== self::COURSE_IDNUMBER || $course->visible
                || $course->format !== 'topics'
                || $DB->record_exists_sql('SELECT 1 FROM {user_enrolments} ue
                    JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?', [$course->id])
                || $DB->record_exists_sql('SELECT 1 FROM {quiz_attempts} qa
                    JOIN {quiz} q ON q.id = qa.quiz WHERE q.course = ?', [$course->id])) {
            throw new \moodle_exception('sharedquizlocalonly', 'local_bosonancecoursemanager');
        }
        require_capability('moodle/course:manageactivities', \context_course::instance($course->id));
        return $course;
    }

    public static function bank(int $bankcontextid): \stdClass {
        $bankcontext = \context::instance_by_id($bankcontextid, MUST_EXIST);
        if ($bankcontext->contextlevel !== CONTEXT_MODULE) {
            throw new \moodle_exception('sharedquizimports', 'local_bosonancecoursemanager');
        }
        $bank = get_coursemodule_from_id('qbank', $bankcontext->instanceid, 0, false, MUST_EXIST);
        if ($bank->deletioninprogress) {
            throw new \moodle_exception('sharedquizimports', 'local_bosonancecoursemanager');
        }
        require_capability('moodle/question:viewall', $bankcontext);
        require_capability('moodle/question:useall', $bankcontext);
        return $bank;
    }

    private static function target(int $quizcmid, int $bankcontextid, string $categorypath, string $quizname): array {
        global $DB;

        $cm = get_coursemodule_from_id('quiz', $quizcmid, 0, false, MUST_EXIST);
        $course = self::guard_course((int)$cm->course);
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $key = 'bcm:shared-bank:' . str_replace('/', ':', $categorypath);
        if ($cm->visible || $cm->deletioninprogress || $cm->idnumber !== $key
                || $quizname === '' || mb_strlen($quizname) > 255 || $quiz->name !== $quizname
                || $quiz->preferredbehaviour !== 'deferredfeedback'
                || $DB->count_records('course_modules', ['course' => $course->id, 'idnumber' => $key]) !== 1) {
            throw new \moodle_exception('sharedquizlocalonly', 'local_bosonancecoursemanager');
        }
        require_capability('mod/quiz:manage', \context_module::instance($cm->id));
        $bank = self::bank($bankcontextid);
        return [$cm, $course, $quiz, $bank];
    }
}
