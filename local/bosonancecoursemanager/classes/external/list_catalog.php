<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

class list_catalog extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([]);
    }

    public static function execute(): array {
        global $CFG;

        self::validate_parameters(self::execute_parameters(), []);
        access::require_admin();
        require_once($CFG->dirroot . '/course/externallib.php');

        $categories = \core_course_external::get_categories([], true);
        $courseinfo = \core_course_external::get_courses_by_field('', '');

        return [
            'categories' => array_map(static function(array $category): array {
                return [
                    'id' => (int)$category['id'],
                    'parent' => (int)$category['parent'],
                    'name' => (string)$category['name'],
                    'idnumber' => (string)($category['idnumber'] ?? ''),
                    'visible' => (int)($category['visible'] ?? 1),
                    'depth' => (int)$category['depth'],
                    'path' => (string)$category['path'],
                ];
            }, $categories),
            'courses' => array_map(static function(array $course): array {
                return [
                    'id' => (int)$course['id'],
                    'categoryid' => (int)$course['categoryid'],
                    'fullname' => (string)$course['fullname'],
                    'shortname' => (string)$course['shortname'],
                    'idnumber' => (string)($course['idnumber'] ?? ''),
                    'visible' => (int)($course['visible'] ?? 1),
                    'lang' => (string)($course['lang'] ?? ''),
                ];
            }, $courseinfo['courses']),
        ];
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'categories' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Category ID'),
                'parent' => new external_value(PARAM_INT, 'Parent category ID'),
                'name' => new external_value(PARAM_RAW, 'Category name'),
                'idnumber' => new external_value(PARAM_RAW, 'Category external ID'),
                'visible' => new external_value(PARAM_INT, 'Whether the category is visible'),
                'depth' => new external_value(PARAM_INT, 'Category depth'),
                'path' => new external_value(PARAM_TEXT, 'Category path'),
            ])),
            'courses' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Course ID'),
                'categoryid' => new external_value(PARAM_INT, 'Course category ID'),
                'fullname' => new external_value(PARAM_RAW, 'Course full name'),
                'shortname' => new external_value(PARAM_RAW, 'Course short name'),
                'idnumber' => new external_value(PARAM_RAW, 'Course external ID'),
                'visible' => new external_value(PARAM_INT, 'Whether the course is visible'),
                'lang' => new external_value(PARAM_LANG, 'Course language'),
            ])),
        ]);
    }
}
