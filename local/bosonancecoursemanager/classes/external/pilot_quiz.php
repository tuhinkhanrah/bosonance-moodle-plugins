<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\quiz_pilot;

class pilot_quiz extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Hidden local pilot course ID'),
            'importids' => new external_multiple_structure(new external_value(PARAM_INT, 'Existing qbank import audit ID')),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute(int $courseid, array $importids, bool $dryrun = true, string $expectedhash = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'importids' => $importids, 'dryrun' => $dryrun, 'expectedhash' => $expectedhash,
        ]);
        access::require_admin();
        self::validate_context(\context_course::instance($params['courseid']));
        return quiz_pilot::run($params['courseid'], $params['importids'], $params['dryrun'], $params['expectedhash']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'SHA-256 of reviewed source and target state'),
            'quizcmid' => new external_value(PARAM_INT, 'Quiz course module ID'),
            'action' => new external_value(PARAM_ALPHA, 'Planned or completed quiz action'),
            'questioncount' => new external_value(PARAM_INT, 'Selected imported questions; not source completeness'),
            'totalmarks' => new external_value(PARAM_FLOAT, 'Sum of imported default marks, without rescaling'),
            'questions' => new external_multiple_structure(new external_single_structure([
                'questionid' => new external_value(PARAM_INT, 'Version-specific imported question ID'),
                'entryid' => new external_value(PARAM_INT, 'Bank entry ID'),
                'version' => new external_value(PARAM_INT, 'Pinned version'),
                'qtype' => new external_value(PARAM_PLUGIN, 'Stored Moodle question type'),
                'maxmark' => new external_value(PARAM_FLOAT, 'Imported default mark'),
                'slot' => new external_value(PARAM_INT, 'Deterministic slot/page number'),
                'slotid' => new external_value(PARAM_INT, 'Resolved slot ID or zero before population'),
            ])),
        ]);
    }
}
