<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class course_adoption {
    public static function run(int $courseid, string $identity, string $nativeidnumber, string $fullname,
            string $templatehash, array $categorypath, bool $dryrun, string $expectedhash, bool $approve): array {
        global $CFG, $DB, $USER;

        external\access::require_admin();
        site_policy::require_write_host($dryrun);
        if ($courseid <= SITEID || !preg_match('/^(neet-ug|jee-main|jee-advanced|wbjee):[a-z0-9-]+:class(11|12):'
                . 'english(?:\\+(bengali|hindi))?$/D', $identity)
                || strlen($identity) > 200
                || (str_starts_with($identity, 'jee-advanced:') && str_ends_with($identity, '+bengali'))
                || (str_starts_with($identity, 'wbjee:') && str_ends_with($identity, '+hindi'))
                || mb_strlen($nativeidnumber) > 255 || $nativeidnumber === shared_quiz::COURSE_IDNUMBER
                || $fullname === '' || trim($fullname) !== $fullname || mb_strlen($fullname) > 254
                || clean_param($fullname, PARAM_TEXT) !== $fullname
                || !preg_match('/^[0-9a-f]{64}$/D', $templatehash)
                || !array_is_list($categorypath) || count($categorypath) < 1 || count($categorypath) > 8
                || (!$dryrun && !preg_match('/^[0-9a-f]{64}$/D', $expectedhash))) {
            throw new \moodle_exception('courseadoptioninvalid', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablecourseadoption')) {
            throw new \moodle_exception('courseadoptiondisabled', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !$approve) {
            throw new \moodle_exception('courseadoptionapproval', 'local_bosonancecoursemanager');
        }
        $factory = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager');
        $cataloglock = $factory->get_lock('course-shell-catalog', 10);
        if (!$cataloglock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        $courselock = null;
        try {
            $courselock = $factory->get_lock('course:' . $courseid, 10);
            if (!$courselock) {
                throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
            }
            $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
            $context = \context_course::instance($courseid, MUST_EXIST);
            \core_external\external_api::validate_context($context);
            require_capability('moodle/course:update', $context);
            $categories = [];
            $parentid = 0;
            foreach ($categorypath as $node) {
                if (!is_array($node) || count($node) !== 2 || !isset($node['categoryid'], $node['name'])
                        || !is_int($node['categoryid']) || $node['categoryid'] <= 0
                        || !is_string($node['name']) || $node['name'] === '') {
                    throw new \moodle_exception('courseadoptioninvalid', 'local_bosonancecoursemanager');
                }
                $category = $DB->get_record('course_categories', ['id' => $node['categoryid']], '*', MUST_EXIST);
                if ((int)$category->parent !== $parentid || $category->name !== $node['name']) {
                    throw new \moodle_exception('courseadoptionconflict', 'local_bosonancecoursemanager');
                }
                \core_external\external_api::validate_context(\context_coursecat::instance($category->id, MUST_EXIST));
                $categories[] = $category;
                $parentid = (int)$category->id;
            }
            $leaf = end($categories);
            $owner = $DB->get_record('local_bcm_courses', ['courseid' => $courseid]);
            $adoption = $DB->get_record('local_bcm_adoptions', ['courseid' => $courseid]);
            $idnumber = 'bcm:course:' . substr(hash('sha256', $identity), 0, 32);
            $other = $DB->get_record('local_bcm_courses', ['idnumber' => $idnumber]);
            if ((int)$course->category !== $parentid || $course->idnumber !== $nativeidnumber
                    || $course->visible || $course->format !== 'topics'
                    || ($other && (int)$other->courseid !== $courseid)
                    || (!$owner && $DB->record_exists('local_bcm_subjects', ['courseid' => $courseid]))
                    || ($owner && (!$adoption || $owner->ownership !== 'adopted'
                        || $owner->identity !== $identity || $owner->idnumber !== $idnumber))
                    || ($adoption && (!$owner || $adoption->nativeidnumber !== $nativeidnumber
                        || (int)$adoption->categoryid !== $parentid || $adoption->categorypath !== $leaf->path))
                    || $DB->record_exists_sql('SELECT 1 FROM {user_enrolments} ue
                        JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?', [$courseid])
                    || $DB->record_exists_sql('SELECT 1 FROM {quiz_attempts} qa
                        JOIN {quiz} q ON q.id = qa.quiz WHERE q.course = ?', [$courseid])) {
                throw new \moodle_exception('courseadoptionconflict', 'local_bosonancecoursemanager');
            }
            $modulecount = $DB->count_records('course_modules', ['course' => $courseid]);
            $sectioncount = $DB->count_records('course_sections', ['course' => $courseid]);
            $action = $owner ? 'keep' : 'adopt';
            $hash = hash('sha256', json_encode([$CFG->wwwroot, (int)$USER->id, $course, $categories,
                $owner, $adoption, $identity, $nativeidnumber, $fullname, $templatehash, $modulecount,
                $sectioncount], JSON_THROW_ON_ERROR));
            $result = ['dryrun' => $dryrun, 'planhash' => $hash, 'action' => $action, 'courseid' => $courseid,
                'identity' => $identity, 'nativeidnumber' => $nativeidnumber, 'fullname' => $course->fullname,
                'shortname' => $course->shortname, 'proposedfullname' => $fullname, 'templatehash' => $templatehash,
                'categorypath' => $categorypath, 'modulecount' => $modulecount, 'sectioncount' => $sectioncount];
            if ($dryrun) {
                return $result;
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if ($action === 'adopt') {
                $transaction = $DB->start_delegated_transaction();
                $ownerid = $DB->insert_record('local_bcm_courses', (object)[
                    'courseid' => $courseid, 'identity' => $identity, 'idnumber' => $idnumber, 'ownership' => 'adopted',
                ]);
                $DB->insert_record('local_bcm_adoptions', (object)[
                    'courseid' => $courseid, 'nativeidnumber' => $nativeidnumber,
                    'categoryid' => $parentid, 'categorypath' => $leaf->path,
                ]);
                event\course_adopted::create(['context' => $context, 'objectid' => $ownerid])->trigger();
                $transaction->allow_commit();
            }
            return $result;
        } finally {
            if ($courselock) {
                $courselock->release();
            }
            $cataloglock->release();
        }
    }

    public static function matches(\stdClass $course, \stdClass $owner): bool {
        global $DB;

        $adoption = $DB->get_record('local_bcm_adoptions', ['courseid' => $course->id]);
        if ($owner->ownership === 'created') {
            return !$adoption && $course->idnumber === $owner->idnumber;
        }
        if ($owner->ownership !== 'adopted' || !$adoption) {
            return false;
        }
        $category = $DB->get_record('course_categories', ['id' => $adoption->categoryid]);
        return $category && (int)$course->category === (int)$adoption->categoryid
            && $course->idnumber === $adoption->nativeidnumber && $category->path === $adoption->categorypath;
    }
}
