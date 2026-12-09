# php86scan

Find the places in a PHP code base that **break or are deprecated on PHP 8.6**,
and, only if you confirm, fix them with **minimal changes**.

It combines three tools:

| Tool | Role |
|------|------|
| [PHP_CodeSniffer](https://github.com/PHPCSStandards/PHP_CodeSniffer) 4 + [PHPCompatibility](https://github.com/PHPCompatibility/PHPCompatibility) 10 | Broad detection: removed/deprecated functions, constants, ini directives, syntax, changed defaults, reserved names, … (`testVersion <from>-8.6`) |
| [Rector](https://getrector.com) 2.9 | Precise detection and the actual fixes, using a **curated** rule list (see below) |

Results from both tools are merged into one report, one entry per file and line.

## What the tool does and does not do

* **Default is read-only.** `scan` never changes a file.
* `fix` shows the exact diff and asks before writing anything.
* Fixes are limited to code that breaks or emits a deprecation on PHP 8.6.
  **There is no reformatting and no modernization**: no `str_contains()`, `match`,
  promoted or readonly properties, arrow functions, `clamp()`, `#[Override]`,
  short arrays, etc. That's why Rector's stock `php86` / `UP_TO_PHP_86` sets are
  **not** used: they mix deprecation fixes with modernization. Instead,
  [`config/rules.php`](config/rules.php) lists every allowed rule explicitly.
* The rest of every file stays byte-for-byte identical. Rector reprints whole nodes
  in some cases (e.g. a `while (… each(…))` loop becomes `foreach`), so `fix` doesn't
  let Rector write files. It minimizes each change against the original instead:
  unchanged lines keep their exact bytes, blank lines stay, and new lines get the
  file's own indentation (tabs or spaces) and line endings (LF or CRLF).
* A rule is only applied when its rewrite behaves the same as the original code.
  Anything else (e.g. `money_format()`, reversed `implode()` arguments,
  optional-before-required parameters, `jpeg2wbmp()`) is reported as needing a
  manual fix.
* Fixes are not applied if the fixed code would not run on the PHP version you use
  today (`--from`). For example, `PDO::MYSQL_ATTR_*` → `Pdo\Mysql::ATTR_*` needs 8.4,
  and dropping `setAccessible()` needs 8.1.

## Installation

### PHAR (recommended)

```bash
curl -LO https://github.com/esurov/php86scanner/raw/main/dist/php86scan.phar
chmod +x php86scan.phar
./php86scan.phar --help
```

The PHAR needs **PHP ≥ 8.1** to *run*; the code you scan can target any version.
On first start it unpacks itself (≈ 55 MB) into `~/.cache/php86scan/<hash>/`.
Override this location with `PHP86SCAN_HOME`. The unpacking is needed because Rector
(PHPStan) and PHPCS cannot run from inside a PHAR.

### From source

```bash
git clone git@github.com:esurov/php86scanner.git
cd php86scanner
composer install
bin/php86scan --help
```

## Usage

```bash
# 1. Find problems (read-only). Tell it which PHP version the code runs on today.
php86scan scan --from=7.4 src/ lib/

# Only errors and deprecations; hide the "review" notes (see below)
php86scan scan --from=8.1 --min-severity=deprecated src/

# Machine-readable report, e.g. for CI
php86scan scan --from=8.1 --format=json --output=php86-report.json src/

# 2. Preview the minimal automatic fixes, confirm, apply
php86scan fix --from=8.1 src/

# Non-interactive (CI / scripts)
php86scan fix --from=8.1 --yes src/

# Which Rector rules are used, since when, and whether they are auto-fixed
php86scan rules
```

Run it from the project root and set `--from` correctly. It decides which findings
apply: e.g. with `--from=8.0` a non-string `strpos()` needle or a PHP 4 constructor
is not reported, because the code already has the PHP 8 behaviour.

If the scanned project has a `vendor/` directory, Rector uses Composer's
classmap/PSR-4 tables for type information. It never includes the project's
`vendor/autoload.php`, so it works even when the dependencies were installed for a
newer PHP than the one running the scan, and no project bootstrap code runs.
`vendor/`, `node_modules/` and a custom Composer `vendor-dir` (e.g. `packages/`)
are always skipped, even when you scan `.`.

### Example output

```
src/Legacy.php
      6  BREAKS      Declaration of a PHP4 style class constructor is deprecated since PHP 7.0 and removed since PHP 8.0
     13  BREAKS      Curly brace syntax for accessing array elements and string offsets has been deprecated in PHP 7.4 and removed in PHP 8.0. Found: $str{0}
                    -> auto-fix: CurlyToSquareBracketArrayStringRector
     15  DEPRECATED  Function is_integer() is deprecated since PHP 8.6; Use is_int() instead
                    -> auto-fix: RenameFunctionRector
     20  BREAKS      Function utf8_encode() is deprecated since PHP 8.2; Use mb_convert_encoding(), UConverter::transcode() or iconv instead
                    Passing the $glue and $pieces parameters in reverse order to implode has been deprecated since PHP 7.4 and is removed since PHP 8.0; ...
                    -> auto-fix: Utf8DecodeEncodeToMbConvertEncodingRector
     33  DEPRECATED  Function curl_close() is deprecated since PHP 8.5
                    -> no auto-fix (RemoveFuncCallRector): fix needs PHP >= 8.0, project runs on 7.4 (use --from to change)
     36  BREAKS      Function money_format() is deprecated since PHP 7.4 and removed since PHP 8.0; ...
                    -> no auto-fix (MoneyFormatToNumberFormatRector): rewrite is not behaviour-preserving, fix manually

15 location(s) in 1 file(s): 8 break on 8.6, 0 already broken on 7.4 (dead code or latent bug), 7 deprecated, 0 to review.
```

The PHPCompatibility messages describe the problems. An `-> auto-fix` line means
`fix` will rewrite *that part* of the line. Other messages on the same line (like the
`implode()` one above) still need a manual fix. After applying, `fix` re-scans and
lists exactly what remains.

### Rules that are report-only

Some issues are detected by Rector, but its rewrite is unsafe, so `fix` leaves them
for a human (`php86scan rules` shows `manual`). Examples:
* a non-string `strpos()` needle: only a problem if the value really is an int, so
  it's reported as REVIEW instead of adding `(string)` casts everywhere;
* `parent::__construct()` where the parent only has a PHP 4 constructor: the fix is
  to rename the parent's constructor (which `fix` does), never to delete the call;
* `$a[key]` bare words: Rector would produce `$a[\KEY]`, but the fix is `$a['key']`;
* `money_format()`: `number_format()` isn't locale-aware.

### Severities

| Label | Meaning |
|-------|---------|
| `BREAKS` | Works on your current version (`--from`) but fails on 8.6: parse error, `Error`, missing function, or silently different behaviour |
| `BROKEN NOW` | Removed **before** your current version (e.g. `mysql_*`, `ereg()` or `$s{0}` while you run 8.2). This code already fails today, so it is dead code or a latent bug, not an upgrade problem. Worth cleaning up, but separate from the 8.6 work. |
| `DEPRECATED` | Still works on 8.6 but emits `E_DEPRECATED`, and will break in a future version |
| `REVIEW` | Runs, but the behaviour changed. Example: `trim()` without `$characters` also strips `\f` on 8.6, and `htmlentities()` default flags changed. Hide with `--min-severity=deprecated`. |

### Options

| Option | Description |
|--------|-------------|
| `--from=X.Y` | PHP version the code runs on **today** (default `7.4`). Sets the PHPCompatibility range `X.Y-8.6` and blocks fixes that wouldn't run on `X.Y`. |
| `--format=text\|json` | Report format for `scan` |
| `--output=FILE` | Write the report to a file |
| `--exclude=A,B` | Skip directories/patterns, e.g. `--exclude=api/cache,public/db999` (generated code, bundled third-party tools). `vendor/`, `node_modules/` and the Composer `vendor-dir` are always skipped. |
| `--min-severity=changed\|deprecated\|broken-now\|error` | Hide findings below this level (default: show all) |
| `--fail-on=changed\|deprecated\|broken-now\|error\|never` | Exit code 1 if a finding at or above this level exists (default `deprecated`) |
| `--include-null-args` | Also detect/fix `null` passed to non-nullable string parameters of internal functions (8.1 deprecation). Heuristic and noisy, so off by default. |
| `--no-phpcs` / `--no-rector` | Skip one of the engines |
| `-v`, `--verbose` | Show which sniff/rule reported each finding |
| `-y`, `--yes` | `fix`: apply without asking |
| `--no-color` | Plain output (also honours `NO_COLOR`) |

Exit codes: `0` clean · `1` findings at or above `--fail-on` · `2` tool error · `3` fix aborted.

## How `fix` works

1. Runs Rector in dry-run mode with only the fix-safe rules, reduces its output to
   the minimal line changes (see above), and prints that diff. The preview is exactly
   what will be written.
2. Warns if the paths have uncommitted git changes or are not in a git repository.
   **Commit first** so the fix can be reviewed with `git diff` and reverted.
3. Asks `Apply these changes? [y/N]`. Without a TTY it requires `--yes`.
4. Writes the changes and runs `php -l` on every changed file.

   **PHP 4 constructors:** when `class Foo { function Foo() }` becomes
   `__construct()`, every other call by name (`$this->Foo()`, `parent::Foo()`,
   `Foo::Foo()`, e.g. in a child class that already has `__construct()`) would become
   a fatal error. Rector only rewrites such calls inside constructors it converts
   itself, so `fix` finds the rest with the PHP tokenizer (comments and strings are
   ignored) and rewrites them to `\Foo::__construct(...)`. They're shown in the
   preview too.
5. Repeats steps 1–4 until nothing changes (at most 5 rounds). Some fixes only become
   possible after others, e.g. a class with `$str{0}` cannot be analysed until that
   syntax is fixed.
6. Re-scans and prints everything that still needs a manual fix.


## CI example (GitHub Actions)

```yaml
- name: PHP 8.6 compatibility
  run: |
    curl -sLO https://github.com/esurov/php86scanner/raw/main/dist/php86scan.phar
    php php86scan.phar scan --from=8.2 --min-severity=deprecated --no-color src/
```

## Limits

Static analysis can't see everything. Run your test suite on PHP 8.6 with
`error_reporting=E_ALL` as well. Typical blind spots:

* Values only known at runtime: `null` passed to internal functions (see
  `--include-null-args`), non-numeric strings in arithmetic, dynamic function names.
* Behaviour changes in extensions or the engine that don't show up as a call pattern.
* Code that Rector cannot load (missing autoloading). Make sure `composer install`
  was run in the scanned project.

## Development

```bash
composer install
bin/php86scan scan tests/fixtures/legacy      # fixture with known problems

# Build the PHAR (dist/php86scan.phar)
composer install --no-dev --optimize-autoloader
php -d phar.readonly=0 build/build-phar.php
```

Adding or removing a fix rule means editing [`config/rules.php`](config/rules.php).
Each entry records the PHP version that introduced the problem, its severity, and the
minimum PHP version the rewritten code needs.
