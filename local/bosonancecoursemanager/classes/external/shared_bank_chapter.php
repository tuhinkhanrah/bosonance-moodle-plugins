<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\shared_chapter;

class shared_bank_chapter extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Explicit hidden shared-bank pilot course'),
            'bankcontextid' => new external_value(PARAM_INT, 'Shared bank module context'),
            'importid' => new external_value(PARAM_INT, 'Reviewed import audit'),
            'sourcesha256' => new external_value(PARAM_ALPHANUM, 'Reviewed source XML hash'),
            'categorypath' => new external_value(PARAM_RAW, 'Exact Exemplar path below top'),
            'chapterid' => new external_value(PARAM_RAW, 'Reviewed Class 11 NCERT chapter identity'),
            'title' => new external_value(PARAM_TEXT, 'Reviewed chapter title'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute(int $courseid, int $bankcontextid, int $importid, string $sourcesha256,
            string $categorypath, string $chapterid, string $title, bool $dryrun = true, string $expectedhash = ''): array {
        $p = self::validate_parameters(self::execute_parameters(),
            compact('courseid', 'bankcontextid', 'importid', 'sourcesha256', 'categorypath',
                'chapterid', 'title', 'dryrun', 'expectedhash'));
        access::require_admin();
        self::validate_context(\context_course::instance($p['courseid']));
        self::validate_context(\context::instance_by_id($p['bankcontextid'], MUST_EXIST));
        return shared_chapter::run($p['courseid'], $p['bankcontextid'], $p['importid'], $p['sourcesha256'],
            $p['categorypath'], $p['chapterid'], $p['title'], $p['dryrun'], $p['expectedhash']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Reviewed state hash'),
            'courseid' => new external_value(PARAM_INT, 'Target pilot course'),
            'subjectsectionid' => new external_value(PARAM_INT, 'Subject section ID or zero'),
            'chaptercmid' => new external_value(PARAM_INT, 'Chapter subsection module ID or zero'),
            'quizcmid' => new external_value(PARAM_INT, 'Quiz module ID or zero'),
            'quizname' => new external_value(PARAM_TEXT, 'Reviewed quiz name'),
            'action' => new external_value(PARAM_ALPHA, 'create, organize or keep'),
        ]);
    }
}
