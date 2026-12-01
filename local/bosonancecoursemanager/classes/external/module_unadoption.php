<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\module_unadoption as manager;

class module_unadoption extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Exact managed course ID'),
            'courseidentity' => new external_value(PARAM_RAW, 'Reviewed course identity'),
            'courseidnumber' => new external_value(PARAM_RAW, 'Exact native course idnumber'),
            'identity' => new external_value(PARAM_RAW, 'Exact mapped identity'),
            'cmid' => new external_value(PARAM_INT, 'Exact mapped course module ID'),
            'nativeidnumber' => new external_value(PARAM_RAW, 'Native module idnumber recorded by the mapping'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
            'approve' => new external_value(PARAM_BOOL, 'Explicit removal approval', VALUE_DEFAULT, false),
        ]);
    }

    public static function execute(int $courseid, string $courseidentity, string $courseidnumber, string $identity,
            int $cmid, string $nativeidnumber, bool $dryrun = true, string $expectedhash = '',
            bool $approve = false): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('courseid', 'courseidentity', 'courseidnumber',
            'identity', 'cmid', 'nativeidnumber', 'dryrun', 'expectedhash', 'approve'));
        return manager::run($p['courseid'], $p['courseidentity'], $p['courseidnumber'], $p['identity'], $p['cmid'],
            $p['nativeidnumber'], $p['dryrun'], $p['expectedhash'], $p['approve']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview state'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Plan hash'),
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'identity' => new external_value(PARAM_RAW, 'Removed managed identity'),
            'cmid' => new external_value(PARAM_INT, 'Module ID'),
            'nativeidnumber' => new external_value(PARAM_RAW, 'Recorded native idnumber'),
        ]);
    }
}
