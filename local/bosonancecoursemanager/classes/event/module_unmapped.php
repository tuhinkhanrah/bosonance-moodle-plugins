<?php
namespace local_bosonancecoursemanager\event;

defined('MOODLE_INTERNAL') || die();

class module_unmapped extends \core\event\base {
    protected function init(): void {
        $this->data['crud'] = 'd';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'local_bcm_modules';
    }

    public static function get_name(): string {
        return get_string('eventmoduleunmapped', 'local_bosonancecoursemanager');
    }

    public function get_description(): string {
        return "User {$this->userid} removed a module mapping in course {$this->courseid}.";
    }
}
