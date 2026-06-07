# tool_dataflows CLI scripts

Command-line tools for exporting and importing dataflows, plus a test HTTP
listener. Run them with the PHP CLI from any directory; paths below assume you
are inside this `cli/` folder.

Both scripts run as `CLI_SCRIPT` and act with administrator privileges. They do
**not** perform an interactive Moodle login or check the
`tool/dataflows:managedataflows` capability — shell access to the server is the
access control. Restrict who can run them accordingly.

## export.php

Export a dataflow as YAML or JSON, given its id. The output is printed to stdout
(JSON is pretty-printed) **and** written to a file named after the dataflow with
the matching extension. The default format is YAML.

### Usage

```
php export.php --id=<dataflowid> [--format=json|yaml] [--file=<path>]
```

### Options

| Short | Long          | Description                                                       |
|-------|---------------|-------------------------------------------------------------------|
| `-h`  | `--help`      | Print help and exit.                                              |
| `-i`  | `--id=INT`    | Id of the dataflow to export. **Required.**                       |
| `-o`  | `--format=STR`| Output format: `yaml` (default) or `json`.                       |
| `-f`  | `--file=PATH` | Override the output file path. Default: `<flowname>.<ext>`.       |

The default file name comes from `clean_filename($dataflow->name)`; if that is
empty it falls back to `dataflow_<id>`.

### Examples

```
# YAML to stdout and ./<flowname>.yaml (default format)
php export.php --id=13

# Pretty JSON instead
php export.php --id=13 --format=json

# Write to a specific path
php export.php --id=13 --file=/tmp/dataflow.yaml
```

## import.php

Import a dataflow from a YAML file. If a dataflow with the same `name` already
exists, you are prompted to confirm before it is overwritten — the existing
dataflow and all of its steps are deleted and replaced. Use `--force` to skip
the prompt (e.g. for automated runs).

The imported dataflow is owned by the site administrator (CLI has no logged-in
user).

### Usage

```
php import.php --file=<path> [--force]
```

### Options

| Short | Long          | Description                                                        |
|-------|---------------|-------------------------------------------------------------------|
| `-h`  | `--help`      | Print help and exit.                                              |
| `-f`  | `--file=PATH` | Path to the YAML file to import. **Required.**                    |
| `-y`  | `--force`     | Overwrite an existing same-named dataflow without prompting.      |

### Behaviour on name collision

- No same-named flow: a new dataflow is created.
- Same-named flow exists, no `--force`: prompts `y`/`n` (default `n`). `n` or
  empty aborts with no changes; `y` deletes the existing flow(s) then imports.
- Same-named flow exists, with `--force`: deletes the existing flow(s) and
  imports without prompting.

### Examples

```
# Import, prompting if it would overwrite
php import.php --file=Course_completion.yaml

# Import non-interactively, overwriting any same-named flow
php import.php --file=/tmp/dataflow.yaml --force
```

## listen.php

A lightweight HTTP listener for **testing** a dataflow's `connector_curl` step.
It binds a port, writes the body of each incoming request to a timestamped file,
and replies `200` with a small JSON acknowledgement. Use it as the target of a
curl step so you can confirm what the flow actually sends.

This script is **standalone** — it does not bootstrap Moodle — so it can run as a
long-lived process alongside the site. It is a development/test aid only, **not**
a production web server (no TLS, no authentication).

### Usage

```
php listen.php [--host=HOST] [--port=PORT] [--dir=PATH] [--single]
```

### Options

| Long          | Description                                                          |
|---------------|--------------------------------------------------------------------|
| `--help`      | Print help and exit.                                               |
| `--host=HOST` | Interface to bind. Default: `127.0.0.1` (localhost only).          |
| `--port=PORT` | Port to listen on. Default: `8088`.                               |
| `--dir=PATH`  | Directory for captured request files. Default: current dir (created if missing). |
| `--single`    | Handle one request then exit (useful for a single test).          |

Note: options use `--key=value` and are parsed by the script itself (this script
does not use Moodle's clilib).

### Captured files

For each request, two files are written to `--dir`:

- `request_<timestamp>.txt` — full capture: receive time, peer address, request
  line, headers and body.
- `request_<timestamp>.body` — the request body only (e.g. the JSON payload),
  written only when a body is present.

### Example

```
# Terminal 1 — start the receiver
php listen.php --port=8088 --dir=/tmp/dataflow-capture

# Point the dataflow's curl step at it, e.g. in the flow vars:
#   external_api_url: 'http://127.0.0.1:8088/'
```

Then trigger the flow (e.g. complete a course for the `Course_completion` flow);
the POSTed payload lands in `/tmp/dataflow-capture/`. Stop the listener with
Ctrl+C.

### Security

`--host` defaults to `127.0.0.1`, so the listener is reachable only from the same
host. Binding `--host=0.0.0.0` exposes it on the network — avoid that unless you
intend it. There is no TLS or authentication; do not use this script for anything
beyond local testing.

## Round-trip

`export.php` and `import.php` use the same data format as the web
export/import pages (`export.php` / `import.php` in the plugin root), so files
move freely between CLI and UI. Export a flow, edit the YAML, import it back:

```
php export.php --id=13 --format=yaml
php import.php --file=<flowname>.yaml
```

## Notes

- Exit codes: `0` on success, non-zero on error (`cli_error`) or when required
  arguments are missing.
- `import.php` accepts YAML only. To re-import a JSON export, convert it to YAML
  first, or re-export with `--format=yaml`.
- Secrets (API tokens, passwords) embedded in a flow's config are written in
  clear text by `export.php`. Handle exported files accordingly.
