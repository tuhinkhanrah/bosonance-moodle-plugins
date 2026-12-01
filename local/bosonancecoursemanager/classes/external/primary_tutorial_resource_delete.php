<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\primary_resource_delete;

class primary_tutorial_resource_delete extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Explicit hidden localhost pilot course'),
            'chaptercmid' => new external_value(PARAM_INT, 'Reviewed hidden chapter subsection module ID'),
            'chapterid' => new external_value(PARAM_RAW, 'Reviewed Class 11 NCERT chapter identity'),
            'resourcecmid' => new external_value(PARAM_INT, 'Exact managed tutorial resource module ID'),
            'idnumber' => new external_value(PARAM_TEXT, 'Stable tutorial resource identity'),
            'expectedsha256' => new external_value(PARAM_ALPHANUM, 'Reviewed existing file SHA-256'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
            'allowdelete' => new external_value(PARAM_BOOL, 'Explicitly approve deletion',
                VALUE_DEFAULT, false),
        ]);
    }

    public static function execute(int $courseid, int $chaptercmid, string $chapterid, int $resourcecmid,
            string $idnumber, string $expectedsha256, bool $dryrun = true, string $expectedhash = '',
            bool $allowdelete = false): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'chaptercmid' => $chaptercmid, 'chapterid' => $chapterid,
            'resourcecmid' => $resourcecmid, 'idnumber' => $idnumber, 'expectedsha256' => $expectedsha256,
            'dryrun' => $dryrun, 'expectedhash' => $expectedhash, 'allowdelete' => $allowdelete,
        ]);
        access::require_admin();
        self::validate_context(\context_course::instance($params['courseid']));
        return primary_resource_delete::run($params['courseid'], $params['chaptercmid'], $params['chapterid'],
            $params['resourcecmid'], $params['idnumber'], $params['expectedsha256'], $params['dryrun'],
            $params['expectedhash'], $params['allowdelete']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview state'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Plan hash'),
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'chaptercmid' => new external_value(PARAM_INT, 'Chapter module ID'),
            'resourcecmid' => new external_value(PARAM_INT, 'Exact resource module ID'),
            'idnumber' => new external_value(PARAM_TEXT, 'Stable tutorial resource identity'),
            'action' => new external_value(PARAM_ALPHA, 'delete'),
            'sha256' => new external_value(PARAM_ALPHANUM, 'Reviewed existing file checksum'),
        ]);
    }
}
