<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\primary_resource;

class primary_tutorial_resource extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Exact hidden managed subject or supported legacy course'),
            'chaptercmid' => new external_value(PARAM_INT, 'Reviewed hidden chapter subsection module ID'),
            'chapterid' => new external_value(PARAM_RAW, 'Reviewed exam:source:class:subject:chapter identity'),
            'chaptertitle' => new external_value(PARAM_TEXT, 'Reviewed chapter title'),
            'role' => new external_value(PARAM_ALPHA, 'Tutorial role: html or pdf'),
            'idnumber' => new external_value(PARAM_TEXT, 'Stable tutorial resource identity'),
            'filename' => new external_value(PARAM_FILE, 'Exact tutorial filename'),
            'contentbase64' => new external_value(PARAM_RAW, 'Verified tutorial bytes, base64 encoded'),
            'sha256' => new external_value(PARAM_ALPHANUM, 'Verified tutorial SHA-256'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
            'allowupdate' => new external_value(PARAM_BOOL, 'Explicitly approve updating an existing resource',
                VALUE_DEFAULT, false),
        ]);
    }

    public static function execute(int $courseid, int $chaptercmid, string $chapterid, string $chaptertitle,
            string $role, string $idnumber, string $filename, string $contentbase64, string $sha256,
            bool $dryrun = true, string $expectedhash = '', bool $allowupdate = false): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid, 'chaptercmid' => $chaptercmid, 'chapterid' => $chapterid,
            'chaptertitle' => $chaptertitle, 'role' => $role, 'idnumber' => $idnumber, 'filename' => $filename,
            'contentbase64' => $contentbase64, 'sha256' => $sha256, 'dryrun' => $dryrun,
            'expectedhash' => $expectedhash, 'allowupdate' => $allowupdate,
        ]);
        access::require_admin();
        self::validate_context(\context_course::instance($params['courseid']));
        return primary_resource::run($params['courseid'], $params['chaptercmid'], $params['chapterid'],
            $params['chaptertitle'], $params['role'], $params['idnumber'], $params['filename'],
            $params['contentbase64'], $params['sha256'], $params['dryrun'], $params['expectedhash'],
            $params['allowupdate']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview state'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Plan hash'),
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'chaptercmid' => new external_value(PARAM_INT, 'Chapter module ID'),
            'resourcecmid' => new external_value(PARAM_INT, 'Resource module ID, or zero before creation'),
            'action' => new external_value(PARAM_ALPHA, 'create, update or keep'),
            'role' => new external_value(PARAM_ALPHA, 'Tutorial file role'),
            'sha256' => new external_value(PARAM_ALPHANUM, 'Verified tutorial checksum'),
        ]);
    }
}
