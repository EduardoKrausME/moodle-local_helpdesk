<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * file files
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\util;

use context_system;
use moodle_url;

/**
 * Class files
 *
 * @package local_helpdesk\model
 */
class files {
    /**
     * Function all
     *
     * @param string $filearea
     * @param int $itemid
     *
     * @return array
     * @throws \dml_exception
     */
    public static function all($filearea, $itemid) {
        $context = context_system::instance();
        $returnfiles = [];
        $files = get_file_storage()->get_area_files($context->id, "local_helpdesk", $filearea, $itemid,
            "filepath ASC, filename ASC, id ASC", false);
        foreach ($files as $file) {
            $returnfiles[] = self::describe($file);
        }
        return $returnfiles;
    }

    /**
     * Present a stored file with the full path and a safe raster preview.
     *
     * @param \stored_file $file Stored file.
     * @return array
     */
    public static function describe(\stored_file $file): array {
        $context = $file->get_contextid();
        $filearea = $file->get_filearea();
        $itemid = $file->get_itemid();
        $image = in_array($file->get_mimetype(), ["image/png", "image/jpeg", "image/gif", "image/webp"], true);
        return [
            "fullurl" => moodle_url::make_pluginfile_url($context, "local_helpdesk", $filearea, $itemid,
                $file->get_filepath(), $file->get_filename(), true)->out(true),
            "previewurl" => $image ? moodle_url::make_pluginfile_url($context, "local_helpdesk", $filearea, $itemid,
                $file->get_filepath(), $file->get_filename())->out(true) : "",
            "filename" => $file->get_filename(),
            "mimetype" => $file->get_mimetype(),
            "has_image" => $image,
        ];
    }
}
