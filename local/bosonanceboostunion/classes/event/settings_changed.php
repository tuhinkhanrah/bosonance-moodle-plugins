<?php
namespace local_bosonanceboostunion\event;

defined('MOODLE_INTERNAL') || die();

class settings_changed extends \core\event\base {
    protected function init(): void {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_OTHER;
    }

    public static function get_name(): string {
        return get_string('settingschanged', 'local_bosonanceboostunion');
    }

    public function get_description(): string {
        return 'The user with id ' . $this->userid . ' updated Boost Union settings: '
            . implode(', ', $this->other['settings']) . '.';
    }

    public function get_url(): \core\url {
        return new \core\url('/local/bosonanceboostunion/index.php');
    }

    public static function get_other_mapping(): array {
        return [];
    }
}
