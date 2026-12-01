<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class managed_delete {
    public static function run(int $courseid, string $courseidnumber, string $targettype, int $targetid,
            string $targetname, string $targetidnumber, string $targetmodule, bool $dryrun,
            string $expectedhash, bool $confirmdelete, bool $allowpopulated): array {
        global $CFG, $DB, $USER;

        require_once($CFG->dirroot . '/course/lib.php');
        if ($courseid <= SITEID || !in_array($targettype, ['course', 'section', 'module'], true)
                || !preg_match('/^[0-9a-f]{64}$/D', $expectedhash) && !$dryrun
                || ($targettype === 'course' && ($targetid !== 0 || $targetidnumber !== '' || $targetmodule !== ''))
                || ($targettype === 'section' && ($targetid <= 0 || $targetidnumber !== '' || $targetmodule !== ''))
                || ($targettype === 'module' && ($targetid <= 0 || !preg_match('/^[a-z][a-z0-9_]*$/D', $targetmodule)))
                || trim($targetname) !== $targetname || mb_strlen($targetname) > 255) {
            throw new \moodle_exception('manageddeleteinvalid', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablemanageddeletes')) {
            throw new \moodle_exception('manageddeletedisabled', 'local_bosonancecoursemanager');
        }
        external\access::require_admin();
        site_policy::require_write_host($dryrun);

        $factory = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager');
        $lock = $factory->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        try {
            $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
            $owner = $DB->get_record('local_bcm_courses', ['courseid' => $courseid]);
            $adoption = $DB->get_record('local_bcm_adoptions', ['courseid' => $courseid]) ?: null;
            if ($course->idnumber !== $courseidnumber || !$owner
                    || !course_adoption::matches($course, $owner)
                    || $course->id == SITEID) {
                self::conflict();
            }
            if ($targettype !== 'course' && $DB->record_exists('local_bcm_modules', ['courseid' => $courseid])) {
                throw new \moodle_exception('moduleadoptiondeleteblocked', 'local_bosonancecoursemanager');
            }
            $context = \context_course::instance($courseid, MUST_EXIST);
            \core_external\external_api::validate_context($context);
            require_capability('moodle/course:manageactivities', $context);

            $state = self::inspect($course, $owner, $adoption, $targettype, $targetid,
                $targetname, $targetidnumber, $targetmodule);
            $hash = hash('sha256', json_encode(
                [$CFG->wwwroot, (int)$USER->id, $course, $owner, $adoption, $state['fingerprint'],
                    $allowpopulated],
                JSON_THROW_ON_ERROR));
            $result = self::result(true, $hash, $course, $targettype, $state);
            if ($dryrun) {
                return $result;
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if (!$confirmdelete) {
                throw new \moodle_exception('manageddeleteapproval', 'local_bosonancecoursemanager');
            }
            if ($state['requiresacknowledgement'] && !$allowpopulated) {
                throw new \moodle_exception('manageddeletepopulated', 'local_bosonancecoursemanager');
            }

            if ($targettype === 'course') {
                require_capability('moodle/course:delete', $context);
                if (!can_delete_course($courseid)) {
                    self::conflict();
                }
                $transaction = $DB->start_delegated_transaction();
                $DB->delete_records('local_bcm_modules', ['courseid' => $courseid]);
                $DB->delete_records('local_bcm_subjects', ['courseid' => $courseid]);
                $DB->delete_records('local_bcm_adoptions', ['courseid' => $courseid]);
                $DB->delete_records('local_bcm_courses', ['courseid' => $courseid]);
                if (!delete_course($course, false, false) || $DB->record_exists('course', ['id' => $courseid])) {
                    self::conflict();
                }
                fix_course_sortorder();
                $transaction->allow_commit();
            } else if ($targettype === 'section') {
                if (!course_delete_section($course, $state['section'], true, false)
                        || $DB->record_exists('course_sections', ['id' => $targetid, 'course' => $courseid])) {
                    self::conflict();
                }
            } else {
                $actions = new \core_courseformat\local\cmactions($course);
                $actions->delete($targetid);
                if ($DB->record_exists('course_modules', ['id' => $targetid, 'course' => $courseid])) {
                    self::conflict();
                }
            }
            $result['dryrun'] = false;
            return $result;
        } finally {
            $lock->release();
        }
    }

    private static function inspect(\stdClass $course, \stdClass $owner, ?\stdClass $adoption,
            string $targettype, int $targetid, string $targetname, string $targetidnumber,
            string $targetmodule): array {
        global $DB;

        $section = null;
        $module = null;
        $attemptcount = self::attempt_count($course->id);
        $modulecount = $DB->count_records('course_modules', ['course' => $course->id]);
        $sectioncount = $DB->count_records('course_sections', ['course' => $course->id]);
        $fingerprint = [
            'courseid' => (int)$course->id,
            'modules' => self::course_modules($course->id),
            'sections' => self::course_sections($course->id),
            'modulemappings' => array_values($DB->get_records('local_bcm_modules', ['courseid' => $course->id], 'id')),
            'enrolmentcount' => self::enrolment_count($course->id),
            'attemptcount' => $attemptcount,
        ];
        $requiresacknowledgement = $modulecount > 0 || $fingerprint['enrolmentcount'] > 0 || $attemptcount > 0;

        if ($targettype === 'course') {
            if ($targetid !== 0 || $targetname !== $course->fullname || $targetidnumber !== '' || $targetmodule !== '') {
                self::conflict();
            }
        } else if ($targettype === 'section') {
            $section = $DB->get_record('course_sections', ['id' => $targetid, 'course' => $course->id], '*', MUST_EXIST);
            if ((int)$section->section === 0 || $section->component !== null
                    || (string)$section->name !== $targetname || $targetidnumber !== '' || $targetmodule !== '') {
                self::conflict();
            }
            $sectionids = self::descendant_sections($course->id, $targetid);
            $modulecount = 0;
            $attemptcount = 0;
            foreach ($sectionids as $sectionid) {
                $modulecount += $DB->count_records('course_modules', [
                    'course' => $course->id, 'section' => $sectionid,
                ]);
                $attemptcount += self::attempt_count($course->id, $sectionid);
            }
            $requiresacknowledgement = $modulecount > 0 || $attemptcount > 0;
            $fingerprint['targetsection'] = $section;
            $fingerprint['targetsections'] = array_map(
                static fn(int $id): array => [$id, self::section_modules($course->id, $id)],
                $sectionids);
        } else {
            $cm = $DB->get_record('course_modules', ['id' => $targetid, 'course' => $course->id], '*', MUST_EXIST);
            $modname = $DB->get_field('modules', 'name', ['id' => $cm->module], MUST_EXIST);
            if (!is_string($modname) || !preg_match('/^[a-z][a-z0-9_]*$/D', $modname)
                    || $modname !== $targetmodule || (string)$cm->idnumber !== $targetidnumber
                    || (int)$cm->deletioninprogress) {
                self::conflict();
            }
            $module = get_coursemodule_from_id($modname, $targetid, $course->id, false, MUST_EXIST);
            if ((string)$module->name !== $targetname) {
                self::conflict();
            }
            $attemptcount = self::attempt_count($course->id, null, $targetid);
            $requiresacknowledgement = $attemptcount > 0;
            $modulecount = 1;
            $fingerprint['targetmodule'] = $module;
            $fingerprint['targetquizattempts'] = $attemptcount;
            if ($modname === 'subsection') {
                $childsection = $DB->get_record('course_sections', [
                    'course' => $course->id, 'component' => 'mod_subsection',
                    'itemid' => $cm->instance,
                ]);
                if ($childsection) {
                    $sectionids = self::descendant_sections($course->id, (int)$childsection->id);
                    $fingerprint['targetsection'] = $childsection;
                    $fingerprint['targetsections'] = array_map(
                        static fn(int $id): array => [$id, self::section_modules($course->id, $id)],
                        $sectionids);
                    foreach ($sectionids as $sectionid) {
                        $childmodulecount = $DB->count_records('course_modules', [
                            'course' => $course->id, 'section' => $sectionid,
                        ]);
                        $modulecount += $childmodulecount;
                        $attemptcount += self::attempt_count($course->id, $sectionid);
                    }
                    $requiresacknowledgement = $modulecount > 1 || $attemptcount > 0;
                }
            }
        }

        return [
            'targetid' => $targettype === 'course' ? $course->id : $targetid,
            'targetname' => $targetname,
            'targetidnumber' => $targettype === 'course' ? $course->idnumber : $targetidnumber,
            'targetmodule' => $targetmodule,
            'modulecount' => $modulecount,
            'sectioncount' => $sectioncount,
            'enrolmentcount' => $fingerprint['enrolmentcount'],
            'attemptcount' => $attemptcount,
            'requiresacknowledgement' => $requiresacknowledgement,
            'fingerprint' => $fingerprint,
            'section' => $section,
            'module' => $module,
        ];
    }

    private static function course_modules(int $courseid): array {
        global $DB;

        $result = [];
        foreach ($DB->get_records('course_modules', ['course' => $courseid], 'id ASC') as $cm) {
            $result[] = [(int)$cm->id, (int)$cm->section, (int)$cm->module, $cm->idnumber,
                $cm->visible, $cm->deletioninprogress];
        }
        return $result;
    }

    private static function course_sections(int $courseid): array {
        global $DB;

        $result = [];
        foreach ($DB->get_records('course_sections', ['course' => $courseid], 'section ASC') as $section) {
            $result[] = [(int)$section->id, (int)$section->section, $section->name,
                $section->component, $section->itemid, $section->visible, $section->sequence];
        }
        return $result;
    }

    private static function section_modules(int $courseid, int $sectionid): array {
        global $DB;

        $result = [];
        foreach ($DB->get_records('course_modules', [
                'course' => $courseid, 'section' => $sectionid,
        ], 'id ASC') as $cm) {
            $result[] = [(int)$cm->id, (int)$cm->module, $cm->idnumber, $cm->visible,
                $cm->deletioninprogress];
        }
        return $result;
    }

    private static function descendant_sections(int $courseid, int $rootsectionid): array {
        global $DB;

        $sectionids = [$rootsectionid];
        for ($index = 0; $index < count($sectionids); $index++) {
            $sectionid = $sectionids[$index];
            $subsections = $DB->get_records_sql(
                'SELECT cm.instance
                   FROM {course_modules} cm
                   JOIN {modules} m ON m.id = cm.module
                  WHERE cm.course = ? AND cm.section = ? AND m.name = ?',
                [$courseid, $sectionid, 'subsection']);
            foreach ($subsections as $subsection) {
                $childsectionid = $DB->get_field('course_sections', 'id', [
                    'course' => $courseid, 'component' => 'mod_subsection',
                    'itemid' => $subsection->instance,
                ]);
                if ($childsectionid && !in_array((int)$childsectionid, $sectionids, true)) {
                    $sectionids[] = (int)$childsectionid;
                }
            }
        }
        return $sectionids;
    }

    private static function enrolment_count(int $courseid): int {
        global $DB;

        return (int)$DB->count_records_sql('SELECT COUNT(ue.id)
            FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
            WHERE e.courseid = ?', [$courseid]);
    }

    private static function attempt_count(int $courseid, ?int $sectionid = null, ?int $cmid = null): int {
        global $DB;

        $where = 'q.course = ?';
        $params = [$courseid];
        if ($sectionid !== null) {
            $where .= ' AND cm.section = ?';
            $params[] = $sectionid;
        }
        if ($cmid !== null) {
            $where .= ' AND cm.id = ?';
            $params[] = $cmid;
        }
        return (int)$DB->count_records_sql('SELECT COUNT(qa.id)
            FROM {quiz_attempts} qa
            JOIN {quiz} q ON q.id = qa.quiz
            JOIN {course_modules} cm ON cm.instance = q.id
            JOIN {modules} m ON m.id = cm.module AND m.name = ?
            WHERE ' . $where, array_merge(['quiz'], $params));
    }

    private static function result(bool $dryrun, string $hash, \stdClass $course,
            string $targettype, array $state): array {
        return [
            'dryrun' => $dryrun,
            'planhash' => $hash,
            'courseid' => (int)$course->id,
            'courseidnumber' => $course->idnumber,
            'targettype' => $targettype,
            'targetid' => (int)$state['targetid'],
            'targetname' => $state['targetname'],
            'targetidnumber' => $state['targetidnumber'],
            'targetmodule' => $state['targetmodule'],
            'modulecount' => (int)$state['modulecount'],
            'sectioncount' => (int)$state['sectioncount'],
            'enrolmentcount' => (int)$state['enrolmentcount'],
            'attemptcount' => (int)$state['attemptcount'],
            'requiresacknowledgement' => (bool)$state['requiresacknowledgement'],
            'action' => 'delete',
        ];
    }

    private static function conflict(): never {
        throw new \moodle_exception('manageddeleteconflict', 'local_bosonancecoursemanager');
    }
}
