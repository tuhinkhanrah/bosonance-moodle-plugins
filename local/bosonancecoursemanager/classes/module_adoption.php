<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class module_adoption {
    public static function run(int $courseid, string $courseidentity, string $templatehash, string $identity,
            int $cmid, string $modname, string $parentidentity, string $snapshotsha256, bool $dryrun, string $expectedhash,
            bool $approve): array {
        global $CFG, $DB, $USER;

        primary_chapter::guard_course($courseid, $dryrun);
        $patterns = [
            'subsection' => '/^bcm:chapter:[0-9a-f]{32}$/D',
            'resource' => '/^bcm:tutorial:[0-9a-f]{32}$/D',
            'label' => '/^bcm:label:[0-9a-f]{32}$/D',
            'quiz' => '/^bcm:(?:quiz-pattern|exemplar-quiz|assessment):[0-9a-f]{32}$/D',
        ];
        if ($cmid <= 0 || !isset($patterns[$modname]) || !preg_match($patterns[$modname], $identity)
                || ($modname === 'subsection'
                    && !in_array($parentidentity, ['physics', 'chemistry', 'biology', 'mathematics'], true))
                || ($modname !== 'subsection'
                    && !preg_match('/^(?:bcm:chapter:[0-9a-f]{32}|assessment:(?:full-length-mock-tests|'
                        . 'previous-year-papers))$/D', $parentidentity))
                || (str_starts_with($parentidentity, 'assessment:')
                    && ($modname !== 'quiz' || !str_starts_with($identity, 'bcm:assessment:')))
                || (str_starts_with($parentidentity, 'bcm:chapter:')
                    && str_starts_with($identity, 'bcm:assessment:'))
                || !preg_match('/^[0-9a-f]{64}$/D', $templatehash)
                || !preg_match('/^[0-9a-f]{64}$/D', $snapshotsha256)
                || (!$dryrun && !preg_match('/^[0-9a-f]{64}$/D', $expectedhash))) {
            throw new \moodle_exception('primarychapterinvalid', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablemoduleadoption')) {
            throw new \moodle_exception('moduleadoptiondisabled', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !$approve) {
            throw new \moodle_exception('subjectadoptionapproval', 'local_bosonancecoursemanager');
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        try {
            $course = primary_chapter::guard_course($courseid, $dryrun);
            $owner = $DB->get_record('local_bcm_courses', ['courseid' => $courseid], '*', MUST_EXIST);
            if ($owner->identity !== $courseidentity) {
                self::conflict();
            }
            $cm = get_coursemodule_from_id($modname, $cmid, $courseid, false, MUST_EXIST);
            $cmrecord = $DB->get_record('course_modules', ['id' => $cmid, 'course' => $courseid], '*', MUST_EXIST);
            if ($cm->visible || $cm->deletioninprogress
                    || (str_starts_with((string)$cmrecord->idnumber, 'bcm:') && $cmrecord->idnumber !== $identity)) {
                self::conflict();
            }
            if ($modname === 'subsection' || str_starts_with($parentidentity, 'assessment:')) {
                $parent = $DB->get_record('local_bcm_subjects', [
                    'courseid' => $courseid, 'subjectkey' => $parentidentity,
                ], '*', MUST_EXIST);
                $section = $DB->get_record('course_sections', ['id' => $parent->sectionid, 'course' => $courseid],
                    '*', MUST_EXIST);
                if ($section->component !== null || !$section->section || $section->visible) {
                    self::conflict();
                }
            } else {
                $matches = module_identity::find($courseid, $parentidentity);
                if (count($matches) !== 1) {
                    self::conflict();
                }
                $chapter = reset($matches);
                $chaptercm = get_coursemodule_from_id('subsection', $chapter->id, $courseid, false, MUST_EXIST);
                if ($chaptercm->visible || $chaptercm->deletioninprogress) {
                    self::conflict();
                }
                $sections = $DB->get_records('course_sections', [
                    'course' => $courseid, 'component' => 'mod_subsection', 'itemid' => $chaptercm->instance,
                ]);
                if (count($sections) !== 1) {
                    self::conflict();
                }
                $section = reset($sections);
                if (!$section->section || $section->visible) {
                    self::conflict();
                }
            }
            if ((int)$cm->section !== (int)$section->id) {
                self::conflict();
            }
            $matches = module_identity::find($courseid, $identity);
            $mapping = $DB->get_record('local_bcm_modules', ['courseid' => $courseid, 'cmid' => $cmid]);
            if (($matches && (count($matches) !== 1 || !isset($matches[$cmid])))
                    || ($mapping && $mapping->identity !== $identity)) {
                self::conflict();
            }
            $action = $matches ? 'keep' : 'adopt';
            $snapshot = external\inspect_managed::execute($courseid);
            if (!hash_equals($snapshotsha256, $snapshot['snapshotsha256'])) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            $maps = $DB->get_records('local_bcm_modules', ['courseid' => $courseid], 'id');
            $hash = hash('sha256', json_encode([$CFG->wwwroot, (int)$USER->id, $course, $owner,
                $templatehash, $identity, $cm, $cmrecord, $parentidentity, $section, $snapshot['snapshotsha256'], $maps],
                JSON_THROW_ON_ERROR));
            $result = ['dryrun' => $dryrun, 'planhash' => $hash, 'action' => $action, 'courseid' => $courseid,
                'identity' => $identity, 'cmid' => $cmid, 'modname' => $modname,
                'parentidentity' => $parentidentity, 'nativeidnumber' => (string)$cmrecord->idnumber,
                'sectionid' => (int)$section->id, 'templatehash' => $templatehash];
            if ($dryrun) {
                return $result;
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if ($action === 'adopt') {
                $transaction = $DB->start_delegated_transaction();
                $id = $DB->insert_record('local_bcm_modules', (object)[
                    'courseid' => $courseid, 'cmid' => $cmid, 'identity' => $identity,
                    'nativeidnumber' => (string)$cmrecord->idnumber, 'nativeisnull' => (int)($cmrecord->idnumber === null),
                    'modname' => $modname, 'sectionid' => $section->id,
                ]);
                event\module_adopted::create([
                    'context' => \context_course::instance($courseid), 'objectid' => $id,
                ])->trigger();
                $transaction->allow_commit();
            }
            return $result;
        } finally {
            $lock->release();
        }
    }

    private static function conflict(): never {
        throw new \moodle_exception('primarychapterconflict', 'local_bosonancecoursemanager');
    }
}
