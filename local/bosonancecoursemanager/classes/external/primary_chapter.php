<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\primary_chapter as manager;

class primary_chapter extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Explicit plugin-owned hidden course'),
            'templatehash' => new external_value(PARAM_ALPHANUM, 'Reviewed proposal SHA-256'),
            'chapterid' => new external_value(PARAM_RAW, 'Exact chapter identity from the reviewed template'),
            'title' => new external_value(PARAM_TEXT, 'Exact chapter title from the reviewed template'),
            'chapteridnumber' => new external_value(PARAM_TEXT, 'Deterministic chapter idnumber'),
            'quizidnumber' => new external_value(PARAM_TEXT, 'Deterministic quiz idnumber'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed operation plan hash', VALUE_DEFAULT, ''),
            'allowupdate' => new external_value(PARAM_BOOL, 'Approve a reviewed case-only title update', VALUE_DEFAULT, false),
            'previouschapters' => new external_multiple_structure(
                new external_value(PARAM_TEXT, 'Prior chapter idnumber'), 'Exact preceding chapter order', VALUE_DEFAULT, []),
        ]);
    }

    public static function execute(int $courseid, string $templatehash, string $chapterid, string $title,
            string $chapteridnumber, string $quizidnumber, bool $dryrun = true, string $expectedhash = '',
            bool $allowupdate = false, array $previouschapters = []): array {
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'courseid', 'templatehash', 'chapterid', 'title', 'chapteridnumber', 'quizidnumber',
            'dryrun', 'expectedhash', 'allowupdate', 'previouschapters'));
        access::require_admin();
        return manager::run($params['courseid'], $params['templatehash'], $params['chapterid'], $params['title'],
            $params['chapteridnumber'], $params['quizidnumber'], $params['dryrun'], $params['expectedhash'],
            $params['allowupdate'], $params['previouschapters']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Reviewed operation hash'),
            'courseid' => new external_value(PARAM_INT, 'Exact target course'),
            'subjectsectionid' => new external_value(PARAM_INT, 'Managed subject section ID or zero'),
            'chaptercmid' => new external_value(PARAM_INT, 'Managed subsection module ID or zero'),
            'quizcmid' => new external_value(PARAM_INT, 'Managed quiz module ID or zero'),
            'chapterid' => new external_value(PARAM_RAW, 'Exact semantic chapter identity'),
            'chapteridnumber' => new external_value(PARAM_TEXT, 'Deterministic chapter idnumber'),
            'quizidnumber' => new external_value(PARAM_TEXT, 'Deterministic quiz idnumber'),
            'currenttitle' => new external_value(PARAM_TEXT, 'Existing chapter title, or empty'),
            'currentquizname' => new external_value(PARAM_TEXT, 'Existing quiz name, or empty'),
            'action' => new external_value(PARAM_ALPHA, 'create, keep or update'),
        ]);
    }
}
