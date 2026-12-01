<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\subject_adoption as manager;

class subject_adoption extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Exact managed course ID'),
            'sectionid' => new external_value(PARAM_INT, 'Exact existing subject section ID'),
            'identity' => new external_value(PARAM_RAW, 'Reviewed course identity'),
            'subjectkey' => new external_value(PARAM_RAW, 'Proposal subject or assessment section key'),
            'templatehash' => new external_value(PARAM_ALPHANUM, 'Reviewed proposal SHA-256'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
            'approve' => new external_value(PARAM_BOOL, 'Explicit mapping approval', VALUE_DEFAULT, false),
            'allowpopulated' => new external_value(PARAM_BOOL,
                'Explicitly allow mapping a populated section without adopting its contents', VALUE_DEFAULT, false),
        ]);
    }

    public static function execute(int $courseid, int $sectionid, string $identity, string $subjectkey, string $templatehash,
            bool $dryrun = true, string $expectedhash = '', bool $approve = false, bool $allowpopulated = false): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('courseid', 'sectionid', 'identity', 'subjectkey',
            'templatehash', 'dryrun', 'expectedhash', 'approve', 'allowpopulated'));
        return manager::run($p['courseid'], $p['sectionid'], $p['identity'], $p['subjectkey'], $p['templatehash'], $p['dryrun'],
            $p['expectedhash'], $p['approve'], $p['allowpopulated']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview state'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Plan hash'),
            'action' => new external_value(PARAM_ALPHA, 'adopt or keep'),
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'sectionid' => new external_value(PARAM_INT, 'Subject section ID'),
            'identity' => new external_value(PARAM_RAW, 'Course identity'),
            'subjectkey' => new external_value(PARAM_RAW, 'Subject or assessment section key'),
            'name' => new external_value(PARAM_RAW, 'Existing section name'),
            'templatehash' => new external_value(PARAM_ALPHANUM, 'Proposal SHA-256'),
            'modulecount' => new external_value(PARAM_INT, 'Existing modules, none adopted'),
        ]);
    }
}
