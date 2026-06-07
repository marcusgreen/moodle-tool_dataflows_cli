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
 * CLI script to import a dataflow from a YAML file.
 *
 * @package    tool_dataflows
 * @copyright  Catalyst IT, 2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('CLI_SCRIPT', true);

require(__DIR__ . '/../../../../config.php');
require_once($CFG->libdir . '/clilib.php');

use tool_dataflows\dataflow;
use Symfony\Component\Yaml\Yaml;

// Get the cli options.
list($options, $unrecognised) = cli_get_params(
    [
        'help' => false,
        'file' => null,
        'force' => false,
    ],
    [
        'h' => 'help',
        'f' => 'file',
        'y' => 'force',
    ]
);

$usage = <<<EOT
Import a dataflow from a YAML file.

If a dataflow with the same name already exists, you are prompted to confirm
before it is overwritten (the existing dataflow and its steps are deleted and
replaced). Use --force to skip the prompt.

Usage:
    # php import.php --file=<path> [--force]

Options:
    -h, --help          Print out this help.
    -f, --file=PATH     Path to the YAML file to import (required).
    -y, --force         Overwrite an existing same-named dataflow without prompting.

Examples:
    # php import.php --file=Course_completion.yaml
    # php import.php --file=/tmp/dataflow.yaml --force

EOT;

if ($options['help'] || empty($options['file'])) {
    cli_writeln($usage);
    exit(empty($options['file']) && !$options['help'] ? 1 : 0);
}

$file = $options['file'];

// A boolean true means --file was passed with no value (e.g. "--file" instead of "--file=PATH").
if ($file === true || $file === '1' || trim((string) $file) === '') {
    cli_error("No file path given. Use --file=PATH (note the '='), e.g. --file=Course_completion.yaml");
}

if (!file_exists($file)) {
    $abs = realpath($file) ?: $file;
    cli_error("File not found: '{$file}' (looked for '{$abs}', current dir: " . getcwd() . "). " .
        "Pass an absolute path or one relative to the current directory.");
}

if (is_dir($file)) {
    cli_error("Path is a directory, not a file: '{$file}'. Provide a path to a YAML file.");
}

if (!is_readable($file)) {
    cli_error("File is not readable (check permissions): '" . (realpath($file) ?: $file) . "'.");
}

$filecontent = file_get_contents($file);
if ($filecontent === false) {
    cli_error("Failed to read file: {$file}");
}

try {
    $yaml = Yaml::parse($filecontent);
} catch (\Exception $e) {
    cli_error('Failed to parse YAML: ' . $e->getMessage());
}

if (!is_array($yaml)) {
    cli_error('Parsed YAML is not a valid dataflow definition.');
}

$name = $yaml['name'] ?? '';
if ($name === '') {
    cli_error('The YAML file does not define a dataflow name.');
}

// Check for existing dataflows with the same name (potential overwrite).
$existing = $DB->get_records('tool_dataflows', ['name' => $name], 'id', 'id');
if (!empty($existing)) {
    $ids = implode(', ', array_keys($existing));
    $count = count($existing);
    if (!$options['force']) {
        cli_writeln("A dataflow named '{$name}' already exists (id: {$ids}).");
        $answer = cli_input(
            "Overwrite it? This deletes the existing dataflow and its steps. Type 'y' to confirm, 'n' to abort",
            'n',
            ['y', 'n']
        );
        if ($answer !== 'y') {
            cli_writeln('Import aborted. No changes made.');
            exit(0);
        }
    }
    // Delete the existing same-named dataflow(s) along with their steps.
    foreach (array_keys($existing) as $existingid) {
        (new dataflow($existingid))->delete();
    }
    cli_writeln("Deleted {$count} existing dataflow(s) named '{$name}'.");
}

$dataflow = new dataflow(0, (object) ['userid' => get_admin()->id]);

try {
    $dataflow->import($yaml);
} catch (\Exception $e) {
    $detail = isset($e->debuginfo) ? PHP_EOL . $e->debuginfo : '';
    cli_error('Failed to import dataflow: ' . $e->getMessage() . $detail);
}

cli_writeln("Dataflow imported successfully (id: {$dataflow->id}, name: {$dataflow->name})");

exit(0);
