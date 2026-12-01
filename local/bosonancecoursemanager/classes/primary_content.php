<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class primary_content {
    public static function guard_course(int $courseid, bool $dryrun = true): \stdClass {
        $course = get_course($courseid);
        if ($course->idnumber === shared_quiz::COURSE_IDNUMBER) {
            return shared_quiz::guard_course($courseid);
        }
        return primary_chapter::guard_course($courseid, $dryrun);
    }

    public static function chapter_identity(\stdClass $course, string $chapterid): array {
        global $DB;

        if ($course->idnumber === shared_quiz::COURSE_IDNUMBER) {
            return primary_chapter::chapter_identity('neet-ug:ncert:class11:english', $chapterid);
        }
        $catalog = catalog_provenance::chapter((int)$course->id, $chapterid);
        if ($catalog) {
            return $catalog;
        }
        $owner = $DB->get_record('local_bcm_courses', ['courseid' => $course->id], '*', MUST_EXIST);
        return primary_chapter::chapter_identity($owner->identity, $chapterid);
    }

    public static function chapter(\stdClass $course, int $chaptercmid, string $chapterid,
            string $groupid = 'practice', string $chaptertitle = ''): array {
        global $DB;

        [$subjectkey, $language] = self::chapter_identity($course, $chapterid);
        $chapteridentity = 'bcm:chapter:' . substr(hash('sha256', $chapterid . ':' . $language), 0, 32);
        $chaptermapping = $DB->get_record('local_bcm_chapters', [
            'courseid' => $course->id, 'identity' => $chapteridentity,
        ]);
        if ($chaptermapping) {
            $grouptitles = [
                'notes' => 'Chapter Notes/Tutorials',
                'practice' => 'Chapter Practice/Mock Tests',
                'exemplar' => 'NCERT Exemplar Test',
            ];
            if (!isset($grouptitles[$groupid])) {
                self::conflict();
            }
            $chaptersection = $DB->get_record('course_sections', ['id' => $chaptermapping->sectionid]);
            $groupidentity = 'bcm:group:' . substr(
                hash('sha256', $chapterid . ':' . $language . ':' . $groupid), 0, 32);
            $matches = module_identity::find((int)$course->id, $groupidentity);
            if (count($matches) !== 1 || !isset($matches[$chaptercmid])
                    || !$chaptersection || (int)$chaptersection->course !== (int)$course->id
                    || !$chaptersection->section || $chaptersection->component !== null
                    || $chaptersection->visible || $chaptersection->name !== $chaptertitle) {
                self::conflict();
            }
            $groupcm = get_coursemodule_from_id('subsection', $chaptercmid, $course->id, false, MUST_EXIST);
            $groupsection = $DB->get_record('course_sections', [
                'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $groupcm->instance,
            ]);
            if ($groupcm->section != $chaptersection->id || $groupcm->visible || $groupcm->deletioninprogress
                    || $groupcm->name !== $grouptitles[$groupid] || !$groupsection
                    || !$groupsection->section || $groupsection->visible
                    || $groupsection->name !== $grouptitles[$groupid]
                    || $DB->get_field('subsection', 'name', ['id' => $groupcm->instance]) !== $grouptitles[$groupid]) {
                self::conflict();
            }
            return [$groupcm, $groupsection, true];
        }

        $chaptercm = get_coursemodule_from_id('subsection', $chaptercmid, $course->id, false, MUST_EXIST);
        if ($course->idnumber === shared_quiz::COURSE_IDNUMBER) {
            $expected = 'bcm:shared-chapter:' . $chapterid;
        } else {
            $expected = $chapteridentity;
            $subject = $DB->get_record('local_bcm_subjects', [
                'courseid' => $course->id, 'subjectkey' => $subjectkey,
            ]);
            $section = $subject ? $DB->get_record('course_sections', ['id' => $subject->sectionid]) : false;
            if (!$section || $section->course != $course->id || $section->component !== null
                    || !$section->section || $section->visible || $section->name !== ucfirst($subjectkey)
                    || $chaptercm->section != $section->id) {
                self::conflict();
            }
        }
        $matches = module_identity::find((int)$course->id, $expected);
        if ($chaptercm->visible || $chaptercm->deletioninprogress
                || count($matches) !== 1 || !isset($matches[$chaptercm->id])) {
            self::conflict();
        }
        $section = $DB->get_record('course_sections', [
            'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $chaptercm->instance,
        ], '*', MUST_EXIST);
        if (!$section->section) {
            self::conflict();
        }
        return [$chaptercm, $section, false];
    }

    private static function conflict(): never {
        throw new \moodle_exception('primarychapterconflict', 'local_bosonancecoursemanager');
    }
}
