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

namespace local_coursectrl;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Regression scan: no hard-coded UI text in templates or AMD sources (Local #39).
 *
 * Every visible text must come from a language string. The scan strips Mustache comments
 * (including the example context), {{#js}}, {{#str}}, {{#cleanstr}} and {{#pix}} blocks, all
 * other Mustache tags, HTML tags and entities; any word left over is visible literal text.
 * In AMD sources, literals written into textContent/innerHTML/innerText or into the title,
 * aria-label, placeholder or alt attribute are reported.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class ui_literals_test extends \basic_testcase {
    /**
     * Plugin and subplugin directories to scan.
     *
     * @return string[]
     */
    private static function roots(): array {
        $base = dirname(__DIR__);
        return array_merge([$base], glob($base . '/mod/*', GLOB_ONLYDIR), glob($base . '/cal/*', GLOB_ONLYDIR));
    }

    /**
     * All templates of a plugin directory, subdirectories included.
     *
     * @param string $root Plugin directory.
     * @return string[]
     */
    private static function templates(string $root): array {
        return array_merge(glob($root . '/templates/*.mustache'), glob($root . '/templates/*/*.mustache'));
    }

    /**
     * Templates contain no visible text outside string helpers.
     */
    public function test_templates_have_no_literal_text(): void {
        $found = [];
        foreach (self::roots() as $root) {
            foreach (self::templates($root) as $file) {
                $text = file_get_contents($file);
                $text = preg_replace('/\{\{!.*?\}\}/s', ' ', $text);
                foreach (['js', 'str', 'cleanstr', 'pix'] as $helper) {
                    $text = preg_replace('/\{\{#' . $helper . '\}\}.*?\{\{\/' . $helper . '\}\}/s', ' ', $text);
                }
                $text = preg_replace('/\{\{\{?.*?\}?\}\}/s', ' ', $text);
                $text = preg_replace('/<[^>]*>/s', ' ', $text);
                $text = preg_replace('/&[#a-z0-9]+;/i', ' ', $text);
                if (preg_match_all('/\p{L}{2,}/u', $text, $m)) {
                    $found[] = basename($file) . ': ' . implode(' ', array_unique($m[0]));
                }
            }
        }
        $this->assertSame([], $found, 'Visible literal text in templates');
    }

    /**
     * AMD sources write no literal UI text into the DOM.
     */
    public function test_amd_sources_have_no_literal_ui_text(): void {
        $patterns = [
            '/\.(textContent|innerHTML|innerText)\s*=\s*([\'"\x60])[^\'"\x60]*\p{L}{2,}[^\'"\x60]*\2/u',
            '/setAttribute\(\s*[\'"](title|aria-label|placeholder|alt)[\'"]\s*,\s*([\'"\x60])[^\'"\x60]*\p{L}{2,}[^\'"\x60]*\2/u',
        ];
        $found = [];
        foreach (self::roots() as $root) {
            foreach (glob($root . '/amd/src/*.js') as $file) {
                foreach (file($file) as $no => $line) {
                    foreach ($patterns as $pattern) {
                        if (preg_match($pattern, $line)) {
                            $found[] = basename($file) . ':' . ($no + 1) . ': ' . trim($line);
                        }
                    }
                }
            }
        }
        $this->assertSame([], $found, 'Literal UI text in AMD sources');
    }

    /**
     * All string literals of a JavaScript source, with the code just before each (single, double and
     * template quotes; multi-line template literals included; comments skipped).
     *
     * @param string $js Source.
     * @return array[] List of ['text' => string, 'before' => string, 'line' => int].
     */
    private static function js_literals(string $js): array {
        $out = [];
        $len = strlen($js);
        $backtick = chr(96);
        $i = 0;
        while ($i < $len) {
            $c = $js[$i];
            if ($c === '/' && ($js[$i + 1] ?? '') === '/') {
                $i = strpos($js, "\n", $i) ?: $len;
                continue;
            }
            if ($c === '/' && ($js[$i + 1] ?? '') === '*') {
                $i = (strpos($js, '*/', $i + 2) ?: $len - 2) + 2;
                continue;
            }
            if ($c === '/' && preg_match('/[=(,:!&|?{};]\s*$/', substr($js, max(0, $i - 20), min(20, $i)))) {
                // A regular expression literal: skip it, it is no UI text.
                $j = $i + 1;
                while ($j < $len && $js[$j] !== '/' && $js[$j] !== "\n") {
                    $j += $js[$j] === '\\' ? 2 : ($js[$j] === '[' ? (strpos($js, ']', $j) ?: $j) - $j + 1 : 1);
                }
                $i = $j + 1;
                continue;
            }
            if ($c === '"' || $c === "'" || $c === $backtick) {
                $j = $i + 1;
                $text = '';
                while ($j < $len && $js[$j] !== $c) {
                    if ($js[$j] === '\\') {
                        $text .= $js[$j + 1] ?? '';
                        $j += 2;
                        continue;
                    }
                    if ($c === $backtick && $js[$j] === '$' && ($js[$j + 1] ?? '') === '{') {
                        $depth = 0;
                        do {
                            $depth += $js[$j] === '{' ? 1 : ($js[$j] === '}' ? -1 : 0);
                            $j++;
                        } while ($j < $len && $depth > 0);
                        $text .= ' ';
                        continue;
                    }
                    $text .= $js[$j];
                    $j++;
                }
                $out[] = ['text' => $text, 'before' => substr($js, max(0, $i - 80), min(80, $i)),
                    'line' => substr_count($js, "\n", 0, $i) + 1];
                $i = $j + 1;
                continue;
            }
            $i++;
        }
        return $out;
    }

    /**
     * Whether a JavaScript literal carries user-facing text: words outside the tags of an HTML
     * fragment, words in a user-facing attribute of the fragment, or words assigned to a
     * user-facing property, attribute or notification.
     *
     * @param string $text Literal text.
     * @param string $before Code before the literal.
     * @return bool
     */
    private static function js_literal_is_ui_text(string $text, string $before): bool {
        $words = '/\p{L}{2,}/u';
        if (strpos($text, '<') !== false && preg_match('/<\/?[a-z][^>]*>?/i', $text)) {
            if (preg_match_all('/\b(?:title|aria-label|placeholder|alt|aria-description)\s*=\s*"([^"]*)"/i', $text, $m)) {
                foreach ($m[1] as $value) {
                    if (preg_match($words, $value)) {
                        return true;
                    }
                }
            }
            $outside = preg_replace('/<[^>]*>?/s', ' ', $text);
            $outside = preg_replace('/^[^<>]*>/s', ' ', $outside);
            $outside = preg_replace('/&[#a-z0-9]+;/i', ' ', $outside);
            return (bool) preg_match($words, $outside);
        }
        $sink = '/(?:\.(?:textContent|innerHTML|innerText|title|placeholder|alt|value)\s*=|'
            . 'setAttribute\(\s*[\'"](?:title|aria-label|placeholder|alt)[\'"]\s*,|'
            . '(?:addNotification|alert|confirm|prompt)\s*\(\s*\{?\s*(?:message\s*:)?|\bmessage\s*:)\s*$/';
        return preg_match($sink, $before) && preg_match($words, $text);
    }

    /**
     * No user-facing literal anywhere in the AMD sources: HTML fragments, attributes, multi-line
     * and composed strings, notifications (#39, re-audit 10.12.2026).
     */
    public function test_amd_sources_have_no_literal_text_in_any_form(): void {
        $found = [];
        foreach (self::roots() as $root) {
            foreach (glob($root . '/amd/src/*.js') as $file) {
                foreach (self::js_literals(file_get_contents($file)) as $literal) {
                    if (self::js_literal_is_ui_text($literal['text'], $literal['before'])) {
                        $found[] = basename($file) . ':' . $literal['line'] . ': ' . trim($literal['text']);
                    }
                }
            }
        }
        $this->assertSame([], $found, 'User-facing literal text in AMD sources');
    }

    /**
     * Template attributes shown to users (title, aria-label, placeholder, alt, data-lbl-*, value of
     * buttons) and inline scripts hold no literal words either.
     */
    public function test_template_attributes_and_inline_js_have_no_literal_text(): void {
        $found = [];
        foreach (self::roots() as $root) {
            foreach (self::templates($root) as $file) {
                $text = preg_replace('/\{\{!.*?\}\}/s', ' ', file_get_contents($file));
                $pattern = '/\s(title|aria-label|aria-description|placeholder|alt|data-lbl-[a-z-]+|data-label-[a-z-]+|'
                    . 'data-err-[a-z-]+|data-msg-[a-z-]+)\s*=\s*"([^"]*)"/i';
                if (preg_match_all($pattern, $text, $m, PREG_SET_ORDER)) {
                    foreach ($m as [, $attr, $value]) {
                        $value = preg_replace('/\{\{#(str|cleanstr|pix)\}\}.*?\{\{\/\1\}\}/s', ' ', $value);
                        $value = preg_replace('/\{\{\{?.*?\}?\}\}/s', ' ', $value);
                        if (preg_match('/\p{L}{2,}/u', $value)) {
                            $found[] = basename($file) . ": $attr=\"$value\"";
                        }
                    }
                }
                if (preg_match_all('/\{\{#js\}\}(.*?)\{\{\/js\}\}/s', $text, $js)) {
                    foreach ($js[1] as $source) {
                        foreach (self::js_literals($source) as $literal) {
                            if (self::js_literal_is_ui_text($literal['text'], $literal['before'])) {
                                $found[] = basename($file) . ' (js): ' . trim($literal['text']);
                            }
                        }
                    }
                }
            }
        }
        $this->assertSame([], $found, 'Literal text in template attributes or inline scripts');
    }

    /**
     * The scanner finds every form named in the re-audit and ignores class lists and selectors
     * (self-test, so a silent scanner cannot pass the checks above).
     */
    public function test_scanner_finds_known_forms(): void {
        $js = <<<'JS'
            el.textContent = 'Saved';
            html += '<strong class="small">' + n + ' Datumsangaben gefunden</strong>';
            html += '<button title="Close dialog" class="btn"></button>';
            var t = `<div class="alert">
                Multi line text
            </div>`;
            Notification.addNotification({message: 'Failed to load', type: 'error'});
            btn.setAttribute('aria-label', 'Open');
            var ok1 = 'btn btn-sm btn-outline-secondary';
            var ok2 = '[data-region="local_coursectrl-days"] li';
            var ok3 = '<div class="spinner-border" role="status"></div>';
            var ok4 = '<span title="' + label + '">' + escHtml(value) + '</span>';
            var re = /<[^>]+>/g; // '<b>Not a literal</b>'
            JS;
        $found = [];
        foreach (self::js_literals($js) as $literal) {
            if (self::js_literal_is_ui_text($literal['text'], $literal['before'])) {
                $found[] = $literal['line'];
            }
        }
        $this->assertSame([1, 2, 3, 4, 7, 8], $found);
    }

    /**
     * Prose literals of a JavaScript source wherever they stand: a text kept in a variable, an array
     * or an object reaches the page as surely as one assigned directly.
     *
     * @param string $js Source.
     * @return array[] See js_literals().
     */
    private static function js_prose(string $js): array {
        return array_values(array_filter(self::js_literals($js), function (array $literal): bool {
            $text = trim(preg_replace('/<[^>]*>?/s', ' ', $literal['text']));
            // Words after one another, starting like a sentence or label; class lists and selectors do not.
            return preg_match('/^\p{Lu}[\p{L}\-]*[ ]+\p{L}/u', $text)
                && !preg_match('/(?:Error|console\.\w+)\(\s*$/', $literal['before']);
        }));
    }

    /**
     * No indirect user-facing literal in the AMD sources (#39).
     */
    public function test_amd_sources_have_no_indirect_text(): void {
        $found = [];
        foreach (self::roots() as $root) {
            foreach (glob($root . '/amd/src/*.js') as $file) {
                foreach (self::js_prose(file_get_contents($file)) as $literal) {
                    $found[] = basename($file) . ':' . $literal['line'] . ': ' . trim($literal['text']);
                }
            }
        }
        $this->assertSame([], $found, 'Indirect user-facing text in AMD sources');
        $js = "var msg = 'Nothing selected yet';\nvar map = {a: 'btn btn-sm', b: 'Please wait'};\n"
            . "throw new Error('Never shown here');\nvar s = 'Saved';";
        $this->assertSame([1, 2], array_column(self::js_prose($js), 'line'));
    }

    /**
     * Prose in a PHP source that can reach a page: inline HTML and string literals with words after
     * one another, except arguments of calls whose text is for developers or administrators' logs.
     *
     * @param string $php Source.
     * @return string[] "line: text".
     */
    private static function php_prose(string $php): array {
        $internal = ['debugging', 'mtrace', 'error_log', 'header', 'external_value', 'external_single_structure',
            'external_multiple_structure', 'external_function_parameters', 'coding_exception', 'moodle_exception',
            'invalid_parameter_exception', 'invalidargumentexception', 'runtimeexception', 'unexpectedvalueexception',
            'get_records_sql', 'get_record_sql', 'get_recordset_sql', 'get_field_sql', 'count_records_sql',
            'record_exists_sql', 'execute', 'get_fieldset_sql', 'get_records_select', 'delete_records_select'];
        $tokens = token_get_all($php);
        $calls = [];
        $name = '';
        $line = 1;
        $found = [];
        foreach ($tokens as $token) {
            [$id, $text] = is_array($token) ? $token : [null, $token];
            $line = is_array($token) ? $token[2] : $line;
            if ($id === T_WHITESPACE || $id === T_COMMENT || $id === T_DOC_COMMENT) {
                continue;
            }
            if ($text === '(' || $text === '[' || $text === '{' || $id === T_CURLY_OPEN) {
                $calls[] = $text === '(' ? strtolower(ltrim(strrchr('\\' . $name, '\\'), '\\')) : '';
            } else if ($text === ')' || $text === ']' || $text === '}') {
                array_pop($calls);
            }
            $name = in_array($id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) ? $text : '';
            if ($id === T_INLINE_HTML) {
                $prose = (bool) preg_match('/\p{L}{2,}/u', strip_tags($text));
            } else if ($id === T_CONSTANT_ENCAPSED_STRING || $id === T_ENCAPSED_AND_WHITESPACE) {
                $prose = preg_match('/\p{L}{2,}[ ]+(?:\p{L}[ ]+)*\p{L}{2,}/u', strip_tags(stripcslashes($text)))
                    // Class lists.
                    && !preg_match('/^.[a-z0-9 :]*[\-_][a-z0-9_: \-]*.$/', $text)
                    && !array_intersect($internal, $calls)
                    && !preg_match('/\w+ = [:?0]|\b(SELECT|FROM|WHERE|JOIN|GROUP BY|ORDER BY|ASC|DESC|IS NOT NULL)\b/', $text);
            } else {
                $prose = false;
            }
            if ($prose) {
                $found[] = $line . ': ' . trim($text);
            }
        }
        return $found;
    }

    /**
     * No literal text in PHP that builds pages, AJAX answers, notifications or findings (#39).
     *
     * Left out on purpose: event descriptions (English by Moodle convention, core logs do the same),
     * scheduled task output and web service documentation.
     */
    public function test_php_output_has_no_literal_text(): void {
        $found = [];
        foreach (self::roots() as $root) {
            $files = glob($root . '/*.php');
            if (is_dir($root . '/classes')) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/classes')) as $file) {
                    if (preg_match('/\.php$/', (string) $file) && !preg_match('#/classes/(event|task)/#', (string) $file)) {
                        $files[] = (string) $file;
                    }
                }
            }
            foreach ($files as $file) {
                foreach (self::php_prose(file_get_contents($file)) as $text) {
                    $found[] = basename($root) . '/' . basename($file) . ':' . $text;
                }
            }
        }
        $this->assertSame([], $found, 'Literal text in PHP output');

        $php = "<?php\necho 'Nothing to show';\n\$row = ['label' => \"No date for {\$name}\"];\n"
            . "debugging('Not for users');\nthrow new \\coding_exception('Not for users');\n"
            . "\$c = 'btn-sm local_coursectrl';\nhtml_writer::tag('p', 'Choose a date');\n?>\n<p>Hello</p>";
        $this->assertSame([2, 3, 7, 9], array_map('intval', self::php_prose($php)));
    }

    /**
     * A straight quotation mark in a text would end the attribute the text stands in.
     */
    public function test_texts_in_attributes_have_no_straight_quotes(): void {
        global $CFG;
        $found = [];
        $checked = 0;
        foreach (glob($CFG->dirroot . '/local/coursectrl/templates/*.mustache') as $file) {
            preg_match_all(
                '/="[^"<>]*\{\{#str\}\}\s*(\w+)\s*,\s*local_coursectrl/',
                file_get_contents($file),
                $matches
            );
            foreach (array_unique($matches[1]) as $key) {
                $checked++;
                foreach (['en', 'de'] as $lang) {
                    $string = [];
                    include($CFG->dirroot . '/local/coursectrl/lang/' . $lang . '/local_coursectrl.php');
                    if (strpos($string[$key] ?? '', '"') !== false) {
                        $found[] = basename($file) . ': ' . $key . ' (' . $lang . ')';
                    }
                }
            }
        }
        $this->assertGreaterThan(30, $checked);
        $this->assertSame([], $found);
    }
}
