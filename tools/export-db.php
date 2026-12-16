<?php
/**
 * Portable WordPress database exporter.
 *
 * Deploy this single file to the production server, next to wp-config.php
 * (or next to wp-content/ — WordPress also keeps wp-config.php one level above).
 * It reads DB_* constants from wp-config.php without bootstrapping WordPress, then
 * writes a portable SQL dump (optionally gzipped).
 *
 * !REMOVE THIS FILE AFTER DOWNLOADING THE DB DUMP!
 *
 * Recommended (CLI, no web access):
 *   php export-db.php
 *   php export-db.php --wp-config=./ --output=/dump.sql.gz
 *
 * Web mode is disabled unless the EXPORT_KEY environment variable is set:
 *   https://example.com/export-db.php?key=SECRET&format=gz
 *   (X-Export-Key header is also accepted.) Delete the file after use.
 *
 * Portable dump features:
 *   - Pure PHP (works without shell access / mysqldump / exec())
 *   - UTF-8 / utf8mb4 output, hex-encoded binary values
 *   - Consistent snapshot for InnoDB tables
 *   - Normalizes collations to utf8mb4_unicode_ci for MySQL 8.4 / MariaDB targets
 *     (override with --collation=... or disable with --preserve-collation)
 *   - Strips DEFINER from views/triggers/routines/events
 *   - Dumps tables, data, views, routines, triggers and events
 */

declare(strict_types=1);

const EXPORT_VERSION = '1.0.0';

final class ExportException extends RuntimeException
{
}

final class EvalUnsupported extends RuntimeException
{
}

final class SqlWriter
{
    /** @var resource|false */
    private $fp;
    /** @var resource|object|null */
    private $deflateContext = null;
    private $closed = false;
    private $target;
    private $isFile = false;
    private $unlinkOnFailure;

    public function __construct(string $target, bool $gzip, bool $unlinkOnFailure = false)
    {
        $this->target = $target;
        $this->unlinkOnFailure = $unlinkOnFailure;

        $isStream = (strpos($target, 'php://') === 0);
        if (!$isStream) {
            $dir = dirname($target);
            if ($dir !== '' && $dir !== '.' && !is_dir($dir)) {
                throw new ExportException("Output directory does not exist: {$dir}");
            }
            $this->isFile = true;
        }

        $fp = @fopen($target, 'wb');
        if ($fp === false) {
            throw new ExportException("Cannot open output for writing: {$target}");
        }
        $this->fp = $fp;

        if ($gzip) {
            if (!function_exists('deflate_init')) {
                @fclose($this->fp);
                $this->closed = true;
                throw new ExportException('The PHP zlib extension is required for gzip output. Use --no-gzip for a plain .sql dump.');
            }
            $ctx = deflate_init(ZLIB_ENCODING_GZIP, array('level' => 6));
            if ($ctx === false) {
                @fclose($this->fp);
                $this->closed = true;
                throw new ExportException('Failed to initialize gzip compression.');
            }
            $this->deflateContext = $ctx;
        }
    }

    public function write(string $data): void
    {
        if ($data === '') {
            return;
        }
        if ($this->deflateContext !== null) {
            $out = deflate_add($this->deflateContext, $data, ZLIB_NO_FLUSH);
            if ($out === false) {
                throw new ExportException('gzip compression failed.');
            }
            $this->writeRaw($out);
            return;
        }
        $this->writeRaw($data);
    }

    private function writeRaw(string $data): void
    {
        $length = strlen($data);
        $offset = 0;
        while ($offset < $length) {
            $written = @fwrite($this->fp, substr($data, $offset));
            if ($written === false || $written === 0) {
                throw new ExportException('Failed writing dump output (disk full or client disconnected?).');
            }
            $offset += $written;
        }
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        try {
            if ($this->deflateContext !== null) {
                $out = deflate_add($this->deflateContext, '', ZLIB_FINISH);
                if ($out === false) {
                    throw new ExportException('Failed finalizing gzip output.');
                }
                $this->writeRaw($out);
                $this->deflateContext = null;
            }
            if (is_resource($this->fp)) {
                @fflush($this->fp);
                @fclose($this->fp);
            }
        } finally {
            $this->closed = true;
        }
    }

    public function abort(): void
    {
        if ($this->closed) {
            return;
        }
        $this->deflateContext = null;
        if (is_resource($this->fp)) {
            @fclose($this->fp);
        }
        $this->closed = true;
        if ($this->isFile && $this->unlinkOnFailure) {
            @unlink($this->target);
        }
    }

    public function __destruct()
    {
        if (!$this->closed) {
            $this->abort();
        }
    }
}

function cli_log(string $message): void
{
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $message . PHP_EOL);
    }
}

function qi(string $identifier): string
{
    return '`' . str_replace('`', '``', $identifier) . '`';
}

/**
 * Parse wp-config.php without executing it.
 *
 * @return array<string, mixed>
 */
function read_wp_config_defines(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        throw new ExportException("wp-config.php is not readable: {$path}");
    }
    $source = file_get_contents($path);
    if ($source === false) {
        throw new ExportException("Failed to read wp-config.php: {$path}");
    }

    $tokens = token_get_all($source);
    $count = count($tokens);
    $defines = array();

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (!is_array($token) || $token[0] !== T_STRING || strtolower($token[1]) !== 'define') {
            continue;
        }

        // Ignore method calls such as $obj->define(...) / Foo::define(...).
        $prev = previous_significant_token($tokens, $i);
        if (is_array($prev) && ($prev[0] === T_OBJECT_OPERATOR || $prev[0] === T_DOUBLE_COLON)) {
            continue;
        }

        $open = next_significant_token_index($tokens, $i + 1);
        if ($open === null || token_text($tokens[$open]) !== '(') {
            continue;
        }

        $collected = collect_call_arguments($tokens, $open + 1);
        if ($collected === null) {
            continue;
        }
        /** @var array<int, array<int, mixed>> $args */
        $args = $collected[0];
        $endIndex = $collected[1];
        if (count($args) < 2) {
            $i = $endIndex;
            continue;
        }

        try {
            $name = evaluate_expression($args[0]);
            if (!is_string($name) || $name === '') {
                $i = $endIndex;
                continue;
            }
            $value = evaluate_expression($args[1]);
            if (is_scalar($value) || $value === null) {
                $defines[$name] = $value;
            }
        } catch (EvalUnsupported $e) {
            // Dynamic/unsupported define expression; skip it.
        }
        $i = $endIndex;
    }

    return $defines;
}

/**
 * @param array<int, mixed> $tokens
 */
function token_text($token): string
{
    return is_array($token) ? $token[1] : (string)$token;
}

/**
 * @param array<int, mixed> $tokens
 */
function is_ignored_token($token): bool
{
    return is_array($token) && in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true);
}

/**
 * @param array<int, mixed> $tokens
 */
function next_significant_token_index(array $tokens, int $start): ?int
{
    $count = count($tokens);
    for ($i = $start; $i < $count; $i++) {
        if (!is_ignored_token($tokens[$i])) {
            return $i;
        }
    }
    return null;
}

/**
 * @param array<int, mixed> $tokens
 * @return mixed
 */
function previous_significant_token(array $tokens, int $index)
{
    for ($i = $index - 1; $i >= 0; $i--) {
        if (!is_ignored_token($tokens[$i])) {
            return $tokens[$i];
        }
    }
    return null;
}

/**
 * Collect comma-separated arguments of a function call.
 *
 * @param array<int, mixed> $tokens
 * @return array{0: array<int, array<int, mixed>>, 1: int}|null [args, closingParenIndex]
 */
function collect_call_arguments(array $tokens, int $start): ?array
{
    $args = array(array());
    $depth = 0;
    $count = count($tokens);

    for ($i = $start; $i < $count; $i++) {
        $token = $tokens[$i];
        if (is_ignored_token($token)) {
            continue;
        }
        $text = token_text($token);

        if ($text === '(' || $text === '[' || $text === '{') {
            $depth++;
            $args[count($args) - 1][] = $token;
            continue;
        }
        if ($text === ')' || $text === ']' || $text === '}') {
            if ($depth === 0 && $text === ')') {
                return array($args, $i);
            }
            $depth--;
            $args[count($args) - 1][] = $token;
            continue;
        }
        if ($text === ',' && $depth === 0) {
            $args[] = array();
            continue;
        }
        $args[count($args) - 1][] = $token;
    }

    return null;
}

/**
 * Evaluate a restricted expression made of string/number literals, concatenation,
 * parentheses, true/false/null and getenv('NAME').
 *
 * @param array<int, mixed> $tokens
 * @return mixed
 */
function evaluate_expression(array $tokens)
{
    $seq = array();
    foreach ($tokens as $token) {
        if (is_ignored_token($token)) {
            continue;
        }
        $seq[] = $token;
    }
    if (count($seq) === 0) {
        throw new EvalUnsupported('Empty expression');
    }
    $pos = 0;
    $value = parse_concat_expression($seq, $pos);
    if ($pos !== count($seq)) {
        throw new EvalUnsupported('Unexpected token in expression');
    }
    return $value;
}

/**
 * @param array<int, mixed> $seq
 * @param int $pos
 * @return mixed
 */
function parse_concat_expression(array $seq, int &$pos)
{
    $value = parse_term_expression($seq, $pos);
    $count = count($seq);
    while ($pos < $count && token_text($seq[$pos]) === '.') {
        $pos++;
        $right = parse_term_expression($seq, $pos);
        $value = php_stringify($value) . php_stringify($right);
    }
    return $value;
}

/**
 * @param mixed $value
 */
function php_stringify($value): string
{
    if ($value === null || $value === false) {
        return '';
    }
    if ($value === true) {
        return '1';
    }
    if (is_string($value) || is_int($value) || is_float($value)) {
        return (string)$value;
    }
    throw new EvalUnsupported('Non-scalar expression');
}

/**
 * @param array<int, mixed> $seq
 * @param int $pos
 * @return mixed
 */
function parse_term_expression(array $seq, int &$pos)
{
    $count = count($seq);
    if ($pos >= $count) {
        throw new EvalUnsupported('Unexpected end of expression');
    }

    $token = $seq[$pos];
    $text = token_text($token);

    if ($text === '(') {
        $pos++;
        $value = parse_concat_expression($seq, $pos);
        if ($pos >= $count || token_text($seq[$pos]) !== ')') {
            throw new EvalUnsupported('Unbalanced parentheses');
        }
        $pos++;
        return $value;
    }

    if (is_array($token)) {
        switch ($token[0]) {
            case T_CONSTANT_ENCAPSED_STRING:
                $pos++;
                return decode_php_string_literal($token[1]);

            case T_LNUMBER:
                $pos++;
                return intval($token[1], 0);

            case T_DNUMBER:
                $pos++;
                return (float)$token[1];

            case T_STRING:
                $name = strtolower($token[1]);
                $pos++;
                if ($name === 'true') {
                    return true;
                }
                if ($name === 'false') {
                    return false;
                }
                if ($name === 'null') {
                    return null;
                }
                if ($pos < $count && token_text($seq[$pos]) === '(') {
                    $pos++;
                    $args = array();
                    if ($pos < $count && token_text($seq[$pos]) === ')') {
                        $pos++;
                    } else {
                        while (true) {
                            $args[] = parse_concat_expression($seq, $pos);
                            if ($pos >= $count) {
                                throw new EvalUnsupported('Unclosed function call');
                            }
                            $next = token_text($seq[$pos]);
                            if ($next === ',') {
                                $pos++;
                                continue;
                            }
                            if ($next === ')') {
                                $pos++;
                                break;
                            }
                            throw new EvalUnsupported('Unexpected token in function call');
                        }
                    }
                    if ($name === 'getenv' && count($args) === 1) {
                        $envName = php_stringify($args[0]);
                        $envValue = getenv($envName);
                        return $envValue === false ? '' : $envValue;
                    }
                    throw new EvalUnsupported("Unsupported function: {$name}");
                }
                throw new EvalUnsupported("Unsupported constant: {$token[1]}");
        }
    }

    throw new EvalUnsupported('Unsupported expression token');
}

function decode_php_string_literal(string $literal): string
{
    if (strlen($literal) < 2) {
        throw new EvalUnsupported('Invalid string literal');
    }
    $quote = $literal[0];
    $inner = substr($literal, 1, -1);
    if ($quote === "'") {
        return str_replace(array('\\\\', "\\'"), array('\\', "'"), $inner);
    }
    if ($quote === '"') {
        return stripcslashes($inner);
    }
    throw new EvalUnsupported('Unsupported string literal syntax');
}

/**
 * @return array{DB_NAME: string, DB_USER: string, DB_PASSWORD: string, DB_HOST: string}
 */
function load_db_config(string $configPath): array
{
    $defines = read_wp_config_defines($configPath);

    $required = array('DB_NAME', 'DB_USER', 'DB_HOST');
    $missing = array();
    foreach ($required as $name) {
        if (!array_key_exists($name, $defines) || (string)$defines[$name] === '') {
            $missing[] = $name;
        }
    }
    if (count($missing) > 0) {
        throw new ExportException(
            'Could not read required database constants from wp-config.php: ' .
            implode(', ', $missing) .
            '. Only literal / concatenated / getenv() define() values are supported.'
        );
    }
    if (!array_key_exists('DB_PASSWORD', $defines)) {
        throw new ExportException('Could not read required database constant from wp-config.php: DB_PASSWORD');
    }

    return array(
        'DB_NAME' => (string)$defines['DB_NAME'],
        'DB_USER' => (string)$defines['DB_USER'],
        'DB_PASSWORD' => (string)$defines['DB_PASSWORD'],
        'DB_HOST' => (string)$defines['DB_HOST'],
    );
}

/**
 * @return array{0: string, 1: int|null, 2: string|null} [host, port, socket]
 */
function parse_db_host(string $rawHost): array
{
    $rawHost = trim($rawHost);
    if ($rawHost === '') {
        return array('localhost', null, null);
    }

    // IPv6 in brackets: [::1] or [::1]:3306
    if (preg_match('/^\[([^]]+)](?::(\d+))?$/', $rawHost, $m)) {
        $port = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : null;
        return array($m[1], $port, null);
    }
    // host:/path/to/socket.sock
    if (preg_match('/^([^:]+):(\/.*)$/', $rawHost, $m)) {
        return array($m[1], null, $m[2]);
    }
    // host:port
    if (preg_match('/^([^:]+):(\d+)$/', $rawHost, $m)) {
        return array($m[1], (int)$m[2], null);
    }
    // Bare hostname / localhost / raw IPv6
    return array($rawHost, null, null);
}

function connect_database(array $config): mysqli
{
    if (!extension_loaded('mysqli')) {
        throw new ExportException('The PHP mysqli extension is required.');
    }

    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

    list($host, $port, $socket) = parse_db_host($config['DB_HOST']);
    try {
        if ($socket !== null) {
            $db = new mysqli($host, $config['DB_USER'], $config['DB_PASSWORD'], $config['DB_NAME'], null, $socket);
        } elseif ($port !== null) {
            $db = new mysqli($host, $config['DB_USER'], $config['DB_PASSWORD'], $config['DB_NAME'], $port);
        } else {
            $db = new mysqli($host, $config['DB_USER'], $config['DB_PASSWORD'], $config['DB_NAME']);
        }
    } catch (Throwable $e) {
        throw new ExportException(
            'Cannot connect to database ' . $config['DB_NAME'] . ' at ' . $config['DB_HOST'] . ': ' . $e->getMessage()
        );
    }

    if ($db->connect_errno) {
        throw new ExportException('Database connection failed: ' . $db->connect_error);
    }

    // Always transcode to UTF-8 so the dumped data matches SET NAMES utf8mb4.
    $db->set_charset('utf8mb4');
    $db->query("SET SESSION time_zone = '+00:00'");
    $db->query("SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'");
    return $db;
}

/**
 * @return array<int, array<int, mixed>>
 */
function fetch_rows(mysqli $db, string $sql): array
{
    $result = $db->query($sql);
    $rows = array();
    while ($row = $result->fetch_row()) {
        $rows[] = $row;
    }
    $result->free();
    return $rows;
}

/**
 * @return array<int, array<string, mixed>>
 */
function fetch_assoc_rows(mysqli $db, string $sql): array
{
    $result = $db->query($sql);
    $rows = array();
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $result->free();
    return $rows;
}

/**
 * Apply a regex replacement only outside quoted strings and identifiers.
 */
function transform_outside_quotes(string $sql, callable $transform): string
{
    $out = '';
    $chunk = '';
    $length = strlen($sql);
    $quote = null;

    for ($i = 0; $i < $length; $i++) {
        $ch = $sql[$i];
        if ($quote === null) {
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                if ($chunk !== '') {
                    $out .= $transform($chunk);
                    $chunk = '';
                }
                $quote = $ch;
                $out .= $ch;
            } else {
                $chunk .= $ch;
            }
            continue;
        }

        $out .= $ch;
        if ($ch === '\\' && $quote !== '`' && $i + 1 < $length) {
            $i++;
            $out .= $sql[$i];
            continue;
        }
        if ($ch === $quote) {
            // SQL escapes quotes by doubling them.
            if ($i + 1 < $length && $sql[$i + 1] === $quote) {
                $i++;
                $out .= $sql[$i];
                continue;
            }
            $quote = null;
        }
    }
    if ($chunk !== '') {
        $out .= $transform($chunk);
    }
    return $out;
}

function normalize_create_table(string $createSql, ?string $targetCollation): string
{
    // Strip MariaDB-specific executable comments (e.g. /*M!100301 ... */).
    $createSql = preg_replace('/\/\*M![\s\S]*?\*\//', '', $createSql);

    if ($targetCollation === null) {
        return $createSql;
    }

    $binCollation = 'utf8mb4_bin';

    return transform_outside_quotes($createSql, function (string $chunk) use ($targetCollation, $binCollation): string {
        // Remove common MariaDB-only table options that MySQL does not understand.
        $chunk = preg_replace(
            '/\s*\b(?:PAGE_CHECKSUM|PAGE_COMPRESSED(?:_SIZE)?|TRANSACTIONAL|SEQUENCE)\s*=\s*[^\s,)]+/i',
            '',
            $chunk
        );
        $chunk = preg_replace('/\bENGINE\s*=\s*Aria\b/i', 'ENGINE=InnoDB', $chunk);

        // Normalize CHARACTER SET / CHARSET clauses (leave binary columns alone).
        $chunk = preg_replace_callback(
            '/\b((?:DEFAULT\s+)?(?:CHARSET\s*=\s*|CHARACTER\s+SET\s*=?\s*))([A-Za-z0-9_]+)/i',
            function (array $m): string {
                if (strtolower($m[2]) === 'binary') {
                    return $m[0];
                }
                return $m[1] . 'utf8mb4';
            },
            $chunk
        );

        // Normalize COLLATE clauses, preserving binary collation semantics.
        $chunk = preg_replace_callback(
            '/\b((?:DEFAULT\s+)?COLLATE\s*=?\s*)([A-Za-z0-9_]+)/i',
            function (array $m) use ($targetCollation, $binCollation): string {
                $collation = strtolower($m[2]);
                if ($collation === 'binary') {
                    return $m[0];
                }
                if (substr($collation, -4) === '_bin') {
                    return $m[1] . $binCollation;
                }
                return $m[1] . $targetCollation;
            },
            $chunk
        );

        return $chunk;
    });
}

function strip_definer(string $sql): string
{
    $ident = '(?:`(?:[^`]|``)*`|\'(?:[^\']|\'\')*\'|[^\s@]+)';
    $pattern = '/\bDEFINER\s*=\s*(?:CURRENT_USER(?:\s*\(\s*\))?|' . $ident . '\s*@\s*' . $ident . ')\s*/i';
    $result = preg_replace($pattern, '', $sql);
    return $result === null ? $sql : $result;
}

function strip_source_db_qualifier(string $sql, string $dbName): string
{
    return str_replace('`' . str_replace('`', '``', $dbName) . '`.', '', $sql);
}

function prepare_object_sql(string $sql, string $dbName): string
{
    $sql = strip_definer($sql);
    $sql = strip_source_db_qualifier($sql, $dbName);
    return rtrim(trim($sql), ';');
}

function write_header(SqlWriter $writer, string $dbName, ?string $collation): void
{
    $writer->write("-- WordPress portable SQL dump\n");
    $writer->write('-- Generated: ' . gmdate('Y-m-d H:i:s') . " UTC\n");
    $writer->write('-- Exporter: export-db.php v' . EXPORT_VERSION . "\n");
    $writer->write('-- Source database: ' . $dbName . "\n");
    if ($collation === null) {
        $writer->write("-- Charset/collation: preserved from source\n");
    } else {
        $writer->write('-- Charset/collation: utf8mb4 / ' . $collation . " (normalized)\n");
    }
    $writer->write("-- Contains user data. Keep this file private.\n\n");
    $writer->write("/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;\n");
    $writer->write("/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;\n");
    $writer->write("/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;\n");
    $writer->write("SET NAMES utf8mb4;\n");
    $writer->write("SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0;\n");
    $writer->write("SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0;\n");
    $writer->write("SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
    $writer->write("/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;\n");
    $writer->write("/*!40103 SET TIME_ZONE='+00:00' */;\n\n");
}

function write_footer(SqlWriter $writer, array $stats): void
{
    $writer->write("\n--\n-- Export completed: " . gmdate('Y-m-d H:i:s') . " UTC\n");
    $writer->write(sprintf(
        "-- Tables: %d, rows: %d, views: %d, triggers: %d, routines: %d, events: %d\n\n",
        $stats['tables'],
        $stats['rows'],
        $stats['views'],
        $stats['triggers'],
        $stats['routines'],
        $stats['events']
    ));
    $writer->write("/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;\n");
    $writer->write("SET SQL_MODE=@OLD_SQL_MODE;\n");
    $writer->write("SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS;\n");
    $writer->write("SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS;\n");
    $writer->write("/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;\n");
    $writer->write("/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;\n");
    $writer->write("/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;\n");
}

function is_binary_column_type(string $type): bool
{
    return (bool)preg_match(
        '/^(?:binary|varbinary|tinyblob|blob|mediumblob|longblob|bit|geometry|point|linestring|polygon|multipoint|multilinestring|multipolygon|geometrycollection)\b/i',
        $type
    );
}

/**
 * @return array<int, string>
 */
function get_table_columns(mysqli $db, string $table): array
{
    $result = $db->query('SHOW FULL COLUMNS FROM ' . qi($table));
    $columns = array();
    while ($row = $result->fetch_assoc()) {
        $extra = isset($row['Extra']) ? strtoupper((string)$row['Extra']) : '';
        if (strpos($extra, 'GENERATED') !== false) {
            continue; // Generated columns cannot be inserted into.
        }
        $columns[] = (string)$row['Field'];
    }
    $result->free();
    return $columns;
}

function dump_table_rows(
    mysqli $db,
    SqlWriter $writer,
    string $table,
    array $columns
): int {
    // Re-read column types in matching order.
    $result = $db->query('SHOW FULL COLUMNS FROM ' . qi($table));
    $binaryFlags = array();
    while ($row = $result->fetch_assoc()) {
        $extra = isset($row['Extra']) ? strtoupper((string)$row['Extra']) : '';
        if (strpos($extra, 'GENERATED') !== false) {
            continue;
        }
        $binaryFlags[] = is_binary_column_type((string)$row['Type']);
    }
    $result->free();

    $selectColumns = implode(', ', array_map('qi', $columns));
    $insertPrefix = 'INSERT INTO ' . qi($table) . ' (' . $selectColumns . ") VALUES\n";

    $rowCount = 0;
    $batchRows = 0;
    $buffer = '';

    $result = $db->query('SELECT ' . $selectColumns . ' FROM ' . qi($table), MYSQLI_USE_RESULT);
    try {
        while ($row = $result->fetch_row()) {
            $values = array();
            $fieldCount = count($row);
            for ($i = 0; $i < $fieldCount; $i++) {
                $value = $row[$i];
                if ($value === null) {
                    $values[] = 'NULL';
                } elseif (!empty($binaryFlags[$i])) {
                    $values[] = $value === '' ? "''" : '0x' . bin2hex((string)$value);
                } else {
                    $values[] = "'" . $db->real_escape_string((string)$value) . "'";
                }
            }
            $tuple = '(' . implode(',', $values) . ')';

            if ($batchRows === 0) {
                $buffer = $insertPrefix . $tuple;
            } else {
                $buffer .= ",\n" . $tuple;
            }
            $batchRows++;
            $rowCount++;

            if ($batchRows >= 100 || strlen($buffer) >= 1048576) {
                $writer->write($buffer . ";\n");
                $buffer = '';
                $batchRows = 0;
            }
        }
        if ($batchRows > 0) {
            $writer->write($buffer . ";\n");
        }
    } finally {
        $result->free();
    }

    return $rowCount;
}

/**
 * Find the CREATE statement field from a SHOW CREATE ... row.
 *
 * @param array<string, mixed> $row
 */
function find_create_statement(array $row, string $objectType): string
{
    foreach ($row as $key => $value) {
        if (stripos((string)$key, 'Create') !== false && stripos((string)$key, $objectType) !== false) {
            if (trim((string)$value) !== '') {
                return (string)$value;
            }
        }
    }
    foreach ($row as $key => $value) {
        if (stripos((string)$key, 'Original Statement') !== false && trim((string)$value) !== '') {
            return (string)$value;
        }
    }
    throw new ExportException(
        "Could not read the CREATE statement for {$objectType}. " .
        'The database user may lack privileges (for routines, SHOW_ROUTINE may be required).'
    );
}

function write_delimited_object(
    mysqli $db,
    SqlWriter $writer,
    string $dropKeyword,
    string $name,
    string $createSql,
    ?string $sqlMode
): void {
    if ($sqlMode !== null && $sqlMode !== '') {
        $writer->write("SET @saved_sql_mode = @@sql_mode;\n");
        $writer->write("SET sql_mode = '" . $db->real_escape_string($sqlMode) . "';\n");
    }
    $writer->write("DELIMITER ;;\n");
    $writer->write('DROP ' . $dropKeyword . ' IF EXISTS ' . qi($name) . ";;\n");
    $writer->write(rtrim($createSql, "; \t\n\r\0\x0B") . ";;\n");
    $writer->write("DELIMITER ;\n");
    if ($sqlMode !== null && $sqlMode !== '') {
        $writer->write("SET sql_mode = @saved_sql_mode;\n");
    }
    $writer->write("\n");
}

/**
 * @return array<string, int>
 */
function export_database(array $config, SqlWriter $writer, ?string $targetCollation): array
{
    $db = connect_database($config);
    $dbName = $config['DB_NAME'];
    $stats = array(
        'tables' => 0,
        'rows' => 0,
        'views' => 0,
        'triggers' => 0,
        'routines' => 0,
        'events' => 0,
    );

    try {
        $db->query('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $tables = array();
        foreach (fetch_rows($db, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME") as $row) {
            $tables[] = (string)$row[0];
        }
        $views = array();
        foreach (fetch_rows($db, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'VIEW' ORDER BY TABLE_NAME") as $row) {
            $views[] = (string)$row[0];
        }
        $triggers = array();
        foreach (fetch_rows($db, "SELECT TRIGGER_NAME FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY TRIGGER_NAME") as $row) {
            $triggers[] = (string)$row[0];
        }
        $routines = fetch_rows($db, "SELECT ROUTINE_TYPE, ROUTINE_NAME FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE() ORDER BY ROUTINE_TYPE, ROUTINE_NAME");
        $events = array();
        foreach (fetch_rows($db, "SELECT EVENT_NAME FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE() ORDER BY EVENT_NAME") as $row) {
            $events[] = (string)$row[0];
        }

        write_header($writer, $dbName, $targetCollation);

        // Tables + data
        foreach ($tables as $table) {
            $createRows = fetch_rows($db, 'SHOW CREATE TABLE ' . qi($table));
            if (count($createRows) === 0) {
                throw new ExportException("SHOW CREATE TABLE returned nothing for {$table}");
            }
            $createSql = (string)$createRows[0][1];
            $createSql = normalize_create_table($createSql, $targetCollation);

            $writer->write("--\n-- Table structure for table " . qi($table) . "\n--\n\n");
            $writer->write('DROP TABLE IF EXISTS ' . qi($table) . ";\n");
            $writer->write(rtrim(trim($createSql), ';') . ";\n\n");

            $columns = get_table_columns($db, $table);
            if (count($columns) > 0) {
                $writer->write("--\n-- Data for table " . qi($table) . "\n--\n\n");
                $rowsExported = dump_table_rows($db, $writer, $table, $columns);
                $stats['rows'] += $rowsExported;
                $writer->write("\n");
                cli_log("Exported table {$table} ({$rowsExported} rows)");
            } else {
                cli_log("Exported table {$table} (no insertable columns)");
            }
            $stats['tables']++;
        }

        // Routines (needed before triggers/views that might call them)
        foreach ($routines as $routineRow) {
            $routineType = strtoupper((string)$routineRow[0]);
            $routineName = (string)$routineRow[1];
            $showSql = $routineType === 'FUNCTION'
                ? 'SHOW CREATE FUNCTION ' . qi($routineName)
                : 'SHOW CREATE PROCEDURE ' . qi($routineName);
            $result = $db->query($showSql);
            $row = $result->fetch_assoc();
            $result->free();
            if (!$row) {
                throw new ExportException("SHOW CREATE {$routineType} returned nothing for {$routineName}");
            }
            $createSql = find_create_statement($row, $routineType === 'FUNCTION' ? 'Function' : 'Procedure');
            $createSql = prepare_object_sql($createSql, $dbName);
            $sqlMode = isset($row['sql_mode']) ? (string)$row['sql_mode'] : null;

            $writer->write("--\n-- {$routineType} " . qi($routineName) . "\n--\n\n");
            write_delimited_object($db, $writer, $routineType, $routineName, $createSql, $sqlMode);
            $stats['routines']++;
            cli_log("Exported {$routineType} {$routineName}");
        }

        // Views
        foreach ($views as $view) {
            $result = $db->query('SHOW CREATE VIEW ' . qi($view));
            $row = $result->fetch_assoc();
            $result->free();
            if (!$row) {
                throw new ExportException("SHOW CREATE VIEW returned nothing for {$view}");
            }
            $createSql = find_create_statement($row, 'View');
            $createSql = prepare_object_sql($createSql, $dbName);

            $writer->write("--\n-- View " . qi($view) . "\n--\n\n");
            $writer->write('DROP VIEW IF EXISTS ' . qi($view) . ";\n");
            $writer->write($createSql . ";\n\n");
            $stats['views']++;
            cli_log("Exported view {$view}");
        }

        // Triggers
        foreach ($triggers as $trigger) {
            $result = $db->query('SHOW CREATE TRIGGER ' . qi($trigger));
            $row = $result->fetch_assoc();
            $result->free();
            if (!$row) {
                throw new ExportException("SHOW CREATE TRIGGER returned nothing for {$trigger}");
            }
            $createSql = find_create_statement($row, 'Trigger');
            $createSql = prepare_object_sql($createSql, $dbName);
            $sqlMode = isset($row['sql_mode']) ? (string)$row['sql_mode'] : null;

            $writer->write("--\n-- Trigger " . qi($trigger) . "\n--\n\n");
            write_delimited_object($db, $writer, 'TRIGGER', $trigger, $createSql, $sqlMode);
            $stats['triggers']++;
            cli_log("Exported trigger {$trigger}");
        }

        // Events
        foreach ($events as $event) {
            $result = $db->query('SHOW CREATE EVENT ' . qi($event));
            $row = $result->fetch_assoc();
            $result->free();
            if (!$row) {
                throw new ExportException("SHOW CREATE EVENT returned nothing for {$event}");
            }
            $createSql = find_create_statement($row, 'Event');
            $createSql = prepare_object_sql($createSql, $dbName);
            $sqlMode = isset($row['sql_mode']) ? (string)$row['sql_mode'] : null;

            $writer->write("--\n-- Event " . qi($event) . "\n--\n\n");
            write_delimited_object($db, $writer, 'EVENT', $event, $createSql, $sqlMode);
            $stats['events']++;
            cli_log("Exported event {$event}");
        }

        $db->query('COMMIT');
        write_footer($writer, $stats);
    } finally {
        $db->close();
    }

    return $stats;
}

function resolve_wp_config_path(?string $explicitPath, bool $preferCwd = true): string
{
    if ($explicitPath !== null && $explicitPath !== '') {
        $trimmed = rtrim($explicitPath, '/\\');
        if ($trimmed === '') {
            $trimmed = DIRECTORY_SEPARATOR; // e.g. "/"
        }
        if (is_dir($trimmed)) {
            return $trimmed . DIRECTORY_SEPARATOR . 'wp-config.php';
        }
        // Treat paths without a .php suffix (and trailing slashes) as directories.
        if (!preg_match('/\.php$/i', $explicitPath) || substr($explicitPath, -1) === '/' || substr($explicitPath, -1) === '\\') {
            return $trimmed . DIRECTORY_SEPARATOR . 'wp-config.php';
        }
        return $explicitPath;
    }

    $candidates = array();
    if ($preferCwd) {
        $cwd = getcwd();
        if ($cwd !== false) {
            $candidates[] = $cwd . DIRECTORY_SEPARATOR . 'wp-config.php';
        }
    }
    $candidates[] = __DIR__ . DIRECTORY_SEPARATOR . 'wp-config.php';
    $candidates[] = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'wp-config.php';
    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }
    return $candidates[0];
}

function print_cli_help(): void
{
    $help = <<<'TXT'
Portable WordPress database exporter (reads wp-config.php directly).

Usage:
  php export-db.php [options]

Options:
  --wp-config=PATH         Path to wp-config.php or its directory (default: ./wp-config.php in the current directory)
  -o, --output=PATH        Output file, or "-" for stdout (default: ./db-export-<UTC timestamp>.sql.gz)
  --gzip                   Force gzip compression
  --no-gzip                Disable gzip compression
  --collation=NAME         Target utf8mb4 collation (default: utf8mb4_unicode_ci)
  --preserve-collation     Keep source charsets/collations unchanged
  -h, --help               Show this help

Examples:
  php export-db.php
  php export-db.php --wp-config=./ --output=/dump.sql.gz
  php export-db.php --wp-config=/var/www/html --output=/tmp/prod.sql.gz
  php export-db.php --output=- --no-gzip > prod.sql

TXT;
    fwrite(STDOUT, $help . PHP_EOL);
}

/**
 * @return array{help: bool, wp_config: ?string, output: ?string, gzip: ?bool, collation: ?string, preserve_collation: bool}
 */
function parse_cli_options(array $argv): array
{
    $options = array(
        'help' => false,
        'wp_config' => null,
        'output' => null,
        'gzip' => null,
        'collation' => 'utf8mb4_unicode_ci',
        'preserve_collation' => false,
    );

    $count = count($argv);
    for ($i = 0; $i < $count; $i++) {
        $arg = (string)$argv[$i];
        if ($arg === '-h' || $arg === '--help') {
            $options['help'] = true;
        } elseif ($arg === '--gzip') {
            $options['gzip'] = true;
        } elseif ($arg === '--no-gzip') {
            $options['gzip'] = false;
        } elseif ($arg === '--preserve-collation') {
            $options['preserve_collation'] = true;
            $options['collation'] = null;
        } elseif (strpos($arg, '--wp-config=') === 0) {
            $options['wp_config'] = substr($arg, strlen('--wp-config='));
        } elseif ($arg === '--wp-config') {
            if (!isset($argv[$i + 1])) {
                throw new ExportException('Missing value for --wp-config');
            }
            $options['wp_config'] = (string)$argv[++$i];
        } elseif (strpos($arg, '--output=') === 0) {
            $options['output'] = substr($arg, strlen('--output='));
        } elseif ($arg === '--output' || $arg === '-o') {
            if (!isset($argv[$i + 1])) {
                throw new ExportException('Missing value for --output');
            }
            $options['output'] = (string)$argv[++$i];
        } elseif (strpos($arg, '--collation=') === 0) {
            $options['collation'] = substr($arg, strlen('--collation='));
        } elseif ($arg === '--collation') {
            if (!isset($argv[$i + 1])) {
                throw new ExportException('Missing value for --collation');
            }
            $options['collation'] = (string)$argv[++$i];
        } else {
            throw new ExportException("Unknown argument: {$arg}. Use --help for usage.");
        }
    }

    if ($options['collation'] !== null && !preg_match('/^[a-zA-Z0-9_]+$/', $options['collation'])) {
        throw new ExportException('Invalid collation name.');
    }

    return $options;
}

function main_cli(array $argv): int
{
    try {
        $options = parse_cli_options(array_slice($argv, 1));
        if ($options['help']) {
            print_cli_help();
            return 0;
        }

        $configPath = resolve_wp_config_path($options['wp_config']);
        $config = load_db_config($configPath);

        $timestamp = gmdate('Ymd-His');
        $output = $options['output'];
        if ($output === null) {
            $output = getcwd() . DIRECTORY_SEPARATOR . 'db-export-' . $timestamp . '.sql.gz';
        }
        $toStdout = ($output === '-');
        $target = $toStdout ? 'php://stdout' : $output;

        $gzip = $options['gzip'];
        if ($gzip === null) {
            $gzip = !$toStdout && substr($output, -3) === '.gz';
        }

        cli_log('Reading database configuration from ' . $configPath);
        cli_log('Exporting database ' . $config['DB_NAME'] . '...');

        $writer = new SqlWriter($target, $gzip, true);
        try {
            $stats = export_database($config, $writer, $options['collation']);
            $writer->close();
        } catch (Throwable $e) {
            $writer->abort();
            throw $e;
        }

        if ($toStdout) {
            cli_log(sprintf(
                'Export complete: %d tables, %d rows, %d views, %d triggers, %d routines, %d events',
                $stats['tables'],
                $stats['rows'],
                $stats['views'],
                $stats['triggers'],
                $stats['routines'],
                $stats['events']
            ));
        } else {
            $size = is_file($output) ? filesize($output) : 0;
            cli_log(sprintf(
                'Export complete: %s (%s bytes, %d tables, %d rows)',
                $output,
                number_format((float)$size, 0, '.', ''),
                $stats['tables'],
                $stats['rows']
            ));
        }
        return 0;
    } catch (Throwable $e) {
        fwrite(STDERR, 'Error: ' . $e->getMessage() . PHP_EOL);
        return 1;
    }
}

function main_web(): void
{
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate');

    $expectedKey = getenv('EXPORT_KEY');
    if ($expectedKey === false || $expectedKey === '') {
        $expectedKey = isset($_SERVER['EXPORT_KEY']) ? (string)$_SERVER['EXPORT_KEY'] : '';
    }
    if ($expectedKey === '') {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Web export is disabled. Run this script via CLI or set the EXPORT_KEY environment variable.\n";
        return;
    }

    $providedKey = '';
    if (isset($_SERVER['HTTP_X_EXPORT_KEY'])) {
        $providedKey = (string)$_SERVER['HTTP_X_EXPORT_KEY'];
    } elseif (isset($_GET['key'])) {
        $providedKey = (string)$_GET['key'];
    }
    if ($providedKey === '' || !hash_equals($expectedKey, $providedKey)) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "Forbidden.\n";
        return;
    }

    try {
        $configPath = resolve_wp_config_path(null, false);
        $config = load_db_config($configPath);

        $plain = isset($_GET['format']) && $_GET['format'] === 'sql';
        $gzip = !$plain;
        if ($gzip && !function_exists('deflate_init')) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo "gzip is unavailable in PHP; use ?format=sql\n";
            return;
        }

        $safeDbName = preg_replace('/[^A-Za-z0-9_-]+/', '_', $config['DB_NAME']);
        $filename = 'wordpress-' . $safeDbName . '-' . gmdate('Ymd-His') . ($gzip ? '.sql.gz' : '.sql');

        set_time_limit(0);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Content-Type: ' . ($gzip ? 'application/gzip' : 'application/sql; charset=utf-8'));
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $writer = new SqlWriter('php://output', $gzip, false);
        try {
            export_database($config, $writer, 'utf8mb4_unicode_ci');
            $writer->close();
        } catch (Throwable $e) {
            $writer->abort();
            throw $e;
        }
    } catch (Throwable $e) {
        error_log('WordPress export failed: ' . $e->getMessage());
        if (!headers_sent()) {
            http_response_code(500);
            header_remove('Content-Disposition');
            header('Content-Type: text/plain; charset=utf-8');
            echo 'Export failed: ' . $e->getMessage() . "\n";
        }
    }
}

if (PHP_SAPI === 'cli') {
    exit(main_cli($argv));
}

main_web();
