<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\shared_quiz;

class shared_bank_quiz extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'quizcmid' => new external_value(PARAM_INT, 'Explicit managed hidden pilot quiz module ID'),
            'bankcontextid' => new external_value(PARAM_INT, 'Shared qbank module context ID'),
            'importid' => new external_value(PARAM_INT, 'Confirmed qbank import audit ID'),
            'sourcesha256' => new external_value(PARAM_ALPHANUM, 'Reviewed source XML SHA-256'),
            'categorypath' => new external_value(PARAM_RAW, 'Exact Exemplar category path below top'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview only by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
            'quizname' => new external_value(PARAM_TEXT, 'Exact reviewed managed quiz name',
                VALUE_DEFAULT, shared_quiz::NAME),
        ]);
    }

    public static function execute(int $quizcmid, int $bankcontextid, int $importid, string $sourcesha256,
            string $categorypath, bool $dryrun = true, string $expectedhash = '',
            string $quizname = shared_quiz::NAME): array {
        $params = self::validate_parameters(self::execute_parameters(),
            compact('quizcmid', 'bankcontextid', 'importid', 'sourcesha256', 'categorypath', 'dryrun', 'expectedhash', 'quizname'));
        access::require_admin();
        self::validate_context(\context_module::instance($params['quizcmid']));
        self::validate_context(\context::instance_by_id($params['bankcontextid'], MUST_EXIST));
        return shared_quiz::run($params['quizcmid'], $params['bankcontextid'], $params['importid'],
            $params['sourcesha256'], $params['categorypath'], $params['dryrun'], $params['expectedhash'], $params['quizname']);
    }

    public static function execute_returns(): external_single_structure {
        return pilot_quiz::execute_returns();
    }
}
