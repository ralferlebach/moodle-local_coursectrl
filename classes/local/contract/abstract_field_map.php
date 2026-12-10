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
 * Shared base for the static date-field descriptor maps of the coursectrlmod adapters.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local\contract;

/**
 * Descriptor helpers shared by every coursectrlmod_*\field_map.
 *
 * A subclass only declares its fields (get_date_fields()) and, where relevant, the
 * earlier/later pairs a shift must not invert (get_date_order()).
 */
abstract class abstract_field_map {
    /**
     * Return the date field descriptors handled by the adapter, keyed by field name.
     *
     * @return array
     */
    abstract public static function get_date_fields(): array;

    /**
     * Order pairs [earlier, later] that a shift must not invert.
     *
     * @return array
     */
    public static function get_date_order(): array {
        return [];
    }

    /**
     * Return only the names of fields that participate in shift_dates.
     *
     * @return string[]
     */
    public static function get_shiftable_field_names(): array {
        $result = [];
        foreach (static::get_date_fields() as $name => $descriptor) {
            if (!empty($descriptor['shiftable'])) {
                $result[] = $name;
            }
        }
        return $result;
    }

    /**
     * Build one field descriptor.
     *
     * @param string $name Field name, also the default column and label suffix.
     * @param bool $nullablezero True when a stored 0 means "unset".
     * @param bool $shiftable True when the field takes part in shift_dates.
     * @param string|null $labelkey Language string key; default "field_<name>".
     * @param string|null $column Database column; default the field name.
     * @return array
     */
    protected static function date_field(
        string $name,
        bool $nullablezero = true,
        bool $shiftable = true,
        ?string $labelkey = null,
        ?string $column = null
    ): array {
        return [
            'name' => $name,
            'label_key' => $labelkey ?? 'field_' . $name,
            'sql_column' => $column ?? $name,
            'shiftable' => $shiftable,
            'nullable_zero' => $nullablezero,
        ];
    }
}
