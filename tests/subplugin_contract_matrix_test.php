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
 * Data-driven contract test over every CourseCtrl subplugin (Local #45, #42).
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl;

use local_coursectrl\local\contract\abstract_field_map;
use local_coursectrl\local\contract\activity_adapter;
use local_coursectrl\local\contract\calendar_provider;

#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\contract\abstract_activity_adapter::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\local_coursectrl\local\contract\abstract_field_map::class)]
/**
 * Every installed coursectrlmod/coursectrlcal subplugin is covered by its contract.
 *
 * A subplugin that is installed but missing from tests/fixtures/subplugin_manifest.json, or
 * listed there but not installed, fails the suite. Every activity adapter is exercised
 * against a real module instance: preview and execute must produce the same write set.
 *
 * @covers \local_coursectrl\local\contract\abstract_activity_adapter
 * @covers \local_coursectrl\local\contract\abstract_field_map
 */
final class subplugin_contract_matrix_test extends \advanced_testcase {
    /** @var int Reference timestamp for all date fixtures. */
    private const BASE_TIME = 1700000000;

    /** @var int One day in seconds. */
    private const ONE_DAY = 86400;

    /**
     * Module settings without which the module itself discards its date fields on save
     * (mod_forum/mod_glossary: rating window only with assessed+ratingtime; mod_choicegroup:
     * opening window only with timerestrict).
     */
    private const FIXTURE_PREREQUISITES = [
        'forum' => ['assessed' => 1, 'ratingtime' => 1, 'scale' => 100],
        'glossary' => ['assessed' => 1, 'ratingtime' => 1, 'scale' => 100],
        'choicegroup' => ['timerestrict' => 1],
    ];

    /**
     * Read the contract manifest.
     *
     * @return array
     */
    private static function manifest(): array {
        $json = file_get_contents(__DIR__ . '/fixtures/subplugin_manifest.json');
        return json_decode($json, true, 16, JSON_THROW_ON_ERROR);
    }

    /**
     * Moodle branch of this site in version.php notation (405, 500, 503).
     *
     * @return string
     */
    private static function moodle_branch(): string {
        [$major, $minor] = array_map('intval', explode('.', moodle_major_version()));
        return sprintf('%d%02d', $major, $minor);
    }

    /**
     * Whether the manifest declares the adapter's module as having no release for this Moodle branch.
     *
     * @param array $spec Manifest entry of the adapter.
     * @return bool
     */
    private static function module_missing_here(array $spec): bool {
        return in_array(self::moodle_branch(), $spec['module_missing_on'] ?? [], true);
    }

    /**
     * Activity adapters listed in the manifest whose module has a release for this Moodle branch.
     *
     * @return array
     */
    public static function adapter_provider(): array {
        $out = [];
        foreach (self::manifest()['coursectrlmod'] as $name => $spec) {
            if (!self::module_missing_here($spec)) {
                $out[$name] = [$name];
            }
        }
        return $out;
    }

    /**
     * A module is absent exactly where the manifest declares it has no release.
     *
     * Every other adapter's module must be installed; a declared gap whose module is installed
     * after all must be removed from the manifest so the adapter is tested again.
     */
    public function test_module_gaps_are_declared_exactly(): void {
        foreach (self::manifest()['coursectrlmod'] as $name => $spec) {
            $installed = \core_component::get_component_directory('mod_' . $name) !== null;
            if (self::module_missing_here($spec)) {
                $this->assertFalse($installed, "mod_$name is installed on " . self::moodle_branch() .
                    ': remove the branch from module_missing_on so its adapter is tested');
                $this->assertNotEmpty($spec['reason'] ?? '', "mod_$name: a declared gap needs a reason");
            } else {
                $this->assertTrue($installed, "mod_$name must be installed for its adapter contract");
            }
        }
    }

    /**
     * Calendar providers listed in the manifest.
     *
     * @return array
     */
    public static function provider_provider(): array {
        $out = [];
        foreach (array_keys(self::manifest()['coursectrlcal']) as $name) {
            $out[$name] = [$name];
        }
        return $out;
    }

    /**
     * Installed subplugins and manifest must match exactly, in both directions.
     */
    public function test_manifest_matches_installed_subplugins(): void {
        $manifest = self::manifest();
        foreach (['coursectrlmod', 'coursectrlcal'] as $type) {
            $installed = array_keys(\core_component::get_plugin_list($type));
            $listed = array_keys($manifest[$type]);
            sort($installed);
            sort($listed);
            $this->assertSame($listed, $installed, "$type: installed subplugins and contract manifest differ");
        }
    }

    /**
     * Instantiate the adapter of one subplugin.
     *
     * @param string $name Subplugin name.
     * @return activity_adapter
     */
    private function adapter(string $name): activity_adapter {
        $class = '\\coursectrlmod_' . $name . '\\adapter';
        $this->assertTrue(class_exists($class), "adapter class $class missing");
        $adapter = new $class();
        $this->assertInstanceOf(activity_adapter::class, $adapter);
        return $adapter;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adapter_provider')]
    /**
     * Static contract: component, availability, field descriptors against the real module table.
     *
     * @dataProvider adapter_provider
     * @param string $name Subplugin name.
     */
    public function test_adapter_static_contract(string $name): void {
        global $DB;
        $adapter = $this->adapter($name);
        $this->assertSame('mod_' . $name, $adapter::component());
        $this->assertTrue(
            \core_component::get_component_directory('mod_' . $name) !== null,
            "module mod_$name must be installed for its adapter contract"
        );
        $this->assertTrue($adapter->is_available());
        $fields = $adapter->get_supported_fields();
        $mapclass = '\\coursectrlmod_' . $name . '\\field_map';
        if (!class_exists($mapclass)) {
            $this->assertSame([], $fields, "$name declares fields without a field_map");
            return;
        }
        $this->assertTrue(is_subclass_of($mapclass, abstract_field_map::class), "$mapclass must extend abstract_field_map");
        $columns = $DB->get_columns($name);
        foreach ($mapclass::get_date_fields() as $key => $descriptor) {
            $this->assertSame($key, $descriptor['name']);
            $this->assertArrayHasKey($descriptor['sql_column'], $columns, "$name.{$descriptor['sql_column']} is not a column");
            foreach (['label_key', 'shiftable', 'nullable_zero'] as $part) {
                $this->assertArrayHasKey($part, $descriptor);
            }
            $this->assertTrue(
                get_string_manager()->string_exists($descriptor['label_key'], 'coursectrlmod_' . $name)
                || get_string_manager()->string_exists($descriptor['label_key'], 'local_coursectrl'),
                "label {$descriptor['label_key']} of $name has no language string"
            );
        }
        foreach ($mapclass::get_date_order() as [$earlier, $later]) {
            $this->assertArrayHasKey($earlier, $mapclass::get_date_fields());
            $this->assertArrayHasKey($later, $mapclass::get_date_fields());
        }
    }

    /**
     * Shiftable fields in an order that respects every [earlier, later] pair.
     *
     * @param string $mapclass Field map class.
     * @return string[]
     */
    private static function ordered_fields(string $mapclass): array {
        $fields = $mapclass::get_shiftable_field_names();
        $before = array_fill_keys($fields, []);
        foreach ($mapclass::get_date_order() as [$earlier, $later]) {
            if (isset($before[$later]) && isset($before[$earlier])) {
                $before[$later][] = $earlier;
            }
        }
        $ordered = [];
        while ($before) {
            foreach ($before as $field => $needs) {
                if (!array_diff($needs, $ordered)) {
                    $ordered[] = $field;
                    unset($before[$field]);
                    continue 2;
                }
            }
            throw new \coding_exception('date order of ' . $mapclass . ' is cyclic');
        }
        return $ordered;
    }

    /**
     * Create one module instance with every shiftable field set (and one left 0 if possible).
     *
     * @param string $name Subplugin name.
     * @param bool $leaveoneunset Leave the last nullable field at 0.
     * @return array [cmid, instanceid, values]
     */
    private function create_instance(string $name, bool $leaveoneunset = false): array {
        $course = $this->getDataGenerator()->create_course();
        $record = ['course' => $course->id, 'name' => 'Contract ' . $name] + (self::FIXTURE_PREREQUISITES[$name] ?? []);
        $values = [];
        $mapclass = '\\coursectrlmod_' . $name . '\\field_map';
        if (class_exists($mapclass)) {
            $descriptors = $mapclass::get_date_fields();
            $ordered = self::ordered_fields($mapclass);
            foreach ($ordered as $i => $field) {
                $values[$field] = self::BASE_TIME + $i * self::ONE_DAY;
            }
            if ($leaveoneunset) {
                foreach (array_reverse($ordered) as $field) {
                    if (!empty($descriptors[$field]['nullable_zero'])) {
                        $values[$field] = 0;
                        break;
                    }
                }
            }
            foreach ($values as $field => $value) {
                $record[$descriptors[$field]['sql_column']] = $value;
            }
        }
        global $DB;
        $instance = $this->getDataGenerator()->create_module($name, $record);
        // Some third-party generators (questionnaire 5.x) return a domain object without cmid/id:
        // take both from the course module, which is the latest one of the fixture course.
        $cmid = (int) ($instance->cmid ?? $DB->get_field_sql(
            'SELECT MAX(id) FROM {course_modules} WHERE course = ?',
            [$course->id]
        ));
        return [$cmid, (int) $DB->get_field('course_modules', 'instance', ['id' => $cmid], MUST_EXIST), $values];
    }

    /**
     * Read the current values of the given fields from the module table.
     *
     * @param string $name Subplugin name.
     * @param int $instanceid Instance id.
     * @param string[] $fields Field names.
     * @return array
     */
    private static function read_fields(string $name, int $instanceid, array $fields): array {
        global $DB;
        $mapclass = '\\coursectrlmod_' . $name . '\\field_map';
        $descriptors = $mapclass::get_date_fields();
        $record = $DB->get_record($name, ['id' => $instanceid], '*', MUST_EXIST);
        $out = [];
        foreach ($fields as $field) {
            $out[$field] = (int) $record->{$descriptors[$field]['sql_column']};
        }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adapter_provider')]
    /**
     * validate_action accepts integer deltas and rejects other values and actions.
     *
     * @dataProvider adapter_provider
     * @param string $name Subplugin name.
     */
    public function test_validate_action_contract(string $name): void {
        $adapter = $this->adapter($name);
        if (!in_array('shift_dates', $adapter->get_supported_actions(), true)) {
            $this->assertFalse($adapter->validate_action('shift_dates', ['delta' => self::ONE_DAY], [1])['valid']);
            return;
        }
        $ok = $adapter->validate_action('shift_dates', ['delta' => self::ONE_DAY], [1, 2]);
        $this->assertTrue($ok['valid']);
        $this->assertSame([], $ok['errors']);
        foreach ([[], ['delta' => 'tomorrow']] as $payload) {
            $bad = $adapter->validate_action('shift_dates', $payload, [1]);
            $this->assertFalse($bad['valid']);
            $this->assertSame('invalid_delta', $bad['errors'][0]['code']);
        }
        $other = $adapter->validate_action('set_visibility', ['visible' => 1], [1]);
        $this->assertFalse($other['valid']);
        $this->assertSame('unsupported_action', $other['errors'][0]['code']);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adapter_provider')]
    /**
     * Preview and execute agree on the write set; unset (0) fields stay untouched (#42 B1.2).
     *
     * @dataProvider adapter_provider
     * @param string $name Subplugin name.
     */
    public function test_preview_write_set_equals_execute(string $name): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $adapter = $this->adapter($name);
        if (!in_array('shift_dates', $adapter->get_supported_actions(), true)) {
            $this->assertSame([], $adapter->get_supported_fields());
            return;
        }
        [$cmid, $instanceid, $values] = $this->create_instance($name, true);
        $fields = array_keys($values);
        $this->assertNotEmpty($fields, "$name supports shift_dates without shiftable fields");
        $before = self::read_fields($name, $instanceid, $fields);
        $this->assertSame($values, $before, "$name generator did not store the fixture dates");

        $preview = $adapter->preview_action('shift_dates', ['delta' => self::ONE_DAY], [$cmid]);
        $this->assertSame([], $preview['errors']);
        $planned = [];
        foreach ($preview['items'][0]['fields'] as $field => $change) {
            if (!empty($change['shifted'])) {
                $planned[$field] = $change['new'];
            } else {
                $this->assertSame($change['old'], $change['new'], "$name.$field: unshifted field changes");
            }
        }
        foreach ($values as $field => $value) {
            $this->assertSame($value !== 0, array_key_exists($field, $planned), "$name.$field: zero must not shift");
        }

        $result = $adapter->execute_action('shift_dates', ['delta' => self::ONE_DAY], [$cmid], 0);
        $this->assertSame([], $result['errors']);
        $after = self::read_fields($name, $instanceid, $fields);
        foreach ($after as $field => $value) {
            $expected = $planned[$field] ?? $before[$field];
            $this->assertSame($expected, $value, "$name.$field: executed value differs from preview");
        }
        $this->assertEqualsCanonicalizing(array_keys($planned), $result['items'][0]['changed']);

        $restore = $adapter->restore_state($result['items'][0]['snapshot']);
        $this->assertSame('restored', $restore['status']);
        $this->assertSame($before, self::read_fields($name, $instanceid, $fields), "$name: restore is not exact");
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adapter_provider')]
    /**
     * Every shiftable field of every adapter as a single target through the managers: exactly the
     * previewed value is written, every other field stays (#42 DoD 2).
     *
     * @dataProvider adapter_provider
     * @param string $name Subplugin name.
     */
    public function test_every_field_as_single_target(string $name): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!in_array('shift_dates', $this->adapter($name)->get_supported_actions(), true)) {
            $this->assertSame([], $this->adapter($name)->get_supported_fields());
            return;
        }
        [$cmid, $instanceid, $values] = $this->create_instance($name);
        $courseid = (int) $DB->get_field('course_modules', 'course', ['id' => $cmid]);
        foreach (array_keys($values) as $field) {
            // One hour: smaller than the distance of the fixture dates, so every order stays valid.
            $payload = ['delta' => HOURSECS, 'targets' => [['cmid' => $cmid, 'source' => 'adapter', 'field' => $field,
                'timestamp' => $values[$field]]]];
            $preview = (new \local_coursectrl\manager\preview_manager())->build($courseid, 'shift_dates', $payload);
            $this->assertSame([], $preview['errors'], "$name.$field");
            $this->assertSame([$field], array_keys($preview['changes'][$cmid]->get_fields()), "$name.$field");
            (new \local_coursectrl\manager\batch_manager())->execute($courseid, 'shift_dates', $preview['payload']
                + ['expected' => [$cmid => [$field => $values[$field]]]], [], 2);
            $values[$field] += HOURSECS;
            $this->assertSame($values, self::read_fields($name, $instanceid, array_keys($values)), "$name.$field");
        }
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('provider_provider')]
    /**
     * Every calendar provider implements its contract without network access.
     *
     * @dataProvider provider_provider
     * @param string $name Subplugin name.
     */
    public function test_calendar_provider_contract(string $name): void {
        $class = '\\coursectrlcal_' . $name . '\\provider';
        $this->assertTrue(class_exists($class), "provider class $class missing");
        $provider = new $class();
        $this->assertInstanceOf(calendar_provider::class, $provider);
        $this->assertSame('coursectrlcal_' . $name, $class::component());
        $this->assertIsBool($provider->is_enabled());
        $categories = $provider->get_supported_categories();
        $this->assertIsArray($categories);
        foreach ($categories as $category) {
            $this->assertIsString($category);
        }
    }
}
