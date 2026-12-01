<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class course_shell {
    public static function run(array $categorypath, int $courseid, string $identity, string $idnumber,
            string $fullname, string $shortname, string $templatehash, bool $dryrun,
            string $expectedhash, bool $allowupdate): array {
        global $CFG, $DB, $USER;

        external\access::require_admin();
        site_policy::require_write_host($dryrun);
        if (!array_is_list($categorypath) || count($categorypath) < 1 || count($categorypath) > 8
                || $courseid < 0 || $courseid === SITEID
                || !preg_match('/^(neet-ug|jee-main|jee-advanced|wbjee):[a-z0-9-]+:class(11|12):english(?:\\+(bengali|hindi))?$/D', $identity)
                || strlen($identity) > 200
                || $idnumber !== 'bcm:course:' . substr(hash('sha256', $identity), 0, 32)
                || $fullname === '' || trim($fullname) !== $fullname || mb_strlen($fullname) > 254
                || $shortname === '' || trim($shortname) !== $shortname || mb_strlen($shortname) > 100
                || clean_param($fullname, PARAM_TEXT) !== $fullname
                || clean_param($shortname, PARAM_TEXT) !== $shortname
                || (str_starts_with($identity, 'jee-advanced:') && str_ends_with($identity, '+bengali'))
                || (str_starts_with($identity, 'wbjee:') && str_ends_with($identity, '+hindi'))
                || preg_match('/[\\x00-\\x1f\\x7f]/', $fullname . $shortname)
                || !preg_match('/^[0-9a-f]{64}$/D', $templatehash)
                || (!$dryrun && !preg_match('/^[0-9a-f]{64}$/D', $expectedhash))) {
            throw new \moodle_exception('courseshellinvalid', 'local_bosonancecoursemanager');
        }
        $categoryidentities = [];
        foreach ($categorypath as $node) {
            if (!is_array($node) || count($node) !== 3
                    || array_diff(array_keys($node), ['identity', 'idnumber', 'name'])
                    || array_diff(['identity', 'idnumber', 'name'], array_keys($node))
                    || !is_string($node['identity']) || !preg_match('/^[a-z0-9][a-z0-9:._-]{0,199}$/D', $node['identity'])
                    || isset($categoryidentities[$node['identity']])
                    || $node['idnumber'] !== 'bcm:category:' . substr(hash('sha256', $node['identity']), 0, 32)
                    || !is_string($node['name']) || $node['name'] === '' || trim($node['name']) !== $node['name']
                    || mb_strlen($node['name']) > 255 || clean_param($node['name'], PARAM_TEXT) !== $node['name']
                    || preg_match('/[\\x00-\\x1f\\x7f]/', $node['name'])) {
                throw new \moodle_exception('courseshellinvalid', 'local_bosonancecoursemanager');
            }
            $categoryidentities[$node['identity']] = true;
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablecourseshell')) {
            throw new \moodle_exception('courseshelldisabled', 'local_bosonancecoursemanager');
        }
        require_once($CFG->dirroot . '/course/lib.php');
        $factory = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager');
        $lock = $factory->get_lock('course-shell-catalog', 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        $courselock = null;
        try {
            if ($courseid) {
                $courselock = $factory->get_lock('course:' . $courseid, 10);
                if (!$courselock) {
                    throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
                }
            }
            $categoryplan = self::inspect_category_path($categorypath);
            $categoryid = $categoryplan['categoryid'];
            $course = $courseid ? $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST) : false;
            $owner = $courseid ? $DB->get_record('local_bcm_courses', ['courseid' => $courseid]) : false;
            if ($course) {
                $contextid = $DB->get_field('context', 'id', [
                    'contextlevel' => CONTEXT_COURSE, 'instanceid' => $courseid,
                ]);
                if (!$contextid) {
                    throw new \moodle_exception('courseshellconflict', 'local_bosonancecoursemanager');
                }
                $context = \context::instance_by_id($contextid);
                \core_external\external_api::validate_context($context);
                require_capability('moodle/course:update', $context);
                require_capability('moodle/course:changefullname', $context);
                require_capability('moodle/course:changeshortname', $context);
                if (!$owner || $owner->ownership !== 'created' || $owner->identity !== $identity || $owner->idnumber !== $idnumber
                        || $course->idnumber !== $idnumber || !$categoryid || (int)$course->category !== $categoryid
                        || $course->visible || $course->format !== 'topics'
                        || $DB->record_exists_sql('SELECT 1 FROM {user_enrolments} ue
                            JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?', [$courseid])
                        || $DB->record_exists_sql('SELECT 1 FROM {quiz_attempts} qa
                            JOIN {quiz} q ON q.id = qa.quiz WHERE q.course = ?', [$courseid])) {
                    throw new \moodle_exception('courseshellconflict', 'local_bosonancecoursemanager');
                }
            }
            foreach (['idnumber' => $idnumber, 'shortname' => $shortname] as $field => $value) {
                foreach ($DB->get_records('course', [$field => $value]) as $match) {
                    if ((int)$match->id !== $courseid) {
                        throw new \moodle_exception('courseshellconflict', 'local_bosonancecoursemanager');
                    }
                }
            }
            if (!$course && $DB->record_exists('local_bcm_courses', ['idnumber' => $idnumber])) {
                throw new \moodle_exception('courseshellconflict', 'local_bosonancecoursemanager');
            }
            $action = !$course ? 'create' :
                (($course->fullname !== $fullname || $course->shortname !== $shortname) ? 'update' : 'keep');
            $hash = hash('sha256', json_encode([
                $CFG->wwwroot, (int)$USER->id, $categorypath, $categoryplan, $course, $owner,
                $categoryid, $courseid, $identity, $idnumber, $fullname, $shortname, $templatehash,
            ], JSON_THROW_ON_ERROR));
            $result = [
                'dryrun' => $dryrun, 'planhash' => $hash, 'courseid' => $courseid, 'action' => $action,
                'categoryid' => $categoryid, 'categories' => $categoryplan['categories'],
                'identity' => $identity, 'idnumber' => $idnumber,
                'templatehash' => $templatehash, 'fullname' => $fullname, 'shortname' => $shortname,
                'currentfullname' => $course ? $course->fullname : '',
                'currentshortname' => $course ? $course->shortname : '',
            ];
            if ($dryrun) {
                return $result;
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if ($action === 'update' && !$allowupdate) {
                throw new \moodle_exception('courseshellupdateapproval', 'local_bosonancecoursemanager');
            }
            if ($action !== 'keep') {
                $transaction = $DB->start_delegated_transaction();
                if ($action === 'create') {
                    $categories = self::create_missing_categories($categorypath, $categoryplan['categories']);
                    $categoryid = $categories['categoryid'];
                    $categorycontext = self::category_context($categoryid);
                    require_capability('moodle/course:create', $categorycontext);
                    $created = create_course((object)[
                        'category' => $categoryid, 'fullname' => $fullname, 'shortname' => $shortname,
                        'idnumber' => $idnumber, 'visible' => 0, 'format' => 'topics',
                    ]);
                    $courseid = (int)$created->id;
                    $DB->insert_record('local_bcm_courses', (object)[
                        'courseid' => $courseid, 'identity' => $identity, 'idnumber' => $idnumber,
                    ]);
                    $result['categories'] = $categories['categories'];
                } else {
                    update_course((object)['id' => $courseid, 'fullname' => $fullname, 'shortname' => $shortname]);
                }
                $transaction->allow_commit();
            }
            $result['categoryid'] = $categoryid;
            $result['courseid'] = $courseid;
            return $result;
        } finally {
            if ($courselock) {
                $courselock->release();
            }
            $lock->release();
        }
    }

    private static function inspect_category_path(array $categorypath): array {
        global $DB;

        $parentid = (int)\core_course_category::top()->id;
        $parentidentity = '';
        $unresolvedparent = false;
        $categories = [];
        foreach ($categorypath as $node) {
            $matches = $DB->get_records('course_categories', ['idnumber' => $node['idnumber']]);
            if (count($matches) > 1) {
                throw new \moodle_exception('courseshellconflict', 'local_bosonancecoursemanager');
            }
            if ($matches) {
                $category = reset($matches);
                if ($unresolvedparent || (int)$category->parent !== $parentid || $category->name !== $node['name']) {
                    throw new \moodle_exception('courseshellconflict', 'local_bosonancecoursemanager');
                }
                self::category_context((int)$category->id);
                $categories[] = [
                    'identity' => $node['identity'], 'idnumber' => $node['idnumber'], 'name' => $node['name'],
                    'parentidentity' => $parentidentity, 'parentid' => $parentid,
                    'categoryid' => (int)$category->id, 'action' => 'keep',
                ];
                $parentid = (int)$category->id;
            } else {
                if (!$unresolvedparent && self::has_sibling_name($parentid, $node['name'])) {
                    throw new \moodle_exception('courseshellconflict', 'local_bosonancecoursemanager');
                }
                $categories[] = [
                    'identity' => $node['identity'], 'idnumber' => $node['idnumber'], 'name' => $node['name'],
                    'parentidentity' => $parentidentity, 'parentid' => $unresolvedparent ? 0 : $parentid,
                    'categoryid' => 0, 'action' => 'create',
                ];
                $parentid = 0;
                $unresolvedparent = true;
            }
            $parentidentity = $node['identity'];
        }
        return [
            'categories' => $categories,
            'categoryid' => $unresolvedparent ? 0 : $parentid,
        ];
    }

    private static function create_missing_categories(array $categorypath, array $categoryplan): array {
        global $DB;

        $parentid = (int)\core_course_category::top()->id;
        $parentidentity = '';
        $categories = [];
        foreach ($categorypath as $index => $node) {
            $planned = $categoryplan[$index];
            if ($planned['action'] === 'keep') {
                $category = $DB->get_record('course_categories', [
                    'id' => $planned['categoryid'], 'idnumber' => $node['idnumber'],
                ], '*', MUST_EXIST);
                if ((int)$category->parent !== $parentid || $category->name !== $node['name']) {
                    throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
                }
                $categoryid = (int)$category->id;
            } else {
                if ($DB->record_exists('course_categories', ['idnumber' => $node['idnumber']])
                        || self::has_sibling_name($parentid, $node['name'])) {
                    throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
                }
                $parentcontext = self::category_context($parentid);
                require_capability('moodle/category:manage', $parentcontext);
                $category = \core_course_category::create((object)[
                    'name' => $node['name'], 'idnumber' => $node['idnumber'],
                    'parent' => $parentid, 'visible' => 1,
                ]);
                $categoryid = (int)$category->id;
            }
            $categories[] = [
                'identity' => $node['identity'], 'idnumber' => $node['idnumber'], 'name' => $node['name'],
                'parentidentity' => $parentidentity, 'parentid' => $parentid,
                'categoryid' => $categoryid, 'action' => $planned['action'],
            ];
            $parentid = $categoryid;
            $parentidentity = $node['identity'];
        }
        return ['categories' => $categories, 'categoryid' => $parentid];
    }

    private static function has_sibling_name(int $parentid, string $name): bool {
        global $DB;

        foreach ($DB->get_records('course_categories', ['parent' => $parentid]) as $category) {
            if (mb_strtolower($category->name) === mb_strtolower($name)) {
                return true;
            }
        }
        return false;
    }

    private static function category_context(int $categoryid): \context {
        global $DB;

        if ($categoryid === 0) {
            $context = \context_system::instance();
            \core_external\external_api::validate_context($context);
            return $context;
        }
        $contextid = $DB->get_field('context', 'id', [
            'contextlevel' => CONTEXT_COURSECAT, 'instanceid' => $categoryid,
        ]);
        if (!$contextid) {
            throw new \moodle_exception('courseshellconflict', 'local_bosonancecoursemanager');
        }
        $context = \context::instance_by_id($contextid, MUST_EXIST);
        \core_external\external_api::validate_context($context);
        return $context;
    }
}
