<?php
namespace local_bosonanceboostunion;

defined('MOODLE_INTERNAL') || die();

/**
 * Version-pinned adapter exposing native protected file-area metadata without
 * rendering a file manager (which would create private draft files).
 */
class stored_files extends \admin_setting_configstoredfile {
    public static function export(\admin_setting_configstoredfile $setting, int &$totalbytes): array {
        $options = $setting->get_options();
        $files = get_file_storage()->get_area_files($options['context']->id,
            $setting->plugin ?? 'core', $setting->filearea, $setting->itemid, 'filepath,filename', false);
        $result = [];
        foreach ($files as $file) {
            $bytes = (int)$file->get_filesize();
            $totalbytes += $bytes;
            if ($bytes > 8388608 || $totalbytes > 33554432) {
                throw new \moodle_exception('invalidpatch', 'local_bosonanceboostunion', '',
                    'Backup exceeds 8 MiB per file or 32 MiB total file content; export smaller selections.');
            }
            $content = $file->get_content();
            $result[] = ['filename' => $file->get_filename(), 'filepath' => $file->get_filepath(),
                'mimetype' => $file->get_mimetype(), 'bytes' => $bytes,
                'sha256' => hash('sha256', $content), 'content_base64' => base64_encode($content)];
        }
        return $result;
    }
}
