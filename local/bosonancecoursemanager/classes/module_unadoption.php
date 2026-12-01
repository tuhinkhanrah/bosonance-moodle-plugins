<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class module_unadoption {
    public static function run(int $courseid, string $courseidentity, string $courseidnumber, string $identity,
            int $cmid, string $nativeidnumber, bool $dryrun, string $expectedhash, bool $approve): array {
        global $CFG, $DB, $USER;

        primary_chapter::guard_course($courseid, $dryrun);
        if ($cmid <= 0 || !preg_match('/^bcm:(?:chapter|tutorial|label|quiz-pattern|exemplar-quiz|assessment):'
                . '[0-9a-f]{32}$/D', $identity)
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
            $mapping = $DB->get_record('local_bcm_modules', ['courseid' => $courseid, 'identity' => $identity]);
            if ($owner->identity !== $courseidentity || $course->idnumber !== $courseidnumber
                    || !$mapping || (int)$mapping->cmid !== $cmid || $mapping->nativeidnumber !== $nativeidnumber) {
                throw new \moodle_exception('primarychapterconflict', 'local_bosonancecoursemanager');
            }
            $cm = $DB->get_record('course_modules', ['id' => $cmid, 'course' => $courseid]) ?: null;
            $maps = $DB->get_records('local_bcm_modules', ['courseid' => $courseid], 'id');
            if ($mapping->modname === 'subsection') {
                $modulename = $cm ? $DB->get_field('modules', 'name', ['id' => $cm->module]) : false;
                $children = $modulename === 'subsection' ? $DB->get_records('course_sections', [
                    'course' => $courseid, 'component' => 'mod_subsection', 'itemid' => $cm->instance,
                ]) : [];
                if ((count($children) !== 1 && count($maps) > 1)
                        || (count($children) === 1 && $DB->record_exists('local_bcm_modules', [
                            'courseid' => $courseid, 'sectionid' => reset($children)->id,
                        ]))) {
                    throw new \moodle_exception('moduleunmapchildren', 'local_bosonancecoursemanager');
                }
            }
            $hash = hash('sha256', json_encode([$CFG->wwwroot, (int)$USER->id, $course, $owner,
                $mapping, $cm, $maps], JSON_THROW_ON_ERROR));
            $result = ['dryrun' => $dryrun, 'planhash' => $hash, 'courseid' => $courseid,
                'identity' => $identity, 'cmid' => $cmid, 'nativeidnumber' => $nativeidnumber];
            if ($dryrun) {
                return $result;
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            $transaction = $DB->start_delegated_transaction();
            $DB->delete_records('local_bcm_modules', ['id' => $mapping->id]);
            event\module_unmapped::create([
                'context' => \context_course::instance($courseid), 'objectid' => $mapping->id,
            ])->trigger();
            $transaction->allow_commit();
            return $result;
        } finally {
            $lock->release();
        }
    }
}
