<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class primary_resource_delete {
    public static function run(int $courseid, int $chaptercmid, string $chapterid, int $resourcecmid,
            string $idnumber, string $expectedsha256, bool $dryrun, string $expectedhash,
            bool $allowdelete): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        $course = primary_content::guard_course($courseid, $dryrun);
        [, $language] = primary_content::chapter_identity($course, $chapterid);
        if (!preg_match('/^bcm:tutorial:[0-9a-f]{32}$/D', $idnumber)
                || ($course->idnumber !== shared_quiz::COURSE_IDNUMBER
                    && !in_array($idnumber, [
                        'bcm:tutorial:' . substr(hash('sha256', $chapterid . ':' . $language . ':html'), 0, 32),
                        'bcm:tutorial:' . substr(hash('sha256', $chapterid . ':' . $language . ':pdf'), 0, 32),
                    ], true))
                || !preg_match('/^[0-9a-f]{64}$/D', $expectedsha256)
                || $resourcecmid <= 0) {
            self::conflict();
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enableprimarycontent')) {
            throw new \moodle_exception('sharedquizdisabled', 'local_bosonancecoursemanager');
        }
        if (!course_allowed_module($course, 'resource')) {
            throw new \moodle_exception('moduledisable', 'error', '', 'resource');
        }
        require_capability('moodle/course:manageactivities', \context_course::instance($courseid));
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        try {
            $course = primary_content::guard_course($courseid, $dryrun);
            [$chaptercm, $chapter] = primary_content::chapter($course, $chaptercmid, $chapterid);
            if (!$chapter->section) {
                self::conflict();
            }
            $matches = $DB->get_records('course_modules', ['course' => $courseid, 'idnumber' => $idnumber]);
            if (count($matches) !== 1 || reset($matches)->id != $resourcecmid) {
                self::conflict();
            }
            $cm = get_coursemodule_from_id('resource', $resourcecmid, $courseid, false, MUST_EXIST);
            if ($cm->visible || $cm->deletioninprogress || $cm->section != $chapter->id
                    || $cm->idnumber !== $idnumber) {
                self::conflict();
            }
            $context = \context_module::instance($cm->id, IGNORE_MISSING);
            if (!$context) {
                self::conflict();
            }
            $files = get_file_storage()->get_area_files(
                $context->id, 'mod_resource', 'content', 0, 'id', false);
            if (count($files) !== 1 || reset($files)->get_filesize() > 5242880) {
                self::conflict();
            }
            $file = reset($files);
            $sha256 = hash('sha256', $file->get_content());
            if (!hash_equals($expectedsha256, $sha256)) {
                self::conflict();
            }
            $hash = hash('sha256', json_encode(
                [$course, catalog_provenance::snapshot($courseid), $chaptercm, $chapter, $cm,
                    $file->get_filename(), $sha256, $idnumber],
                JSON_THROW_ON_ERROR));
            if ($dryrun) {
                return self::result(true, $hash, $courseid, $chaptercmid, $resourcecmid, $idnumber, $sha256);
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if (!$allowdelete) {
                throw new \moodle_exception('primaryresourcedeletedisabled', 'local_bosonancecoursemanager');
            }
            $transaction = $DB->start_delegated_transaction();
            (new \core_courseformat\local\cmactions($course))->delete($resourcecmid);
            if ($DB->record_exists('course_modules', ['id' => $resourcecmid])) {
                self::conflict();
            }
            $transaction->allow_commit();
            return self::result(false, $hash, $courseid, $chaptercmid, $resourcecmid, $idnumber, $sha256);
        } finally {
            $lock->release();
        }
    }

    private static function result(bool $dryrun, string $hash, int $courseid, int $chaptercmid,
            int $resourcecmid, string $idnumber, string $sha256): array {
        return [
            'dryrun' => $dryrun, 'planhash' => $hash, 'courseid' => $courseid,
            'chaptercmid' => $chaptercmid, 'resourcecmid' => $resourcecmid,
            'idnumber' => $idnumber, 'action' => 'delete', 'sha256' => $sha256,
        ];
    }

    private static function conflict(): never {
        throw new \moodle_exception('primaryresourcedeleteconflict', 'local_bosonancecoursemanager');
    }
}
