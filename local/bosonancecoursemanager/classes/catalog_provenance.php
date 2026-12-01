<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

/** Explicit role selections for catalog content; never fabricates a legacy identity. */
class catalog_provenance {
    public const FIELDS = ['role', 'exam', 'language', 'deliveryprofile', 'sourceset', 'curriculumclass', 'subject'];

    public static function validate(array $metadata): void {
        if (array_diff(array_keys($metadata), self::FIELDS) || array_diff(self::FIELDS, array_keys($metadata))
                || !in_array($metadata['role'], ['subject', 'hub', 'assessment', 'sample'], true)
                || !in_array($metadata['exam'], ['neet-ug', 'jee-main', 'jee-advanced', 'wbjee'], true)
                || !in_array($metadata['language'], ['english', 'english-hindi', 'english-bengali'], true)
                || $metadata['deliveryprofile'] !== 'online'
                || ($metadata['exam'] === 'jee-advanced' && $metadata['language'] === 'english-bengali')
                || ($metadata['exam'] === 'wbjee' && $metadata['language'] === 'english-hindi')) {
            self::invalid();
        }
        if ($metadata['role'] === 'subject') {
            if (!is_string($metadata['sourceset']) || strlen($metadata['sourceset']) > 100
                    || !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $metadata['sourceset'])
                    || !in_array($metadata['curriculumclass'], [11, 12], true)
                    || !in_array($metadata['subject'], $metadata['exam'] === 'neet-ug'
                        ? ['biology', 'physics', 'chemistry'] : ['mathematics', 'physics', 'chemistry'], true)) {
                self::invalid();
            }
        } else if ($metadata['sourceset'] !== '' || $metadata['subject'] !== '' || $metadata['curriculumclass'] !== null) {
            self::invalid();
        }
    }

    public static function course(int $courseid, array $roles = ['subject', 'assessment']): ?array {
        global $DB;

        $owner = $DB->get_record('local_bcm_catalog', ['kind' => 'course', 'objectid' => $courseid]);
        if (!$owner) {
            return null;
        }
        $course = $DB->get_record('course', ['id' => $courseid], '*', MUST_EXIST);
        $metadata = json_decode($owner->metadata, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($metadata)) {
            self::invalid();
        }
        self::validate($metadata);
        if ($courseid <= SITEID || $course->idnumber !== $owner->identity
                || !preg_match('/^bosonance-course-[a-z0-9]+(?:-[a-z0-9]+)*$/D', $owner->identity)
                || $DB->count_records('course', ['idnumber' => $owner->identity]) !== 1
                || $DB->record_exists('local_bcm_courses', ['courseid' => $courseid])
                || !in_array($metadata['role'], $roles, true)) {
            throw new \moodle_exception('primarychapterconflict', 'local_bosonancecoursemanager');
        }
        return ['owner' => $owner, 'metadata' => $metadata];
    }

    public static function owner(int $courseid): \stdClass {
        global $DB;

        $catalog = self::course($courseid);
        return $catalog ? $catalog['owner']
            : $DB->get_record('local_bcm_courses', ['courseid' => $courseid], '*', MUST_EXIST);
    }

    public static function chapter(int $courseid, string $chapterid): ?array {
        $catalog = self::course($courseid, ['subject']);
        if (!$catalog) {
            return null;
        }
        $metadata = $catalog['metadata'];
        if (!preg_match('/^(neet-ug|jee-main|jee-advanced|wbjee):([a-z0-9-]+):class(11|12):'
                . '(biology|physics|chemistry|mathematics):[a-z0-9]+(?:-[a-z0-9]+)*$/D', $chapterid, $parts)
                || $parts[1] !== $metadata['exam'] || $parts[2] !== $metadata['sourceset']
                || (int)$parts[3] !== $metadata['curriculumclass'] || $parts[4] !== $metadata['subject']) {
            throw new \moodle_exception('primarychapterinvalid', 'local_bosonancecoursemanager');
        }
        return [$metadata['subject'], self::language($metadata)];
    }

    public static function language(array $metadata): string {
        return str_replace('-', '+', $metadata['language']);
    }

    public static function snapshot(int $courseid): ?array {
        global $CFG, $USER;

        $catalog = self::course($courseid);
        return $catalog ? [$CFG->wwwroot, (int)$USER->id, $catalog['owner']] : null;
    }

    private static function invalid(): never {
        throw new \moodle_exception('catalogoperationinvalid', 'local_bosonancecoursemanager');
    }
}
