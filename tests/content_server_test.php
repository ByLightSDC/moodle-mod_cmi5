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

namespace mod_cmi5;

defined('MOODLE_INTERNAL') || die();

/**
 * Tests for encoded cmi5 content launch URLs.
 *
 * @package mod_cmi5
 * @copyright 2026 Bylight
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \mod_cmi5\content_server
 */
final class content_server_test extends \advanced_testcase {
    /** File path characters must survive external response validation unchanged. */
    public function test_library_url_encodes_file_path(): void {
        $this->resetAfterTest();
        foreach (['Understanding Carbanak/lab/index.html', '100% complete/index.html', 'café/index.html'] as $path) {
            $url = content_server::get_library_content_url(17, $path)->out(false);
            $result = \core_external\external_api::clean_returnvalue(
                \mod_cmi5\external\get_launch_url::execute_returns(),
                ['launchurl' => $url, 'launchmethod' => 0]
            );
            $this->assertSame($url, $result['launchurl']);
            $this->assertStringContainsString($path, rawurldecode($url));
            $this->assertStringNotContainsString(' ', $url);
        }
    }
}
