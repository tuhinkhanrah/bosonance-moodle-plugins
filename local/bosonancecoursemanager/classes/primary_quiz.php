<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class primary_quiz {
    private const MAX_IMPORTS = 20;
    private const MAX_QUESTIONS = 250;

    public static function run(int $courseid, int $chaptercmid, string $chapterid, string $title,
            string $quizidnumber, string $quizname, int $bankcontextid, string $categorypath,
            array $imports, bool $dryrun, string $expectedhash, string $quizkind = 'chapter',
            int $secondsperquestion = 0, int $graceperiod = 0, string $questiontype = ''): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/questionlib.php');
        $course = primary_content::guard_course($courseid, $dryrun);
        [, $language] = primary_content::chapter_identity($course, $chapterid);
        $chapterparts = explode(':', $chapterid);
        $categoryprefix = 'chapterwise-question-bank/' . implode('/', array_slice($chapterparts, 0, 4));
        $categorysuffix = $chapterparts[4] . '/' . str_replace('+', '_', $language);
        $ismanaged = $course->idnumber !== shared_quiz::COURSE_IDNUMBER;
        if ($quizkind === 'chapter') {
            $validcategory = preg_match('~^' . preg_quote($categoryprefix, '~') . '/[a-z0-9][a-z0-9-]*/'
                . preg_quote($categorysuffix, '~') . '$~D', $categorypath);
            $expectedname = $title . ' - Chapter Quiz';
            $idprefix = 'bcm:quiz:';
        } else if ($quizkind === 'pattern' && $ismanaged
                && preg_match('/^[a-z][a-z0-9_-]*$/D', $questiontype)
                && strlen($questiontype) <= 100) {
            $validcategory = preg_match('~^' . preg_quote($categoryprefix, '~') . '/[a-z0-9][a-z0-9-]*/'
                . preg_quote($categorysuffix, '~') . '$~D', $categorypath);
            $expectedname = $quizname;
            $idprefix = 'bcm:quiz-pattern:';
        } else if ($quizkind === 'exemplar' && $ismanaged && $chapterparts[0] === 'neet-ug') {
            $catalog = catalog_provenance::course($courseid, ['subject']);
            if ($catalog && $catalog['metadata']['sourceset'] !== 'ncert') {
                throw new \moodle_exception('sharedquizimports', 'local_bosonancecoursemanager');
            }
            $exemplarprefix = 'ncert-exemplar-question-bank/' . $chapterparts[2] . '/' . $chapterparts[3];
            $validcategory = preg_match('~^' . preg_quote($exemplarprefix, '~') . '/(?:keep|leep)[0-9]{3}/'
                . preg_quote(str_replace('+', '_', $language), '~') . '$~D', $categorypath);
            $expectedname = 'NCERT Exemplar Mock';
            $idprefix = 'bcm:exemplar-quiz:';
        } else {
            throw new \moodle_exception('sharedquizimports', 'local_bosonancecoursemanager');
        }
        if (!$validcategory
                || $title === '' || trim($title) !== $title || mb_strlen($title) > 200
                || $quizname === '' || $quizname !== $expectedname || mb_strlen($quizname) > 255
                || !preg_match('/^' . preg_quote($idprefix, '/') . '[0-9a-f]{32}$/D', $quizidnumber)
                || ($ismanaged
                    && $quizidnumber !== $idprefix . substr(hash('sha256',
                        $chapterid . ':' . $language . ($quizkind === 'pattern' ? ':' . $questiontype : '')), 0, 32))
                || ($quizkind !== 'pattern' && $questiontype !== '')
                || !(($secondsperquestion === 0 && $graceperiod === 0)
                    || ($ismanaged && $secondsperquestion >= 1 && $secondsperquestion <= 3600
                        && $graceperiod >= 1 && $graceperiod <= 3600))
                || !$imports || count($imports) > self::MAX_IMPORTS
                || !$DB->get_manager()->table_exists('local_bosonanceqbank_import')) {
            throw new \moodle_exception('sharedquizimports', 'local_bosonancecoursemanager');
        }
        $importids = [];
        $sourcehashes = [];
        foreach ($imports as $item) {
            if (!is_array($item) || !isset($item['importid'], $item['sha256'])
                    || !is_int($item['importid']) || $item['importid'] < 1
                    || !is_string($item['sha256']) || !preg_match('/^[0-9a-f]{64}$/D', $item['sha256'])
                    || isset($sourcehashes[$item['importid']])) {
                throw new \moodle_exception('sharedquizimports', 'local_bosonancecoursemanager');
            }
            $importids[] = $item['importid'];
            $sourcehashes[$item['importid']] = $item['sha256'];
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enableprimarycontent')) {
            throw new \moodle_exception('sharedquizdisabled', 'local_bosonancecoursemanager');
        }
        foreach (['quiz'] as $module) {
            if (!course_allowed_module($course, $module)) {
                throw new \moodle_exception('moduledisable', 'error', '', $module);
            }
            require_capability('mod/' . $module . ':addinstance', \context_course::instance($courseid));
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        $banklock = null;
        try {
            $course = primary_content::guard_course($courseid, $dryrun);
            $groupid = $quizkind === 'exemplar' ? 'exemplar' : 'practice';
            [$chapter, $section, $newlayout] = primary_content::chapter(
                $course, $chaptercmid, $chapterid, $groupid, $title);
            if (!$newlayout && ($chapter->name !== $title || $section->name !== $title)) {
                self::conflict();
            }
            require_capability('mod/quiz:addinstance', \context_course::instance($courseid));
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
                    WHERE cm.course = ? AND cm.section = ? AND q.name = ?',
                    [$courseid, $section->id, $quizname])) {
                self::conflict();
            }
            $quiz = $quizcm ? $DB->get_record('quiz', ['id' => $quizcm->instance], '*', MUST_EXIST) : false;
            if ($quizcm) {
                require_capability('mod/quiz:manage', \context_module::instance($quizcm->id));
            }
            if ($quizcm && ($quizcm->visible || $quizcm->deletioninprogress || $quizcm->section != $section->id
                    || $quiz->name !== $quizname
                    || $quiz->preferredbehaviour !== 'deferredfeedback')) {
                self::conflict();
            }
            [$questions, $sources] = quiz_pilot::questions($importids, $bankcontextid, $categorypath, '',
                $sourcehashes, ['multichoice', 'match', 'numerical'], self::MAX_QUESTIONS);
            $slots = $quiz ? quiz_pilot::slots((int)$quiz->id, \context_module::instance($quizcm->id)->id) : [];
            if ($quiz) {
                quiz_pilot::check_slots($quiz, $questions, $slots, $quizname, $quizname);
            }
            $timingrequested = $secondsperquestion > 0;
            $timelimit = count($questions) * $secondsperquestion;
            if ($quiz && $timingrequested) {
                $matches = (int)$quiz->attempts === 0 && (int)$quiz->timelimit === $timelimit
                    && $quiz->overduehandling === 'graceperiod' && (int)$quiz->graceperiod === $graceperiod;
                $emptydefaults = !$slots && (int)$quiz->attempts === 0 && (int)$quiz->timelimit === 0
                    && $quiz->overduehandling === 'autoabandon' && (int)$quiz->graceperiod === 0;
                if (!$matches && !$emptydefaults) {
                    self::conflict();
                }
            }
            $files = $DB->get_records('files', ['contextid' => $bankcontextid], 'id',
                'id,component,filearea,itemid,filepath,filename,contenthash');
            $hash = hash('sha256', json_encode(
                [$course, catalog_provenance::snapshot($courseid), $chapter, $section, $quizcm, $quiz, $bank,
                    $categorypath, $sources, $questions, $slots, $files,
                    $secondsperquestion, $graceperiod],
                JSON_THROW_ON_ERROR));
            if ($dryrun) {
                $result = quiz_pilot::result(true, $hash, $quizcm ?: (object)['id' => 0], $questions, $slots);
                $result['action'] = $quiz ? ($slots ? 'keep' : 'populate') : 'create';
                return $result;
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            $transaction = $DB->start_delegated_transaction();
            $created = !$quizcm;
            $needs_population = !$slots;
            if (!$quizcm) {
                $module = chapter_pilot::quiz_data($courseid, (int)$section->section, $quizname, $quizidnumber);
                if ($timingrequested) {
                    $module->attempts = 0;
                    $module->timelimit = $timelimit;
                    $module->overduehandling = 'graceperiod';
                    $module->graceperiod = $graceperiod;
                }
                $createdmodule = create_module($module);
                $quizcm = get_coursemodule_from_id('quiz', $createdmodule->coursemodule, $courseid, false, MUST_EXIST);
                require_capability('mod/quiz:manage', \context_module::instance($quizcm->id));
                $quiz = $DB->get_record('quiz', ['id' => $quizcm->instance], '*', MUST_EXIST);
            } else if ($timingrequested && !$slots && (int)$quiz->timelimit === 0) {
                $quiz->timelimit = $timelimit;
                $quiz->overduehandling = 'graceperiod';
                $quiz->graceperiod = $graceperiod;
                $quiz->timemodified = time();
                $DB->update_record('quiz', (object)[
                    'id' => $quiz->id, 'timelimit' => $quiz->timelimit,
                    'overduehandling' => $quiz->overduehandling, 'graceperiod' => $quiz->graceperiod,
                    'timemodified' => $quiz->timemodified,
                ]);
            }
            if (!$slots) {
                $slots = quiz_pilot::populate($quizcm, $quiz, $questions, $quizname);
            }
            $transaction->allow_commit();
            $result = quiz_pilot::result(false, $hash, $quizcm, $questions, $slots);
            $result['action'] = $created || $needs_population ? 'populate' : 'keep';
            return $result;
        } finally {
            if ($banklock) {
                $banklock->release();
            }
            $lock->release();
        }
    }

    private static function conflict(): never {
        throw new \moodle_exception('pilotquizconflict', 'local_bosonancecoursemanager');
    }
}
