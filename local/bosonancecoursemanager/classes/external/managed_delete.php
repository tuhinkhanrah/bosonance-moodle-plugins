<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\managed_delete as manager;

class managed_delete extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Exact managed course ID'),
            'courseidnumber' => new external_value(PARAM_RAW, 'Expected current course idnumber'),
            'targettype' => new external_value(PARAM_ALPHA, 'course, section or module'),
            'targetid' => new external_value(PARAM_INT, 'Exact section/module ID, or zero for course'),
            'targetname' => new external_value(PARAM_RAW, 'Exact current target name'),
            'targetidnumber' => new external_value(PARAM_RAW, 'Exact module idnumber, or empty'),
            'targetmodule' => new external_value(PARAM_ALPHANUMEXT, 'Exact Moodle module name, or empty'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed operation plan hash', VALUE_DEFAULT, ''),
            'confirmdelete' => new external_value(PARAM_BOOL, 'Explicit delete confirmation', VALUE_DEFAULT, false),
            'allowpopulated' => new external_value(PARAM_BOOL,
                'Acknowledge enrolments, quiz attempts or nested content', VALUE_DEFAULT, false),
        ]);
    }

    public static function execute(int $courseid, string $courseidnumber, string $targettype, int $targetid,
            string $targetname, string $targetidnumber, string $targetmodule, bool $dryrun = true,
            string $expectedhash = '', bool $confirmdelete = false, bool $allowpopulated = false): array {
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'courseid', 'courseidnumber', 'targettype', 'targetid', 'targetname', 'targetidnumber',
            'targetmodule', 'dryrun', 'expectedhash', 'confirmdelete', 'allowpopulated'));
        access::require_admin();
        self::validate_context(\context_course::instance($params['courseid']));
        return manager::run($params['courseid'], $params['courseidnumber'], $params['targettype'],
            $params['targetid'], $params['targetname'], $params['targetidnumber'], $params['targetmodule'],
            $params['dryrun'], $params['expectedhash'], $params['confirmdelete'], $params['allowpopulated']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview state'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Reviewed operation plan hash'),
            'courseid' => new external_value(PARAM_INT, 'Exact managed course ID'),
            'courseidnumber' => new external_value(PARAM_RAW, 'Verified course idnumber'),
            'targettype' => new external_value(PARAM_ALPHA, 'course, section or module'),
            'targetid' => new external_value(PARAM_INT, 'Exact target ID'),
            'targetname' => new external_value(PARAM_RAW, 'Exact target name'),
            'targetidnumber' => new external_value(PARAM_RAW, 'Exact target module idnumber'),
            'targetmodule' => new external_value(PARAM_ALPHANUMEXT, 'Exact target module type'),
            'modulecount' => new external_value(PARAM_INT, 'Activities included in deletion'),
            'sectioncount' => new external_value(PARAM_INT, 'Course section count'),
            'enrolmentcount' => new external_value(PARAM_INT, 'Course user-enrolment count'),
            'attemptcount' => new external_value(PARAM_INT, 'Quiz attempts included in deletion'),
            'requiresacknowledgement' => new external_value(PARAM_BOOL, 'Whether populated-data acknowledgement is required'),
            'action' => new external_value(PARAM_ALPHA, 'delete'),
        ]);
    }
}
