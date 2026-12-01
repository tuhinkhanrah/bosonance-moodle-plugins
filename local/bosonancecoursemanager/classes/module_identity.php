<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class module_identity {
    public static function find(int $courseid, string $identity): array {
        global $DB;

        $native = $DB->get_records('course_modules', ['course' => $courseid, 'idnumber' => $identity]);
        $mapping = $DB->get_record('local_bcm_modules', ['courseid' => $courseid, 'identity' => $identity]);
        foreach ($native as $record) {
            $other = $DB->get_record('local_bcm_modules', ['courseid' => $courseid, 'cmid' => $record->id]);
            if ($other && $other->identity !== $identity) {
                throw new \moodle_exception('primarychapterconflict', 'local_bosonancecoursemanager');
            }
        }
        if (!$mapping) {
            return $native;
        }
        $cm = $DB->get_record('course_modules', ['id' => $mapping->cmid, 'course' => $courseid]);
        if (!$cm || (string)$cm->idnumber !== $mapping->nativeidnumber
                || (int)($cm->idnumber === null) !== (int)$mapping->nativeisnull
                || (int)$cm->section !== (int)$mapping->sectionid
                || $DB->get_field('modules', 'name', ['id' => $cm->module], MUST_EXIST) !== $mapping->modname
                || $cm->deletioninprogress || ($native && (count($native) !== 1 || !isset($native[$cm->id])))) {
            throw new \moodle_exception('primarychapterconflict', 'local_bosonancecoursemanager');
        }
        return [(int)$cm->id => $cm];
    }

    public static function identity(int $courseid, \stdClass $cm): string {
        global $DB;

        $mapping = $DB->get_record('local_bcm_modules', ['courseid' => $courseid, 'cmid' => $cm->id]);
        if (!$mapping) {
            return (string)$cm->idnumber;
        }
        $matches = self::find($courseid, $mapping->identity);
        if (count($matches) !== 1 || !isset($matches[$cm->id])) {
            throw new \moodle_exception('primarychapterconflict', 'local_bosonancecoursemanager');
        }
        return $mapping->identity;
    }
}
