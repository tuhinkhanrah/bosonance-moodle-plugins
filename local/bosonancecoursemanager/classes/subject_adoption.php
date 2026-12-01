<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class subject_adoption {
    public static function run(int $courseid, int $sectionid, string $identity, string $subjectkey, string $templatehash,
            bool $dryrun, string $expectedhash, bool $approve, bool $allowpopulated = false): array {
        global $CFG, $DB, $USER;

        $course = primary_chapter::guard_course($courseid, $dryrun);
        $sectionnames = ['physics' => 'Physics', 'chemistry' => 'Chemistry', 'biology' => 'Biology',
            'mathematics' => 'Mathematics', 'assessment:full-length-mock-tests' => 'Full Length Mock Tests',
            'assessment:previous-year-papers' => 'Previous Year Papers'];
        if ($sectionid <= 0 || !isset($sectionnames[$subjectkey])
                || !preg_match('/^[0-9a-f]{64}$/D', $templatehash)
                || (!$dryrun && !preg_match('/^[0-9a-f]{64}$/D', $expectedhash))) {
            throw new \moodle_exception('subjectadoptioninvalid', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablesubjectadoption')) {
            throw new \moodle_exception('subjectadoptiondisabled', 'local_bosonancecoursemanager');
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
            if ($owner->identity !== $identity) {
                throw new \moodle_exception('subjectadoptionconflict', 'local_bosonancecoursemanager');
            }
            $parts = explode(':', $owner->identity);
            if (str_starts_with($subjectkey, 'assessment:')) {
                if (($parts[2] ?? '') !== 'class12') {
                    throw new \moodle_exception('subjectadoptionconflict', 'local_bosonancecoursemanager');
                }
            } else {
                $prefix = implode(':', array_slice($parts, 0, 3));
                primary_chapter::chapter_identity($owner->identity, $prefix . ':' . $subjectkey . ':mapping');
            }
            $section = $DB->get_record('course_sections', ['id' => $sectionid], '*', MUST_EXIST);
            $mapping = $DB->get_record('local_bcm_subjects', ['courseid' => $courseid, 'subjectkey' => $subjectkey]);
            $other = $DB->get_records('local_bcm_subjects', ['courseid' => $courseid, 'sectionid' => $sectionid]);
            if ((int)$section->course !== $courseid || !(int)$section->section || $section->component !== null
                    || $section->visible || $section->name !== $sectionnames[$subjectkey]
                    || ($mapping && (int)$mapping->sectionid !== $sectionid)
                    || count($other) > ($mapping ? 1 : 0)
                    || ($other && (!$mapping || !isset($other[$mapping->id])))) {
                throw new \moodle_exception('subjectadoptionconflict', 'local_bosonancecoursemanager');
            }
            $modulecount = $DB->count_records('course_modules', ['course' => $courseid, 'section' => $sectionid]);
            if (!$mapping && !$allowpopulated && ($modulecount || $section->sequence !== '')) {
                throw new \moodle_exception('subjectadoptionconflict', 'local_bosonancecoursemanager');
            }
            $snapshot = $allowpopulated ? external\inspect_managed::execute($courseid)['snapshotsha256'] : '';
            $hash = hash('sha256', json_encode([$CFG->wwwroot, (int)$USER->id, $course, $owner,
                $section, $mapping, $subjectkey, $templatehash, $modulecount, $allowpopulated, $snapshot],
                JSON_THROW_ON_ERROR));
            $action = $mapping ? 'keep' : 'adopt';
            $result = ['dryrun' => $dryrun, 'planhash' => $hash, 'action' => $action, 'courseid' => $courseid,
                'sectionid' => $sectionid, 'identity' => $identity, 'subjectkey' => $subjectkey, 'name' => $section->name,
                'templatehash' => $templatehash, 'modulecount' => $modulecount];
            if ($dryrun) {
                return $result;
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if ($action === 'adopt') {
                $transaction = $DB->start_delegated_transaction();
                $mappingid = $DB->insert_record('local_bcm_subjects', (object)[
                    'courseid' => $courseid, 'sectionid' => $sectionid, 'subjectkey' => $subjectkey,
                ]);
                event\subject_adopted::create([
                    'context' => \context_course::instance($courseid), 'objectid' => $mappingid,
                ])->trigger();
                $transaction->allow_commit();
            }
            return $result;
        } finally {
            $lock->release();
        }
    }
}
