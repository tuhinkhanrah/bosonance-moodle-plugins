<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class quiz_pilot {
    public const NAME = 'Chapter quiz (partial pilot)';
    private const CATEGORY = 'chapterwise-question-bank/neet-ug/ncert-old/class11/physics/keph1dd/keph101/english';

    public static function run(int $courseid, array $importids, bool $dryrun, string $expectedhash): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        require_once($CFG->libdir . '/questionlib.php');
        chapter_pilot::guard($courseid);
        if (!$importids || count($importids) > 10 || count(array_unique($importids)) !== count($importids)
                || min($importids) < 1 || !$DB->get_manager()->table_exists('local_bosonanceqbank_import')) {
            throw new \moodle_exception('pilotimports', 'local_bosonancecoursemanager');
        }
        sort($importids, SORT_NUMERIC);
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablepilot')) {
            throw new \moodle_exception('pilotdisabled', 'local_bosonancecoursemanager');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        $banklock = null;
        try {
            chapter_pilot::guard($courseid);
            [$cm, $quiz] = self::target($courseid);
            $context = \context_module::instance($cm->id);
            require_capability('mod/quiz:manage', $context);
            require_capability('moodle/question:useall', $context);
            $banklock = \core\lock\lock_config::get_lock_factory('local_bosonanceqbank_import')
                ->get_lock('context_' . $context->id, 10);
            if (!$banklock) {
                throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
            }
            [$questions, $sources] = self::questions($importids, $context->id);
            $slots = self::slots((int)$quiz->id, $context->id);
            self::check_slots($quiz, $questions, $slots);
            $files = $DB->get_records('files', ['contextid' => $context->id], 'id',
                'id,component,filearea,itemid,filepath,filename,contenthash');
            $hash = hash('sha256', json_encode([$cm, $quiz, $sources, $questions, $slots, $files], JSON_THROW_ON_ERROR));
            if ($dryrun) {
                return self::result(true, $hash, $cm, $questions, $slots);
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if (!$slots) {
                $transaction = $DB->start_delegated_transaction();
                $slots = self::populate($cm, $quiz, $questions, self::NAME);
                $transaction->allow_commit();
            }
            return self::result(false, $hash, $cm, $questions, $slots);
        } finally {
            if ($banklock) {
                $banklock->release();
            }
            $lock->release();
        }
    }

    private static function target(int $courseid): array {
        global $DB;

        $cms = $DB->get_records('course_modules', ['course' => $courseid, 'idnumber' => chapter_pilot::PREFIX . 'quiz']);
        if (count($cms) !== 1) {
            self::conflict();
        }
        $cm = get_coursemodule_from_id('quiz', reset($cms)->id, $courseid, false, MUST_EXIST);
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $section = $DB->get_record('course_sections', ['id' => $cm->section, 'course' => $courseid]);
        $chaptercms = $DB->get_records('course_modules', [
            'course' => $courseid, 'idnumber' => chapter_pilot::PREFIX . 'chapter',
        ]);
        if (count($chaptercms) !== 1) {
            self::conflict();
        }
        $chapter = get_coursemodule_from_id('subsection', reset($chaptercms)->id, $courseid, false, MUST_EXIST);
        if ($cm->visible || $cm->deletioninprogress || !$section || $section->component !== 'mod_subsection'
                || $section->itemid != $chapter->instance || $quiz->preferredbehaviour !== 'deferredfeedback'
                || !in_array($quiz->name, ['Chapter quiz (unpopulated pilot)', self::NAME], true)) {
            self::conflict();
        }
        return [$cm, $quiz];
    }

    public static function questions(array $importids, int $contextid,
            string $categorypath = self::CATEGORY, string $sourcesha256 = '',
            array $sourcehashes = [], array $allowedtypes = ['multichoice', 'match'],
            int $maxquestions = 100): array {
        global $DB;

        $questions = [];
        $sources = [];
        $entries = [];
        $importerror = ($sourcesha256 !== '' || $sourcehashes) ? 'sharedquizimports' : 'pilotimports';
        $supportedtypes = ['multichoice', 'match', 'numerical'];
        if (!$importids || count(array_unique($importids)) !== count($importids) || min($importids) < 1
                || !$allowedtypes || count($allowedtypes) !== count(array_unique($allowedtypes))
                || array_diff($allowedtypes, $supportedtypes) || $maxquestions < 1 || $maxquestions > 500
                || ($sourcesha256 !== '' && $sourcehashes)) {
            throw new \moodle_exception($importerror, 'local_bosonancecoursemanager');
        }
        if ($sourcehashes) {
            $expectedids = array_map('intval', array_keys($sourcehashes));
            $actualids = array_map('intval', $importids);
            sort($expectedids, SORT_NUMERIC);
            sort($actualids, SORT_NUMERIC);
            if ($expectedids !== $actualids) {
                throw new \moodle_exception('sharedquizimports', 'local_bosonancecoursemanager');
            }
        }
        foreach ($importids as $id) {
            $audit = $DB->get_record('local_bosonanceqbank_import', ['id' => $id]);
            $expectedhash = $sourcesha256 !== '' ? $sourcesha256 : ($sourcehashes[$id] ?? '');
            $hashrequired = $sourcesha256 !== '' || $sourcehashes;
            if (!$audit || $audit->contextid != $contextid || $audit->duplicateoverride
                    || ($hashrequired && (!is_string($expectedhash)
                        || !preg_match('/^[0-9a-f]{64}$/D', $expectedhash)
                        || !hash_equals($audit->sha256, $expectedhash)))) {
                throw new \moodle_exception($importerror, 'local_bosonancecoursemanager');
            }
            $ids = json_decode($audit->questionids, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($ids) || count($ids) !== (int)$audit->questioncount || !$ids
                    || count($questions) + count($ids) > $maxquestions) {
                throw new \moodle_exception($importerror, 'local_bosonancecoursemanager');
            }
            $sources[] = [(int)$audit->id, $audit->sha256, $ids];
            foreach ($ids as $questionid) {
                $row = $DB->get_record_sql('SELECT q.*, qv.version, qv.status, qv.questionbankentryid,
                        qbe.questioncategoryid AS category
                    FROM {question} q JOIN {question_versions} qv ON qv.questionid = q.id
                    JOIN {question_bank_entries} qbe ON qbe.id = qv.questionbankentryid WHERE q.id = ?', [$questionid]);
                if (!$row || $row->status !== 'ready' || !in_array($row->qtype, $allowedtypes, true)
                        || ($sourcesha256 !== '' && ((int)$row->version !== 1
                            || (int)$row->timemodified > (int)$audit->timecreated))
                        || !is_finite((float)$row->defaultmark) || $row->defaultmark <= 0
                        || isset($entries[$row->questionbankentryid])
                        || $DB->count_records('question_versions', ['questionbankentryid' => $row->questionbankentryid]) !== 1) {
                    self::conflict();
                }
                $category = $DB->get_record('question_categories', ['id' => $row->category], '*', MUST_EXIST);
                $segments = [];
                $visited = [];
                while ($category->parent) {
                    if ($category->contextid != $contextid || isset($visited[$category->id])) {
                        self::conflict();
                    }
                    $visited[$category->id] = true;
                    array_unshift($segments, $category->name);
                    $category = $DB->get_record('question_categories', ['id' => $category->parent], '*', MUST_EXIST);
                }
                if ($category->contextid != $contextid || implode('/', $segments) !== $categorypath) {
                    self::conflict();
                }
                question_require_capability_on($row->id, 'use');
                $definition = clone $row;
                get_question_options($definition, true);
                $entries[$row->questionbankentryid] = true;
                $questions[] = [
                    'questionid' => (int)$row->id, 'entryid' => (int)$row->questionbankentryid,
                    'version' => (int)$row->version, 'qtype' => $row->qtype, 'maxmark' => (float)$row->defaultmark,
                    'fingerprint' => hash('sha256', json_encode($definition, JSON_THROW_ON_ERROR)),
                ];
            }
        }
        return [$questions, $sources];
    }

    public static function populate(\stdClass $cm, \stdClass $quiz, array $questions, string $name): array {
        global $DB;

        foreach ($questions as $index => $question) {
            quiz_add_quiz_question($question['questionid'], $quiz, $index + 1);
        }
        $quizobj = \mod_quiz\quiz_settings::create($quiz->id);
        $structure = $quizobj->get_structure();
        foreach ($structure->get_slots() as $slot) {
            $structure->update_slot_version((int)$slot->id, $questions[$slot->slot - 1]['version']);
        }
        $calculator = $quizobj->get_grade_calculator();
        $calculator->recompute_quiz_sumgrades();
        $calculator->update_quiz_maximum_grade(array_sum(array_column($questions, 'maxmark')));
        set_coursemodule_name($cm->id, $name);
        $slots = self::slots((int)$quiz->id, \context_module::instance($cm->id)->id);
        $updated = $DB->get_record('quiz', ['id' => $quiz->id], '*', MUST_EXIST);
        self::check_slots($updated, $questions, $slots, $name);
        return $slots;
    }

    public static function slots(int $quizid, int $contextid): array {
        global $DB;

        return array_values($DB->get_records_sql('SELECT s.id, s.slot, s.page, s.maxmark, s.requireprevious,
                s.quizgradeitemid, qr.questionbankentryid, qr.version
            FROM {quiz_slots} s LEFT JOIN {question_references} qr ON qr.itemid = s.id
                AND qr.component = ? AND qr.questionarea = ? AND qr.usingcontextid = ?
            WHERE s.quizid = ? ORDER BY s.slot', ['mod_quiz', 'slot', $contextid, $quizid]));
    }

    public static function check_slots(\stdClass $quiz, array $questions, array $slots,
            string $name = self::NAME, string $emptyname = 'Chapter quiz (unpopulated pilot)'): void {
        if (!$slots) {
            if ($quiz->name !== $emptyname || (float)$quiz->grade !== 0.0
                    || (float)$quiz->sumgrades !== 0.0) {
                self::conflict();
            }
            return;
        }
        $total = array_sum(array_column($questions, 'maxmark'));
        if (count($slots) !== count($questions) || $quiz->name !== $name
                || abs($quiz->grade - $total) > 0.000001 || abs($quiz->sumgrades - $total) > 0.000001) {
            self::conflict();
        }
        foreach ($slots as $index => $slot) {
            $question = $questions[$index];
            if ($slot->slot != $index + 1 || $slot->page != $index + 1 || $slot->requireprevious
                    || $slot->quizgradeitemid !== null || $slot->questionbankentryid != $question['entryid']
                    || $slot->version != $question['version'] || abs($slot->maxmark - $question['maxmark']) > 0.000001) {
                self::conflict();
            }
        }
    }

    public static function result(bool $dryrun, string $hash, \stdClass $cm, array $questions, array $slots): array {
        foreach ($questions as $index => &$question) {
            unset($question['fingerprint']);
            $question['slot'] = $index + 1;
            $question['slotid'] = $slots ? (int)$slots[$index]->id : 0;
        }
        unset($question);
        return ['dryrun' => $dryrun, 'planhash' => $hash, 'quizcmid' => (int)$cm->id,
            'action' => $slots ? 'keep' : 'populate', 'questioncount' => count($questions),
            'totalmarks' => array_sum(array_column($questions, 'maxmark')), 'questions' => $questions];
    }

    private static function conflict(): never {
        throw new \moodle_exception('pilotquizconflict', 'local_bosonancecoursemanager');
    }
}
