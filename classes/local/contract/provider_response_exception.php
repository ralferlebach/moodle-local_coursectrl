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

namespace local_coursectrl\local\contract;

/**
 * A calendar provider answer that could not be used (Local #76, AK1).
 *
 * Carries the failure class as error code (calendarprovider_http, calendarprovider_timeout,
 * calendarprovider_network, calendarprovider_json) and a short, secret-free detail such as
 * "HTTP 500" or "cURL 28". It never holds the URL, the response body or a query string.
 *
 * @package    local_coursectrl
 * @copyright  2026 Ralf Erlebach
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class provider_response_exception extends \moodle_exception {
    /** @var string Secret-free detail, e.g. "HTTP 500". */
    public readonly string $detail;

    /**
     * Constructor.
     *
     * @param string $errorcode One of the calendarprovider_* codes.
     * @param string $detail Secret-free detail.
     */
    public function __construct(string $errorcode, string $detail) {
        $this->detail = $detail;
        parent::__construct($errorcode, 'local_coursectrl', '', $detail);
    }
}
