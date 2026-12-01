<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\chapter_pilot;

class pilot_chapter extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Hidden local pilot course ID'),
            'htmlbase64' => new external_value(PARAM_RAW, 'Standalone UTF-8 HTML tutorial bytes, base64 encoded'),
            'pdfbase64' => new external_value(PARAM_RAW, 'PDF tutorial bytes, base64 encoded'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash required for writes', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute(int $courseid, string $htmlbase64, string $pdfbase64,
            bool $dryrun = true, string $expectedhash = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'htmlbase64' => $htmlbase64, 'pdfbase64' => $pdfbase64,
            'dryrun' => $dryrun, 'expectedhash' => $expectedhash,
        ]);
        access::require_admin();
        self::validate_context(\context_course::instance($params['courseid']));
        return chapter_pilot::run($params['courseid'], $params['htmlbase64'], $params['pdfbase64'],
            $params['dryrun'], $params['expectedhash']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Whether this was a preview'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'SHA-256 of requested assets and managed target state'),
            'objects' => new external_multiple_structure(new external_single_structure([
                'key' => new external_value(PARAM_ALPHA, 'Managed object role'),
                'action' => new external_value(PARAM_ALPHA, 'create or keep'),
                'id' => new external_value(PARAM_INT, 'Section ID for subject; course-module ID for other roles, or zero'),
            ])),
        ]);
    }
}
