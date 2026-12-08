<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

class assessment_quiz extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Managed hidden Class 12 course'),
            'kind' => new external_value(PARAM_ALPHANUMEXT, 'previous-year or full-mock'),
            'categorypath' => new external_value(PARAM_RAW, 'Exact audited question-bank category'),
            'quizname' => new external_value(PARAM_TEXT, 'Reviewed assessment name'),
            'quizidnumber' => new external_value(PARAM_TEXT, 'Stable assessment identity'),
            'bankcontextid' => new external_value(PARAM_INT, 'Shared question-bank module context'),
            'importid' => new external_value(PARAM_INT, 'Audited qbank import ID'),
            'sourcesha256' => new external_value(PARAM_ALPHANUM, 'Source XML SHA-256'),
            'secondsperquestion' => new external_value(PARAM_INT, 'Quiz time in seconds per question'),
            'graceperiod' => new external_value(PARAM_INT, 'Submission-only grace period in seconds'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
            'expectedoldname' => new external_value(PARAM_TEXT, 'Exact legacy name to rename, or empty', VALUE_DEFAULT, ''),
            'yeargrouped' => new external_value(PARAM_BOOL, 'Require the managed year subsection', VALUE_DEFAULT, false),
            'durationseconds' => new external_value(PARAM_INT, 'Total quiz duration in seconds, or zero for legacy pacing',
                VALUE_DEFAULT, 0),
        ]);
    }

    public static function execute(int $courseid, string $kind, string $categorypath, string $quizname,
            string $quizidnumber, int $bankcontextid, int $importid, string $sourcesha256,
            int $secondsperquestion, int $graceperiod, bool $dryrun = true, string $expectedhash = '',
            string $expectedoldname = '', bool $yeargrouped = false, int $durationseconds = 0): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'kind' => $kind, 'categorypath' => $categorypath, 'quizname' => $quizname,
            'quizidnumber' => $quizidnumber, 'bankcontextid' => $bankcontextid, 'importid' => $importid,
            'sourcesha256' => $sourcesha256, 'secondsperquestion' => $secondsperquestion, 'graceperiod' => $graceperiod,
            'dryrun' => $dryrun, 'expectedhash' => $expectedhash, 'expectedoldname' => $expectedoldname,
            'yeargrouped' => $yeargrouped, 'durationseconds' => $durationseconds,
        ]);
        access::require_admin();
        self::validate_context(\context_course::instance($params['courseid']));
        self::validate_context(\context::instance_by_id($params['bankcontextid'], MUST_EXIST));
        return \local_bosonancecoursemanager\assessment_quiz::run(
            $params['courseid'], $params['kind'], $params['categorypath'], $params['quizname'],
            $params['quizidnumber'], $params['bankcontextid'], $params['importid'], $params['sourcesha256'],
            $params['secondsperquestion'], $params['graceperiod'], $params['dryrun'], $params['expectedhash'],
            $params['expectedoldname'], $params['yeargrouped'], $params['durationseconds']);
    }

    public static function execute_returns(): external_single_structure {
        return pilot_quiz::execute_returns();
    }
}
