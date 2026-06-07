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
 * CLI script to export a dataflow as JSON given its id.
 *
 * @package    tool_dataflows
 * @copyright  Catalyst IT, 2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_dataflows\dataflow;

// Get the cli options.
list($options, $unrecognised) = cli_get_params(
    [
        'help' => false,
        'id' => null,
        'file' => null,
        'format' => 'yaml',
    ],
    [
        'h' => 'help',
        'i' => 'id',
        'f' => 'file',
        'o' => 'format',
    ]
);

$usage = <<<EOT
Export a dataflow as JSON or YAML given its id.

The output is printed (pretty-printed for JSON) and written to a file named
after the dataflow with the appropriate extension (.json or .yaml).

Usage:
    # php export.php --id=<dataflowid> [--format=json|yaml] [--file=<path>]

Options:
    -h, --help          Print out this help.
    -i, --id=INT        The id of the dataflow to export (required).
    -o, --format=STR    Output format: yaml (default) or json.
    -f, --file=PATH     Override the output file path (default: <flowname>.<ext>).

Examples:
    # php export.php --id=5
    # php export.php --id=5 --format=yaml
    # php export.php --id=5 --file=/tmp/dataflow.json

EOT;

if ($options['help'] || empty($options['id'])) {
    cli_writeln($usage);
    exit(empty($options['id']) && !$options['help'] ? 1 : 0);
}

$id = (int) $options['id'];

if (!$DB->record_exists('tool_dataflows', ['id' => $id])) {
    cli_error("Dataflow with id {$id} not found.");
}

$format = strtolower($options['format']);
if (!in_array($format, ['json', 'yaml'], true)) {
    cli_error("Unsupported format '{$options['format']}'. Use json or yaml.");
}

$dataflow = new dataflow($id);

if ($format === 'yaml') {
    $output = $dataflow->export();
} else {
    $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
    $output = json_encode($dataflow->get_export_data(), $flags);
    if ($output === false) {
        cli_error('Failed to encode dataflow to JSON: ' . json_last_error_msg());
    }
}

// Print to stdout.
cli_writeln($output);

// Build the output file name from the dataflow name unless overridden.
if (!empty($options['file'])) {
    $filepath = $options['file'];
} else {
    $basename = clean_filename($dataflow->name);
    if ($basename === '') {
        $basename = "dataflow_{$id}";
    }
    $filepath = $basename . '.' . $format;
}

if (file_put_contents($filepath, $output) === false) {
    cli_error('Failed to write to file: ' . $filepath);
}
cli_writeln("Dataflow {$id} exported to {$filepath}");

exit(0);
