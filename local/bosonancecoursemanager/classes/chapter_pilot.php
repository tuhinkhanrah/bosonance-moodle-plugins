<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class chapter_pilot {
    public const COURSE_IDNUMBER = 'bosonance:automation:pilot';
    public const PREFIX = 'bcm:pilot:physics:keph101:';
    public const MAX_BYTES = 5242880;

    public static function run(int $courseid, string $htmlbase64, string $pdfbase64,
            bool $dryrun, string $expectedhash): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/filelib.php');
        require_once($CFG->libdir . '/resourcelib.php');
        $course = self::guard($courseid);
        $html = self::decode($htmlbase64);
        $pdf = self::decode($pdfbase64);
        if (!mb_check_encoding($html, 'UTF-8') || stripos($html, '<html') === false || !str_starts_with($pdf, '%PDF-')) {
            throw new \moodle_exception('pilotfile', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablepilot')) {
            throw new \moodle_exception('pilotdisabled', 'local_bosonancecoursemanager');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        try {
            // The lock coordinates this plugin only; operators must exclude UI and other writers.
            $course = self::guard($courseid);
            $state = self::inspect($course, $html, $pdf);
            $hash = hash('sha256', json_encode([$courseid, hash('sha256', $html), hash('sha256', $pdf), $state]));
            if ($dryrun) {
                return ['dryrun' => true, 'planhash' => $hash, 'objects' => $state];
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            $transaction = $DB->start_delegated_transaction();
            $subjectid = $state[0]['id'];
            if (!$subjectid) {
                $subject = course_create_section($course);
                course_update_section($course, $subject, ['name' => 'Physics']);
                $subjectid = (int)$subject->id;
                $DB->insert_record('local_bcm_subjects', (object)[
                    'courseid' => $courseid, 'subjectkey' => 'physics', 'sectionid' => $subjectid,
                ]);
            }
            $subject = $DB->get_record('course_sections', ['id' => $subjectid], '*', MUST_EXIST);
            $chaptercmid = $state[1]['id'];
            if (!$chaptercmid) {
                $module = self::module_data($courseid, (int)$subject->section, 'subsection',
                    'Units and Measurements', self::PREFIX . 'chapter');
                $chaptercmid = (int)create_module($module)->coursemodule;
            }
            $chaptercm = get_coursemodule_from_id('subsection', $chaptercmid, $courseid, false, MUST_EXIST);
            $chapter = $DB->get_record('course_sections', [
                'course' => $courseid, 'component' => 'mod_subsection', 'itemid' => $chaptercm->instance,
            ], '*', MUST_EXIST);
            foreach (['html' => $html, 'pdf' => $pdf] as $index => $content) {
                $position = $index === 'html' ? 2 : 3;
                if (!$state[$position]['id']) {
                    self::resource($courseid, (int)$chapter->section, $index, $content);
                }
            }
            if (!$state[4]['id']) {
                $quiz = self::quiz_data($courseid, (int)$chapter->section,
                    'Chapter quiz (unpopulated pilot)', self::PREFIX . 'quiz');
                create_module($quiz);
            }
            $result = self::inspect($course, $html, $pdf);
            $transaction->allow_commit();
            return ['dryrun' => false, 'planhash' => $hash, 'objects' => $result];
        } finally {
            $lock->release();
        }
    }

    public static function guard(int $courseid): \stdClass {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        external\access::require_admin();
        $host = strtolower(parse_url($CFG->wwwroot, PHP_URL_HOST) ?? '');
        if (!in_array($host, ['localhost', '127.0.0.1', '::1', '[::1]'], true)) {
            throw new \moodle_exception('pilotlocalonly', 'local_bosonancecoursemanager');
        }
        $course = get_course($courseid);
        if ($course->id == SITEID || $course->idnumber !== self::COURSE_IDNUMBER || $course->visible
                || $course->format !== 'topics'
                || $DB->record_exists_sql('SELECT 1 FROM {user_enrolments} ue
                    JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?', [$course->id])
                || $DB->record_exists_sql('SELECT 1 FROM {quiz_attempts} qa
                    JOIN {quiz} q ON q.id = qa.quiz WHERE q.course = ?', [$course->id])) {
            throw new \moodle_exception('pilotlocalonly', 'local_bosonancecoursemanager');
        }
        $context = \context_course::instance($course->id);
        require_capability('moodle/course:update', $context);
        require_capability('moodle/course:manageactivities', $context);
        foreach (['subsection', 'resource', 'quiz'] as $module) {
            if (!course_allowed_module($course, $module)) {
                throw new \moodle_exception('moduledisable', 'error', '', $module);
            }
            require_capability('mod/' . $module . ':addinstance', $context);
        }
        return $course;
    }

    private static function decode(string $value): string {
        if (strlen($value) > 4 * (int)ceil(self::MAX_BYTES / 3)) {
            throw new \moodle_exception('pilotfile', 'local_bosonancecoursemanager');
        }
        $decoded = base64_decode($value, true);
        if ($decoded === false || $decoded === '' || strlen($decoded) > self::MAX_BYTES) {
            throw new \moodle_exception('pilotfile', 'local_bosonancecoursemanager');
        }
        return $decoded;
    }

    private static function inspect(\stdClass $course, string $html, string $pdf): array {
        global $DB;

        $map = $DB->get_record('local_bcm_subjects', ['courseid' => $course->id, 'subjectkey' => 'physics']);
        $subject = $map ? $DB->get_record('course_sections', ['id' => $map->sectionid]) : false;
        if ($map && (!$subject || $subject->course != $course->id || $subject->name !== 'Physics'
                || $subject->component !== null || !$subject->section)) {
            self::conflict();
        }
        if (!$map && $DB->record_exists('course_sections', ['course' => $course->id, 'name' => 'Physics'])) {
            self::conflict();
        }
        $objects = [self::object('subject', $subject ? (int)$subject->id : 0)];
        $chapter = false;
        foreach ([
            'chapter' => ['subsection', 'Units and Measurements'],
            'html' => ['resource', 'Units and Measurements (HTML)'],
            'pdf' => ['resource', 'Units and Measurements (PDF)'],
            'quiz' => ['quiz', 'Chapter quiz (unpopulated pilot)'],
        ] as $key => [$modname, $name]) {
            $matches = $DB->get_records('course_modules', ['course' => $course->id, 'idnumber' => self::PREFIX . $key]);
            if (count($matches) > 1) {
                self::conflict();
            }
            $cm = $matches ? reset($matches) : false;
            if (!$cm && ($DB->record_exists($modname, ['course' => $course->id, 'name' => $name])
                    || ($key === 'quiz' && $DB->record_exists('quiz', ['course' => $course->id, 'name' => quiz_pilot::NAME])))) {
                self::conflict();
            }
            if ($cm) {
                $moduleid = $DB->get_field('modules', 'id', ['name' => $modname], MUST_EXIST);
                $instance = $cm->module == $moduleid
                    ? $DB->get_record($modname, ['id' => $cm->instance, 'course' => $course->id]) : false;
                $target = $key === 'chapter' ? $subject : $chapter;
                $populatedquiz = $key === 'quiz' && $instance && $instance->name === quiz_pilot::NAME
                    && $DB->record_exists('quiz_slots', ['quizid' => $instance->id]);
                if (!$instance || !$target || $cm->section != $target->id
                        || ($instance->name !== $name && !$populatedquiz) || $cm->visible) {
                    self::conflict();
                }
                if ($key === 'chapter') {
                    $chapter = $DB->get_record('course_sections', [
                        'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $cm->instance,
                    ]);
                    if (!$chapter || $chapter->name !== $name) {
                        self::conflict();
                    }
                } else if ($modname === 'resource') {
                    $context = \context_module::instance($cm->id);
                    $files = get_file_storage()->get_area_files($context->id, 'mod_resource', 'content', 0, 'id', false);
                    $file = $files ? reset($files) : false;
                    $expected = $key === 'html' ? $html : $pdf;
                    if (count($files) !== 1 || $file->get_filename() !== self::filename($key)
                            || hash('sha256', $file->get_content()) !== hash('sha256', $expected)) {
                        self::conflict();
                    }
                } else if (!$populatedquiz && $DB->record_exists('quiz_slots', ['quizid' => $instance->id])) {
                    self::conflict();
                }
            }
            $objects[] = self::object($key, $cm ? (int)$cm->id : 0);
        }
        return $objects;
    }

    private static function object(string $key, int $id): array {
        return ['key' => $key, 'action' => $id ? 'keep' : 'create', 'id' => $id];
    }

    private static function conflict(): never {
        throw new \moodle_exception('pilotconflict', 'local_bosonancecoursemanager');
    }

    public static function module_data(int $courseid, int $section, string $modname, string $name, string $idnumber): \stdClass {
        return (object)[
            'course' => $courseid, 'section' => $section, 'modulename' => $modname,
            'name' => $name, 'cmidnumber' => $idnumber, 'visible' => 0,
            'introeditor' => ['text' => '', 'format' => FORMAT_HTML, 'itemid' => 0],
        ];
    }

    public static function quiz_data(int $courseid, int $section, string $name, string $idnumber): \stdClass {
        $quiz = self::module_data($courseid, $section, 'quiz', $name, $idnumber);
        foreach (['quizpassword' => '', 'preferredbehaviour' => 'deferredfeedback', 'grade' => 0,
            'sumgrades' => 0, 'questiondecimalpoints' => -1, 'decimalpoints' => 2, 'timeopen' => 0,
            'timeclose' => 0, 'timelimit' => 0, 'overduehandling' => 'autoabandon', 'graceperiod' => 0,
            'subnet' => '', 'browsersecurity' => ''] as $key => $value) {
            $quiz->$key = $value;
        }
        return $quiz;
    }

    private static function filename(string $extension): string {
        return 'keph101_neet_ug_english.' . $extension;
    }

    private static function resource(int $courseid, int $section, string $extension, string $content): void {
        global $USER;

        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id,
            'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid,
            'filepath' => '/', 'filename' => self::filename($extension),
        ], $content);
        $resource = self::module_data($courseid, $section, 'resource',
            'Units and Measurements (' . strtoupper($extension) . ')', self::PREFIX . $extension);
        $resource->files = $draftid;
        $resource->display = RESOURCELIB_DISPLAY_AUTO;
        $resource->printintro = 0;
        create_module($resource);
        get_file_storage()->delete_area_files(\context_user::instance($USER->id)->id, 'user', 'draft', $draftid);
    }
}
