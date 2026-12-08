<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class assessment_quiz {
    public static function run(int $courseid, string $kind, string $categorypath, string $quizname,
            string $quizidnumber, int $bankcontextid, int $importid, string $sourcesha256,
            int $secondsperquestion, int $graceperiod, bool $dryrun, string $expectedhash,
            string $expectedoldname = '', bool $yeargrouped = false, int $durationseconds = 0): array {
        global $CFG, $DB, $USER;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/questionlib.php');
        $course = primary_chapter::guard_course($courseid, $dryrun, ['assessment'], true);
        $owner = catalog_provenance::owner($courseid);
        $catalog = catalog_provenance::course($courseid, ['assessment']);
        $exam = $catalog ? $catalog['metadata']['exam'] : 'neet-ug';
        $language = $catalog ? str_replace('+', '_', catalog_provenance::language($catalog['metadata'])) : 'english';
        $pattern = $kind === 'previous-year'
            ? '~^previous-year-question-bank/neet-ug/(?:[a-z0-9][a-z0-9-]*/){2,5}english$~D'
            : ($kind === 'full-mock'
                ? '~^full-length-mock-papers/neet-ug/[0-9]{4}/english/test_[0-9]{3}/full_paper$~D' : '');
        if ($catalog) {
            $pattern = $kind === 'previous-year'
                ? self::previous_category_pattern($exam, $language)
                : ($kind === 'full-mock'
                    ? self::mock_category_pattern($exam, $language) : '');
        }
        $identity = 'bcm:assessment:' . substr(hash('sha256', $owner->identity . ':' . $kind . ':' . $categorypath), 0, 32);
        $yearmatch = [];
        $hasyear = preg_match('~^previous-year-question-bank/' . preg_quote($exam, '~')
            . '/([0-9]{4})(?:-(pi|pii))?/~D',
            $categorypath, $yearmatch);
        $yearname = $hasyear ? $yearmatch[1] . (empty($yearmatch[2]) ? ''
            : ($yearmatch[2] === 'pi' ? ' - Phase I' : ' - Phase II')) : '';
        if ((!$catalog && $owner->identity !== 'neet-ug:ncert:class12:english') || !$pattern
                || !preg_match($pattern, $categorypath) || $quizidnumber !== $identity
                || ($catalog && array_intersect(explode('/', $categorypath), ['.', '..']))
                || $quizname === '' || trim($quizname) !== $quizname || mb_strlen($quizname) > 255
                || clean_param($quizname, PARAM_TEXT) !== $quizname || preg_match('/[\x00-\x1f\x7f]/', $quizname)
                || $importid < 1 || !preg_match('/^[0-9a-f]{64}$/D', $sourcesha256)
                || $graceperiod < 1 || $graceperiod > 3600
                || ($durationseconds === 0 && ($secondsperquestion < 1 || $secondsperquestion > 3600))
                || ($durationseconds !== 0 && ($durationseconds < 1 || $durationseconds > 86400
                    || $secondsperquestion !== 0))
                || ($expectedoldname !== '' && ($kind !== 'previous-year'
                    || !preg_match('/^Year [1-9][0-9]*$/D', $expectedoldname) || $quizname !== $yearname))
                || (!$dryrun && !preg_match('/^[0-9a-f]{64}$/D', $expectedhash))
                || !$DB->get_manager()->table_exists('local_bosonanceqbank_import')) {
            throw new \moodle_exception('sharedquizimports', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enableassessmentquiz')) {
            throw new \moodle_exception('sharedquizdisabled', 'local_bosonancecoursemanager');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        $banklock = null;
        try {
            $course = primary_chapter::guard_course($courseid, $dryrun, ['assessment'], true);
            $currentowner = catalog_provenance::owner($courseid);
            if ($currentowner != $owner) {
                self::conflict();
            }
            $sectionkey = $kind === 'full-mock' ? 'assessment:full-length-mock-tests'
                : 'assessment:previous-year-papers';
            $mapping = $DB->get_record('local_bcm_subjects', [
                'courseid' => $courseid, 'subjectkey' => $sectionkey,
            ], '*', MUST_EXIST);
            $section = $DB->get_record('course_sections', [
                'id' => $mapping->sectionid, 'course' => $courseid,
            ], '*', MUST_EXIST);
            $expectedsectionname = $kind === 'full-mock' ? 'Full Length Mock Tests' : 'Previous Year Papers';
            if (!$section->section || $section->component !== null || $section->visible
                    || $section->name !== $expectedsectionname) {
                self::conflict();
            }
            $parentsection = $section;
            $yearcm = false;
            if ($catalog) {
                $parts = explode('/', $categorypath);
                if (!preg_match('/^([0-9]{4})(?:-(?:pi|pii))?$/D', $parts[2] ?? '', $match)) {
                    self::conflict();
                }
                $yearidentity = assessment_year_structure::year_identity($owner->identity, $kind, $match[1]);
                $matches = module_identity::find($courseid, $yearidentity);
                if (count($matches) > 1) {
                    self::conflict();
                }
                $yearcm = $matches ? reset($matches) : false;
                if ($yeargrouped && !$yearcm) {
                    self::conflict();
                }
                if ($yearcm) {
                    if ($DB->get_field('modules', 'name', ['id' => $yearcm->module], MUST_EXIST) !== 'subsection'
                            || (int)$yearcm->section !== (int)$parentsection->id
                            || $yearcm->visible || $yearcm->deletioninprogress
                            || $DB->get_field('subsection', 'name', ['id' => $yearcm->instance]) !== $match[1]) {
                        self::conflict();
                    }
                    $section = $DB->get_record('course_sections', [
                        'course' => $courseid, 'component' => 'mod_subsection', 'itemid' => $yearcm->instance,
                    ], '*', MUST_EXIST);
                    if (!$section->section || $section->visible || $section->name !== $match[1]) {
                        self::conflict();
                    }
                } else {
                    foreach ($DB->get_records('course_modules', [
                        'course' => $courseid, 'section' => $parentsection->id,
                    ]) as $cm) {
                        if (str_starts_with(module_identity::identity($courseid, $cm), 'bcm:assessment-year:')) {
                            self::conflict();
                        }
                    }
                }
            } else if ($yeargrouped) {
                self::conflict();
            }
            $bank = shared_quiz::bank($bankcontextid);
            $banklock = \core\lock\lock_config::get_lock_factory('local_bosonanceqbank_import')
                ->get_lock('context_' . $bankcontextid, 10);
            if (!$banklock) {
                throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
            }
            $quizcms = module_identity::find($courseid, $quizidnumber);
            if (count($quizcms) > 1) {
                self::conflict();
            }
            $quizcm = $quizcms ? get_coursemodule_from_id('quiz', reset($quizcms)->id, $courseid, false, MUST_EXIST) : false;
            if (!$quizcm && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                    JOIN {modules} m ON m.id = cm.module JOIN {quiz} q ON q.id = cm.instance
                    WHERE cm.course = ? AND cm.section = ? AND m.name = ? AND q.name = ?',
                    [$courseid, $section->id, 'quiz', $quizname])) {
                self::conflict();
            }
            $quiz = $quizcm ? $DB->get_record('quiz', ['id' => $quizcm->instance], '*', MUST_EXIST) : false;
            if ($quizcm) {
                require_capability('mod/quiz:manage', \context_module::instance($quizcm->id));
            }
            [$questions, $sources] = quiz_pilot::questions([$importid], $bankcontextid, $categorypath, $sourcesha256,
                [], ['multichoice', 'match', 'numerical'], 250);
            $timelimit = $durationseconds ?: count($questions) * $secondsperquestion;
            $rename = $quiz && $expectedoldname !== '' && $quiz->name === $expectedoldname;
            if ($expectedoldname !== '' && (!$quiz || (!$rename && $quiz->name !== $quizname))) {
                self::conflict();
            }
            if ($rename && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                    JOIN {modules} m ON m.id = cm.module JOIN {quiz} q ON q.id = cm.instance
                    WHERE cm.course = ? AND cm.section = ? AND m.name = ? AND q.name = ? AND cm.id <> ?',
                    [$courseid, $section->id, 'quiz', $quizname, $quizcm->id])) {
                self::conflict();
            }
            $attemptcount = $quiz ? $DB->count_records('quiz_attempts', ['quiz' => $quiz->id]) : 0;
            if ($expectedoldname !== '' && $attemptcount) {
                self::conflict();
            }
            if ($quizcm && ($quizcm->visible || $quizcm->deletioninprogress || $quizcm->section != $section->id
                    || (!$rename && $quiz->name !== $quizname) || $quiz->preferredbehaviour !== 'deferredfeedback'
                    || (int)$quiz->attempts !== 0 || (int)$quiz->timelimit !== $timelimit
                    || $quiz->overduehandling !== 'graceperiod' || (int)$quiz->graceperiod !== $graceperiod)) {
                self::conflict();
            }
            $slots = $quiz ? quiz_pilot::slots((int)$quiz->id, \context_module::instance($quizcm->id)->id) : [];
            if (primary_chapter::has_existing_usage($courseid) && (!$yearcm || !$quiz || !$slots || $rename)) {
                self::conflict();
            }
            if ($quiz) {
                quiz_pilot::check_slots($quiz, $questions, $slots, $quiz->name, $quiz->name);
            }
            if ($expectedoldname !== '' && !$slots) {
                self::conflict();
            }
            $files = $DB->get_records('files', ['contextid' => $bankcontextid], 'id',
                'id,component,filearea,itemid,filepath,filename,contenthash');
            $hashdata = [$CFG->wwwroot, (int)$USER->id, $course, $currentowner,
                $parentsection, $yearcm, $section,
                $kind, $categorypath, $quizname, $quizidnumber, $secondsperquestion, $graceperiod,
                $quizcm, $quiz, $bank, $sources, $questions, $slots, $files, $expectedoldname, $attemptcount, $yeargrouped];
            if ($durationseconds) {
                $hashdata[] = $durationseconds;
            }
            $hash = hash('sha256', json_encode($hashdata, JSON_THROW_ON_ERROR));
            if ($dryrun) {
                $result = quiz_pilot::result(true, $hash, $quizcm ?: (object)['id' => 0], $questions, $slots);
                $result['action'] = $rename ? 'rename' : ($quiz ? ($slots ? 'keep' : 'populate') : 'create');
                return $result;
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            $transaction = $DB->start_delegated_transaction();
            if ($rename) {
                $actions = \core_courseformat\formatactions::cm($course);
                if (!$actions->rename((int)$quizcm->id, $quizname)) {
                    self::conflict();
                }
                $quiz = $DB->get_record('quiz', ['id' => $quizcm->instance], '*', MUST_EXIST);
                $slots = quiz_pilot::slots((int)$quiz->id, \context_module::instance($quizcm->id)->id);
                quiz_pilot::check_slots($quiz, $questions, $slots, $quizname, $quizname);
                $transaction->allow_commit();
                $result = quiz_pilot::result(false, $hash, $quizcm, $questions, $slots);
                $result['action'] = 'rename';
                return $result;
            }
            $changed = !$quizcm || !$slots;
            if (!$quizcm) {
                $module = chapter_pilot::quiz_data(
                    $courseid, (int)$section->section, $quizname, $quizidnumber);
                $module->attempts = 0;
                $module->timelimit = $timelimit;
                $module->overduehandling = 'graceperiod';
                $module->graceperiod = $graceperiod;
                $created = create_module($module);
                $quizcm = get_coursemodule_from_id('quiz', $created->coursemodule, $courseid, false, MUST_EXIST);
                require_capability('mod/quiz:manage', \context_module::instance($quizcm->id));
                $quiz = $DB->get_record('quiz', ['id' => $quizcm->instance], '*', MUST_EXIST);
                if ((int)$quiz->attempts !== 0 || (int)$quiz->timelimit !== $timelimit
                        || $quiz->overduehandling !== 'graceperiod' || (int)$quiz->graceperiod !== $graceperiod) {
                    self::conflict();
                }
            }
            if (!$slots) {
                $slots = quiz_pilot::populate($quizcm, $quiz, $questions, $quizname);
            }
            $transaction->allow_commit();
            $result = quiz_pilot::result(false, $hash, $quizcm, $questions, $slots);
            $result['action'] = $changed ? 'populate' : 'keep';
            return $result;
        } finally {
            if ($banklock) {
                $banklock->release();
            }
            $lock->release();
        }
    }

    public static function previous_category_pattern(string $exam, string $language): string {
        return '~^previous-year-question-bank/' . preg_quote($exam, '~') . '/[0-9]{4}(?:-(?:pi|pii))?/'
            . '(?:[^/\x00-\x1f\x7f]+/){1,6}' . preg_quote($language, '~') . '$~D';
    }

    public static function mock_category_pattern(string $exam, string $language): string {
        $papers = match ($exam) {
            'neet-ug' => 'full_paper',
            'jee-main' => 'full_paper|paper1',
            'jee-advanced' => 'full_paper|paper1|paper2',
            'wbjee' => 'full_paper|mathematics|physics_chemistry',
            default => '',
        };
        if ($papers === '') {
            self::conflict();
        }
        return '~^full-length-mock-papers/' . preg_quote($exam, '~') . '/[0-9]{4}/'
            . preg_quote($language, '~') . '/test_[0-9]{3}/(?:' . $papers . ')$~D';
    }

    private static function conflict(): never {
        throw new \moodle_exception('pilotquizconflict', 'local_bosonancecoursemanager');
    }
}
