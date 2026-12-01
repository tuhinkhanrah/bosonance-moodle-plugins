<?php
namespace local_bosonancecoursemanager\event;

defined('MOODLE_INTERNAL') || die();

class module_adopted extends \core\event\base {
    protected function init(): void {
        $this->data['crud'] = 'c';
        $this->data['edulevel'] = self::LEVEL_OTHER;
        $this->data['objecttable'] = 'local_bcm_modules';
    }

    public static function get_name(): string {
        return get_string('eventmoduleadopted', 'local_bosonancecoursemanager');
    }

    public function get_description(): string {
        return "User {$this->userid} explicitly mapped a module in course {$this->courseid}.";
    }
}
