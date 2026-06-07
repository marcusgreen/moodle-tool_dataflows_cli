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
 * Lightweight HTTP listener for testing tool_dataflows connector_curl steps.
 *
 * Accepts incoming HTTP requests (e.g. the POST sent by a dataflow's curl step),
 * writes the request body to a file and replies with a 200 JSON response. This is
 * a local development/testing aid only - it is NOT a production web server.
 *
 * It is intentionally standalone (does not bootstrap Moodle) so it can be run as
 * a long-lived process alongside the site.
 *
 * @package    tool_dataflows
 * @copyright  Catalyst IT, 2026
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// CLI only.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

// Parse simple --key=value / --flag options (no Moodle clilib, runs standalone).
$opts = [
    'host' => '127.0.0.1',
    'port' => 8088,
    'dir' => getcwd(),
    'single' => false,
    'help' => false,
];
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([a-z]+)(?:=(.*))?$/', $arg, $m)) {
        $key = $m[1];
        $val = $m[2] ?? true;
        if (array_key_exists($key, $opts)) {
            $opts[$key] = $val;
        }
    }
}

$usage = <<<EOT
HTTP listener for testing tool_dataflows curl steps.

Listens on a port and writes the body of each incoming request to a timestamped
file, then replies 200 with a small JSON acknowledgement.

Usage:
    php listen.php [--host=HOST] [--port=PORT] [--dir=PATH] [--single]

Options:
    --help         Print this help.
    --host=HOST    Interface to bind. Default: 127.0.0.1 (localhost only).
    --port=PORT    Port to listen on. Default: 8088.
    --dir=PATH     Directory to write captured request files. Default: current dir.
    --single       Handle one request then exit (useful for a single test).

Example:
    php listen.php --port=8088 --dir=/tmp/dataflow-capture

Then point the dataflow's curl step at:
    http://127.0.0.1:8088/

Stop with Ctrl+C.

EOT;

if ($opts['help'] === true) {
    fwrite(STDOUT, $usage);
    exit(0);
}

$host = $opts['host'];
$port = (int) $opts['port'];
$dir = rtrim((string) $opts['dir'], DIRECTORY_SEPARATOR);
$single = ($opts['single'] === true || $opts['single'] === '1');

if ($port < 1 || $port > 65535) {
    fwrite(STDERR, "Invalid port: {$opts['port']}\n");
    exit(1);
}
if (!is_dir($dir)) {
    if (!mkdir($dir, 0777, true) && !is_dir($dir)) {
        fwrite(STDERR, "Cannot create output directory: {$dir}\n");
        exit(1);
    }
}
if (!is_writable($dir)) {
    fwrite(STDERR, "Output directory is not writable: {$dir}\n");
    exit(1);
}

$errno = 0;
$errstr = '';
$server = @stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Failed to bind {$host}:{$port} - {$errstr} ({$errno})\n");
    exit(1);
}

fwrite(STDOUT, "Listening on http://{$host}:{$port}/  (writing to {$dir})\n");
fwrite(STDOUT, "Press Ctrl+C to stop.\n");

$running = true;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $stop = function () use (&$running) {
        $running = false;
    };
    pcntl_signal(SIGINT, $stop);
    pcntl_signal(SIGTERM, $stop);
}

while ($running) {
    $conn = @stream_socket_accept($server, 1); // 1s timeout so signals are handled.
    if ($conn === false) {
        continue; // Timeout or interrupted; loop and re-check $running.
    }

    $peer = stream_socket_get_name($conn, true);
    $raw = read_http_request($conn);

    // Split headers and body on the first blank line.
    $split = preg_split("/\r?\n\r?\n/", $raw, 2);
    $headerblock = $split[0] ?? '';
    $body = $split[1] ?? '';

    // First line, e.g. "POST / HTTP/1.1".
    $requestline = strtok($headerblock, "\n");
    $requestline = trim((string) $requestline);

    // Write the captured request to a timestamped file.
    $timestamp = date('Ymd_His') . '_' . substr((string) microtime(), 2, 4);
    $filename = $dir . DIRECTORY_SEPARATOR . "request_{$timestamp}.txt";
    $record = "# Received: " . date('c') . "\n"
        . "# From: {$peer}\n"
        . "# Request: {$requestline}\n"
        . "# ---- headers ----\n{$headerblock}\n"
        . "# ---- body ----\n{$body}\n";
    file_put_contents($filename, $record);

    // Also write just the body to a .body file if there is one (handy for JSON).
    if ($body !== '') {
        file_put_contents($dir . DIRECTORY_SEPARATOR . "request_{$timestamp}.body", $body);
    }

    fwrite(STDOUT, date('H:i:s') . "  {$requestline}  from {$peer}  -> {$filename}\n");

    // Reply 200 with a small JSON acknowledgement.
    $payload = json_encode([
        'status' => 'ok',
        'received' => date('c'),
        'bytes' => strlen($body),
        'saved' => basename($filename),
    ]);
    $response = "HTTP/1.1 200 OK\r\n"
        . "Content-Type: application/json\r\n"
        . "Content-Length: " . strlen($payload) . "\r\n"
        . "Connection: close\r\n"
        . "\r\n"
        . $payload;
    fwrite($conn, $response);
    fclose($conn);

    if ($single) {
        break;
    }
}

fclose($server);
fwrite(STDOUT, "\nStopped.\n");
exit(0);

/**
 * Read a single HTTP request from a connection, honouring Content-Length.
 *
 * @param resource $conn The accepted socket connection.
 * @return string The full raw request (headers + body).
 */
function read_http_request($conn): string {
    stream_set_timeout($conn, 5);
    $data = '';

    // Read until we have the end of the headers.
    while (strpos($data, "\r\n\r\n") === false && strpos($data, "\n\n") === false) {
        $chunk = fread($conn, 8192);
        if ($chunk === '' || $chunk === false) {
            return $data;
        }
        $data .= $chunk;
        $meta = stream_get_meta_data($conn);
        if (!empty($meta['timed_out'])) {
            return $data;
        }
    }

    // Determine how much body to read from Content-Length.
    $contentlength = 0;
    if (preg_match('/Content-Length:\s*(\d+)/i', $data, $m)) {
        $contentlength = (int) $m[1];
    }

    $split = preg_split("/\r?\n\r?\n/", $data, 2);
    $bodysofar = $split[1] ?? '';
    $remaining = $contentlength - strlen($bodysofar);

    while ($remaining > 0) {
        $chunk = fread($conn, min(8192, $remaining));
        if ($chunk === '' || $chunk === false) {
            break;
        }
        $data .= $chunk;
        $remaining -= strlen($chunk);
        $meta = stream_get_meta_data($conn);
        if (!empty($meta['timed_out'])) {
            break;
        }
    }

    return $data;
}
