<?php
namespace local_bosonancecoursemanager\event;

defined('MOODLE_INTERNAL') || die();

class subject_adopted extends \core\event\base {
    protected function init(): void {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'local_bcm_subjects';
    }

    public static function get_name(): string {
        return get_string('eventsubjectadopted', 'local_bosonancecoursemanager');
    }

    public function get_description(): string {
        return "User {$this->userid} explicitly mapped a subject section in course {$this->courseid}.";
    }
}
