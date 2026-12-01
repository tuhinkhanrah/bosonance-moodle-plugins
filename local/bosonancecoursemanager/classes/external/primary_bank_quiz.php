<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\primary_quiz;
use local_bosonancecoursemanager\external\access;

class primary_bank_quiz extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Exact hidden managed subject or supported legacy course'),
            'chaptercmid' => new external_value(PARAM_INT, 'Reviewed hidden chapter subsection module ID'),
            'chapterid' => new external_value(PARAM_RAW, 'Reviewed exam:source:class:subject:chapter identity'),
            'title' => new external_value(PARAM_TEXT, 'Reviewed chapter title'),
            'quizidnumber' => new external_value(PARAM_TEXT, 'Stable primary quiz identity'),
            'quizname' => new external_value(PARAM_TEXT, 'Exact reviewed primary quiz name'),
            'bankcontextid' => new external_value(PARAM_INT, 'Shared question-bank module context'),
            'categorypath' => new external_value(PARAM_RAW, 'Exact primary question category path below top'),
            'imports' => new external_multiple_structure(new external_single_structure([
                'importid' => new external_value(PARAM_INT, 'Audited qbank import ID'),
                'sha256' => new external_value(PARAM_ALPHANUM, 'Source XML SHA-256'),
            ])),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
            'quizkind' => new external_value(PARAM_ALPHA, 'chapter or exemplar', VALUE_DEFAULT, 'chapter'),
            'secondsperquestion' => new external_value(PARAM_INT, 'Reviewed seconds per question, or zero to preserve', VALUE_DEFAULT, 0),
            'graceperiod' => new external_value(PARAM_INT, 'Reviewed submission grace seconds, or zero to preserve', VALUE_DEFAULT, 0),
            'questiontype' => new external_value(PARAM_ALPHANUMEXT, 'Question-type catalog key for pattern quizzes', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute(int $courseid, int $chaptercmid, string $chapterid, string $title,
            string $quizidnumber, string $quizname, int $bankcontextid, string $categorypath,
            array $imports, bool $dryrun = true, string $expectedhash = '', string $quizkind = 'chapter',
            int $secondsperquestion = 0, int $graceperiod = 0, string $questiontype = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'chaptercmid' => $chaptercmid, 'chapterid' => $chapterid,
            'title' => $title, 'quizidnumber' => $quizidnumber, 'quizname' => $quizname,
            'bankcontextid' => $bankcontextid, 'categorypath' => $categorypath, 'imports' => $imports,
            'dryrun' => $dryrun, 'expectedhash' => $expectedhash, 'quizkind' => $quizkind,
            'secondsperquestion' => $secondsperquestion, 'graceperiod' => $graceperiod,
            'questiontype' => $questiontype,
        ]);
        access::require_admin();
        self::validate_context(\context_course::instance($params['courseid']));
        self::validate_context(\context::instance_by_id($params['bankcontextid'], MUST_EXIST));
        return primary_quiz::run($params['courseid'], $params['chaptercmid'], $params['chapterid'],
            $params['title'], $params['quizidnumber'], $params['quizname'], $params['bankcontextid'],
            $params['categorypath'], $params['imports'], $params['dryrun'], $params['expectedhash'],
            $params['quizkind'], $params['secondsperquestion'], $params['graceperiod'], $params['questiontype']);
    }

    public static function execute_returns(): external_single_structure {
        return pilot_quiz::execute_returns();
    }
}
