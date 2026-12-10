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

/**
 * Activity backup and restore regression tests.
 *
 * @package    mod_cmi5
 * @copyright  2026 Bylight
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\backup_cmi5_activity_structure_step::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\restore_cmi5_activity_structure_step::class)]
final class backup_restore_test extends \advanced_testcase {
    private function create_mixed_activity(): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/course/modlib.php');

        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $activity = add_moduleinfo((object) [
            'module' => $DB->get_field('modules', 'id', ['name' => 'cmi5'], MUST_EXIST),
            'modulename' => 'cmi5',
            'course' => $course->id,
            'section' => 0,
            'visible' => 1,
            'cmidnumber' => '',
            'name' => 'Mixed AU activity',
        ], $course);

        for ($i = 1; $i <= 14; $i++) {
            $auid = "https://example.org/au/$i";
            $DB->insert_record('cmi5_aus', (object) [
                'cmi5id' => $activity->instance,
                'auid' => $auid,
                'title' => "AU $i",
                'url' => "$i.html",
                'retired' => (int) ($i !== 14),
            ]);
        }

        return [$course, $activity];
    }

    public function test_duplicate_omits_unused_retired_aus(): void {
        global $DB;

        $this->resetAfterTest();
        [$course, $activity] = $this->create_mixed_activity();
        $cm = get_fast_modinfo($course)->get_cm($activity->coursemodule);
        $copy = duplicate_module($course, $cm);
        // The restore step logs its progress through Moodle's debugging API.
        foreach ($this->getDebuggingMessages() as $message) {
            $this->assertStringStartsWith('cmi5 restore:', $message->message);
        }
        $this->resetDebugging();
        $this->assertNotNull($copy);
        $actual = $DB->get_records_menu('cmi5_aus', ['cmi5id' => $copy->instance], '', 'auid, retired');
        $this->assertEquals(['https://example.org/au/14' => 0], $actual);
        $this->assertEquals(14, $DB->count_records('cmi5_aus', ['cmi5id' => $activity->instance]));
    }

    public static function library_links(): array {
        return [
            'standalone' => [false, null, null],
            'pinned version' => [true, 11, 11],
            'package latest version' => [true, null, 22],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('library_links')]
    public function test_backup_scopes_library_files(bool $linked, ?int $pinned, ?int $expected): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');

        $this->resetAfterTest();
        [, $activity] = $this->create_mixed_activity();
        if ($linked) {
            $packageid = $DB->insert_record('cmi5_packages', ['title' => 'Example', 'latestversion' => 22]);
            $DB->update_record('cmi5', ['id' => $activity->instance, 'packageid' => $packageid,
                'packageversionid' => $pinned]);
        }
        $fs = get_file_storage();
        foreach ([11, 22] as $versionid) {
            $fs->create_file_from_string(['contextid' => \context_system::instance()->id, 'component' => 'mod_cmi5',
                'filearea' => 'library_content', 'itemid' => $versionid, 'filepath' => '/', 'filename' => 'launch.html'],
                "Library version $versionid");
        }
        $fs->create_file_from_string(['contextid' => \context_module::instance($activity->coursemodule)->id,
            'component' => 'mod_cmi5', 'filearea' => 'content', 'itemid' => $activity->instance,
            'filepath' => '/', 'filename' => 'local.html'], 'Standalone content');

        $CFG->keeptempdirectoriesonbackup = true;
        $backup = new \backup_controller(\backup::TYPE_1ACTIVITY, $activity->coursemodule, \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO, \backup::MODE_GENERAL, $USER->id);
        try {
            $backup->execute_plan();
            $base = $backup->get_plan()->get_basepath();
            $files = simplexml_load_file("$base/files.xml");
            $library = $files->xpath('/files/file[component="mod_cmi5" and filearea="library_content" and filename!="."]');
            $this->assertSame($expected === null ? [] : [$expected],
                array_map(static fn($file) => (int) $file->itemid, $library));
            $this->assertCount(1, $files->xpath('/files/file[filearea="content" and filename="local.html"]'));
            if ($expected !== null) {
                $xml = simplexml_load_file("$base/activities/cmi5_{$activity->coursemodule}/cmi5.xml");
                $this->assertSame($expected, (int) $xml->cmi5->packageversionid);
            }
        } finally {
            $backup->destroy();
        }
    }

    public function test_backup_with_users_keeps_retired_aus_referenced_by_history(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');

        $this->resetAfterTest();
        [$course, $activity] = $this->create_mixed_activity();
        $learner = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($learner->id, $course->id);
        $registrationid = $DB->insert_record('cmi5_registrations', [
            'cmi5id' => $activity->instance,
            'userid' => $learner->id,
            'registrationid' => '481bebd1-36f9-484d-b939-f6ac644708bf',
        ]);
        $aus = $DB->get_records_menu('cmi5_aus', ['cmi5id' => $activity->instance], '', 'title, id');
        $DB->insert_record('cmi5_au_status', ['registrationid' => $registrationid, 'auid' => $aus['AU 1']]);
        $DB->insert_record('cmi5_sessions', [
            'registrationid' => $registrationid,
            'auid' => $aus['AU 2'],
            'sessionid' => '76063d96-5610-486d-91c5-eda7368ecb95',
        ]);

        $CFG->keeptempdirectoriesonbackup = true;
        $backup = new \backup_controller(\backup::TYPE_1ACTIVITY, $activity->coursemodule, \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO, \backup::MODE_GENERAL, $USER->id);
        try {
            $backup->get_plan()->get_setting('users')->set_value(true);
            $backup->execute_plan();
            $base = $backup->get_plan()->get_basepath();
            $xml = simplexml_load_file("$base/activities/cmi5_{$activity->coursemodule}/cmi5.xml");
            $exported = [];
            foreach ($xml->cmi5->aus->au as $au) {
                $exported[(string) $au->title] = (int) $au->retired;
            }
            $this->assertEquals(['AU 1' => 1, 'AU 2' => 1, 'AU 14' => 0], $exported);
        } finally {
            $backup->destroy();
        }
    }
}
