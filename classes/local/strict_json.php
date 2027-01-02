<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Strict JSON decoding for request payloads.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_coursectrl\local;

/**
 * Decodes request JSON without losing information: malformed input and objects that repeat a key
 * are refused. json_decode() alone would silently keep the last of two equal keys, so the value
 * that is validated could differ from the one the sender intended.
 */
final class strict_json {
    /** @var int Maximum nesting depth of a request payload. */
    private const MAX_DEPTH = 32;

    /**
     * Decode a JSON array or object.
     *
     * @param string $json Raw JSON.
     * @return array|null Decoded value, or null when malformed, not an array/object, or ambiguous.
     */
    public static function decode_array(string $json): ?array {
        $value = json_decode($json, true, self::MAX_DEPTH);
        if (!is_array($value) || self::has_duplicate_keys($json)) {
            return null;
        }
        return $value;
    }

    /**
     * Whether any object of a valid JSON text repeats a key.
     *
     * @param string $json Valid JSON (json_decode() accepted it).
     * @return bool
     */
    private static function has_duplicate_keys(string $json): bool {
        // Tokens that matter: strings (with a following colon when they are keys) and brackets.
        preg_match_all('/"(?:[^"\\\\]|\\\\.)*+"(\s*:)?|[{}\[\]]/s', $json, $tokens, PREG_SET_ORDER);
        $stack = [];
        foreach ($tokens as $token) {
            $text = $token[0];
            if ($text === '{' || $text === '[') {
                $stack[] = [];
            } else if ($text === '}' || $text === ']') {
                array_pop($stack);
            } else if (isset($token[1]) && $stack) {
                // Decoded, so that an escaped spelling of the same key counts as the same key.
                $key = 'k' . json_decode(substr($text, 0, -strlen($token[1])));
                $top = array_key_last($stack);
                if (isset($stack[$top][$key])) {
                    return true;
                }
                $stack[$top][$key] = true;
            }
        }
        return false;
    }
}
