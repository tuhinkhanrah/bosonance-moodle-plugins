<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\course_structure as manager;

class course_structure extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Explicit plugin-owned hidden course'),
            'templatehash' => new external_value(PARAM_ALPHANUM, 'Reviewed course proposal SHA-256'),
            'desiredjson' => new external_value(PARAM_RAW, 'Ordered structure from a read-only template plan'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed operation plan hash', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute(int $courseid, string $templatehash, string $desiredjson,
            bool $dryrun = true, string $expectedhash = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'courseid', 'templatehash', 'desiredjson', 'dryrun', 'expectedhash'));
        access::require_admin();
        return manager::run($params['courseid'], $params['templatehash'], $params['desiredjson'],
            $params['dryrun'], $params['expectedhash']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Reviewed operation hash'),
            'courseid' => new external_value(PARAM_INT, 'Exact target course'),
            'action' => new external_value(PARAM_ALPHA, 'blocked, apply, keep or applied'),
            'operations' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'Planned operation')),
            'blockers' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'Unresolved or unmanaged-content conflict')),
        ]);
    }
}
