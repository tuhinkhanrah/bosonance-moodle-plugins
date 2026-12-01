<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class primary_resource {
    private const MAX_BYTES = 5242880;

    public static function run(int $courseid, int $chaptercmid, string $chapterid, string $chaptertitle,
            string $role, string $idnumber, string $filename, string $contentbase64, string $sha256,
            bool $dryrun, string $expectedhash, bool $allowupdate): array {
        global $CFG, $DB;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/filelib.php');
        require_once($CFG->libdir . '/resourcelib.php');
        $course = primary_content::guard_course($courseid, $dryrun);
        [, $language] = primary_content::chapter_identity($course, $chapterid);
        $content = self::decode($contentbase64);
        $resourcename = $chaptertitle . ' (' . strtoupper($role) . ')';
        if (!in_array($role, ['html', 'pdf'], true)
                || $chaptertitle === '' || trim($chaptertitle) !== $chaptertitle || mb_strlen($chaptertitle) > 200
                || !preg_match('/^bcm:tutorial:[0-9a-f]{32}$/D', $idnumber)
                || ($course->idnumber !== shared_quiz::COURSE_IDNUMBER
                    && $idnumber !== 'bcm:tutorial:' . substr(hash('sha256', $chapterid . ':' . $language . ':' . $role), 0, 32))
                || !preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,250}\\.' . $role . '$/D', $filename)
                || !preg_match('/^[0-9a-f]{64}$/D', $sha256)
                || !hash_equals($sha256, hash('sha256', $content))
                || ($role === 'html' && (!mb_check_encoding($content, 'UTF-8')
                    || stripos($content, '<html') === false))
                || ($role === 'pdf' && !str_starts_with($content, '%PDF-'))) {
            throw new \moodle_exception('primaryresourceinvalid', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enableprimarycontent')) {
            throw new \moodle_exception('sharedquizdisabled', 'local_bosonancecoursemanager');
        }
        if (!course_allowed_module($course, 'resource')) {
            throw new \moodle_exception('moduledisable', 'error', '', 'resource');
        }
        require_capability('mod/resource:addinstance', \context_course::instance($courseid));
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        try {
            $course = primary_content::guard_course($courseid, $dryrun);
            [$chaptercm, $chapter, $newlayout] = primary_content::chapter(
                $course, $chaptercmid, $chapterid, 'notes', $chaptertitle);
            if (!$chapter->section || (!$newlayout
                    && ($chaptercm->name !== $chaptertitle || $chapter->name !== $chaptertitle))) {
                self::conflict();
            }
            $matches = module_identity::find($courseid, $idnumber);
            if (count($matches) > 1) {
                self::conflict();
            }
            $cm = $matches ? get_coursemodule_from_id('resource', reset($matches)->id, $courseid, false, MUST_EXIST) : false;
            if (!$cm && $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                    JOIN {modules} m ON m.id = cm.module JOIN {resource} r ON r.id = cm.instance
                    WHERE cm.course = ? AND cm.section = ? AND r.name = ?',
                    [$courseid, $chapter->id, $resourcename])) {
                self::conflict();
            }
            $filehashes = [];
            $files = [];
            $action = 'create';
            if ($cm) {
                if ($cm->visible || $cm->deletioninprogress || $cm->section != $chapter->id) {
                    self::conflict();
                }
                $resource = $DB->get_record('resource', ['id' => $cm->instance, 'course' => $courseid], '*', MUST_EXIST);
                $context = \context_module::instance($cm->id, IGNORE_MISSING);
                if (!$context) {
                    self::conflict();
                }
                $files = get_file_storage()->get_area_files(
                    $context->id, 'mod_resource', 'content', 0, 'id', false);
                if (count($files) > 1 || ($files && reset($files)->get_filesize() > self::MAX_BYTES)) {
                    self::conflict();
                }
                if ($resource->name !== $resourcename) {
                    self::conflict();
                }
                if (!$files) {
                    $action = 'fill';
                } else {
                    $file = reset($files);
                    $filehashes = [[
                        'filename' => $file->get_filename(),
                        'sha256' => hash('sha256', $file->get_content()),
                    ]];
                    $action = ($file->get_filename() === $filename
                        && hash_equals($sha256, $filehashes[0]['sha256'])) ? 'keep' : 'update';
                }
            }
            $hash = hash('sha256', json_encode(
                [$course, catalog_provenance::snapshot($courseid), $chaptercm, $chapter, $cm, $filehashes, $role, $idnumber,
                    $resourcename, $filename, $sha256], JSON_THROW_ON_ERROR));
            if ($dryrun) {
                return self::result(true, $hash, $courseid, $chaptercmid, $cm, $role, $sha256, $action);
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if ($action === 'update' && !$allowupdate) {
                throw new \moodle_exception('primaryresourceupdatedisabled', 'local_bosonancecoursemanager');
            }
            if ($action !== 'keep') {
                $transaction = $DB->start_delegated_transaction();
                if ($action === 'create') {
                    self::create($courseid, (int)$chapter->section, $resourcename, $idnumber, $filename, $content);
                    $matches = module_identity::find($courseid, $idnumber);
                    if (count($matches) !== 1) {
                        self::conflict();
                    }
                    $cm = get_coursemodule_from_id('resource', reset($matches)->id, $courseid, false, MUST_EXIST);
                } else {
                    require_capability('moodle/course:manageactivities', \context_course::instance($courseid));
                    $context = \context_module::instance($cm->id, MUST_EXIST);
                    $storage = get_file_storage();
                    if ($action === 'update') {
                        $storage->delete_area_files($context->id, 'mod_resource', 'content', 0);
                    }
                    $storage->create_file_from_string([
                        'contextid' => $context->id, 'component' => 'mod_resource', 'filearea' => 'content',
                        'itemid' => 0, 'filepath' => '/', 'filename' => $filename,
                    ], $content);
                }
                $transaction->allow_commit();
            }
            return self::result(false, $hash, $courseid, $chaptercmid, $cm, $role, $sha256, $action);
        } finally {
            $lock->release();
        }
    }

    private static function decode(string $value): string {
        if (strlen($value) > 4 * (int)ceil(self::MAX_BYTES / 3)) {
            throw new \moodle_exception('primaryresourceinvalid', 'local_bosonancecoursemanager');
        }
        $decoded = base64_decode($value, true);
        if ($decoded === false || $decoded === '' || strlen($decoded) > self::MAX_BYTES) {
            throw new \moodle_exception('primaryresourceinvalid', 'local_bosonancecoursemanager');
        }
        return $decoded;
    }

    private static function create(int $courseid, int $section, string $name, string $idnumber,
            string $filename, string $content): void {
        global $USER;

        $usercontext = \context_user::instance($USER->id);
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => $usercontext->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftid, 'filepath' => '/', 'filename' => $filename,
        ], $content);
        try {
            $resource = chapter_pilot::module_data($courseid, $section, 'resource', $name, $idnumber);
            $resource->files = $draftid;
            $resource->display = RESOURCELIB_DISPLAY_AUTO;
            $resource->printintro = 0;
            create_module($resource);
        } finally {
            get_file_storage()->delete_area_files($usercontext->id, 'user', 'draft', $draftid);
        }
    }

    private static function result(bool $dryrun, string $hash, int $courseid, int $chaptercmid,
            $cm, string $role, string $sha256, ?string $action = null): array {
        $exists = (bool)$cm;
        return [
            'dryrun' => $dryrun, 'planhash' => $hash, 'courseid' => $courseid,
            'chaptercmid' => $chaptercmid, 'resourcecmid' => $exists ? (int)$cm->id : 0,
            'action' => $action ?? ($exists ? 'keep' : 'create'), 'role' => $role, 'sha256' => $sha256,
        ];
    }

    private static function conflict(): never {
        throw new \moodle_exception('primaryresourceconflict', 'local_bosonancecoursemanager');
    }
}
