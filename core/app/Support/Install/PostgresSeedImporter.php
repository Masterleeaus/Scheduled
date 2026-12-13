<?php

namespace App\Support\Install;

use PDO;
use RuntimeException;

/**
 * Loads the bundled PlusAgency seed rows (installer/database.sql) into a
 * PostgreSQL database whose schema was created by the Laravel migrations.
 *
 * The bundled dump is MySQL syntax. Only its INSERT data is used: the schema
 * comes from core/database/migrations, which run natively on PostgreSQL. Each
 * MySQL literal is parsed and bound as a prepared-statement parameter, so no
 * dump text is ever executed as PostgreSQL SQL.
 *
 * Fails closed: an INSERT into a table or column that the migrated schema does
 * not have stops the import, because silently dropping seed data would leave a
 * half-configured site. Login identities (admins, users) are never seeded.
 */
final class PostgresSeedImporter
{
    /** Tables whose dump rows are demo login identities and must never be seeded. */
    private const IDENTITY_TABLES = ['admins', 'users'];

    /** The dump's own copy of Laravel's migration ledger; `php artisan migrate` already wrote the real one. */
    private const LEDGER_TABLES = ['migrations'];

    public function __construct(private PDO $db)
    {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            throw new RuntimeException('PostgresSeedImporter needs a PostgreSQL connection.');
        }
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    /**
     * Import every non-identity INSERT row from the dump in one transaction.
     *
     * @return array{tables:int,rows:int,skipped_identity_rows:int,skipped_ledger_rows:int,scrubbed_credentials:int}
     */
    public function import(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Bundled installation schema is missing or unreadable.');
        }
        $sql = file_get_contents($path);
        if (! is_string($sql) || trim($sql) === '') {
            throw new RuntimeException('Bundled installation schema is empty.');
        }
        // The PayUmoney salt is not needed here: every gateway credential is
        // cleared below, so the placeholder becomes an empty value.
        $sql = str_replace(LegacySqlImporter::PAYUMONEY_SALT_PLACEHOLDER, '', $sql);

        $inserts = [];
        foreach (LegacySqlImporter::statements($sql) as $statement) {
            if (preg_match('/^\s*(?:INSERT|REPLACE)\b/i', $statement)) {
                $inserts[] = self::parseInsert($statement);
            }
        }
        if ($inserts === []) {
            throw new RuntimeException('Bundled installation schema has no seed rows.');
        }

        $this->ensureSeedTablesEmpty($inserts);
        // The MySQL dump disables foreign key checks and inserts alphabetically.
        // PostgreSQL checks each row, so insert referenced tables first.
        $inserts = $this->orderByForeignKeys($inserts);

        $tables = [];
        $rows = 0;
        $skipped = 0;
        $ledger = 0;
        $this->db->beginTransaction();
        try {
            foreach ($inserts as $insert) {
                if (in_array($insert['table'], self::IDENTITY_TABLES, true)) {
                    $skipped += count($insert['rows']);
                    continue;
                }
                if (in_array($insert['table'], self::LEDGER_TABLES, true)) {
                    $ledger += count($insert['rows']);
                    continue;
                }
                $columns = $this->columnTypes($insert['table']);
                foreach ($insert['columns'] as $column) {
                    if (! isset($columns[$column])) {
                        throw new RuntimeException('Seed column '.$insert['table'].'.'.$column.' is not in the migrated PostgreSQL schema.');
                    }
                }
                $placeholders = '('.implode(', ', array_fill(0, count($insert['columns']), '?')).')';
                $statement = $this->db->prepare(
                    'INSERT INTO '.self::ident($insert['table']).' ('.implode(', ', array_map([self::class, 'ident'], $insert['columns'])).') VALUES '.$placeholders
                );
                foreach ($insert['rows'] as $row) {
                    if (count($row) !== count($insert['columns'])) {
                        throw new RuntimeException('Seed row for '.$insert['table'].' has the wrong number of values.');
                    }
                    $values = [];
                    foreach ($insert['columns'] as $i => $column) {
                        $values[] = self::coerce($row[$i], $columns[$column]);
                    }
                    $statement->execute($values);
                    $rows++;
                }
                $tables[$insert['table']] = true;
            }
            foreach (array_keys($tables) as $table) {
                $this->resetSequence($table);
            }
            $scrubbed = $this->scrubVendorCredentials();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            // Never echo the seed values; they may contain gateway configuration.
            throw new RuntimeException('Seed import rolled back: '.$e->getMessage(), 0, $e);
        }

        return ['tables' => count($tables), 'rows' => $rows, 'skipped_identity_rows' => $skipped, 'skipped_ledger_rows' => $ledger, 'scrubbed_credentials' => $scrubbed];
    }

    /**
     * Parse one MySQL INSERT statement with an explicit column list.
     *
     * @return array{table:string,columns:list<string>,rows:list<list<?string>>}
     */
    public static function parseInsert(string $statement): array
    {
        if (! preg_match('/^\s*(?:INSERT|REPLACE)\s+INTO\s+`?([A-Za-z_][A-Za-z0-9_]*)`?\s*\(([^)]*)\)\s*VALUES\s*/i', $statement, $m)) {
            throw new RuntimeException('Seed INSERT without an explicit column list is not supported.');
        }
        $table = strtolower($m[1]);
        $columns = array_map(static fn (string $c): string => trim($c, " \t\n\r`"), explode(',', $m[2]));
        $body = substr($statement, strlen($m[0]));

        $rows = [];
        $len = strlen($body);
        $i = 0;
        while ($i < $len) {
            while ($i < $len && (ctype_space($body[$i]) || $body[$i] === ',')) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            if ($body[$i] !== '(') {
                throw new RuntimeException('Malformed seed row in '.$table.'.');
            }
            $i++;
            $row = [];
            while (true) {
                while ($i < $len && ctype_space($body[$i])) {
                    $i++;
                }
                if ($i >= $len) {
                    throw new RuntimeException('Unterminated seed row in '.$table.'.');
                }
                if ($body[$i] === "'") {
                    $i++;
                    $value = '';
                    while (true) {
                        if ($i >= $len) {
                            throw new RuntimeException('Unterminated seed string in '.$table.'.');
                        }
                        $c = $body[$i];
                        if ($c === '\\' && $i + 1 < $len) {
                            $value .= self::unescape($body[$i + 1]);
                            $i += 2;
                            continue;
                        }
                        if ($c === "'") {
                            if ($i + 1 < $len && $body[$i + 1] === "'") {
                                $value .= "'";
                                $i += 2;
                                continue;
                            }
                            $i++;
                            break;
                        }
                        $value .= $c;
                        $i++;
                    }
                    $row[] = $value;
                } else {
                    $start = $i;
                    while ($i < $len && $body[$i] !== ',' && $body[$i] !== ')') {
                        $i++;
                    }
                    $token = trim(substr($body, $start, $i - $start));
                    if (strcasecmp($token, 'NULL') === 0) {
                        $row[] = null;
                    } elseif (preg_match('/^-?\d+(?:\.\d+)?(?:[eE][-+]?\d+)?$/', $token)) {
                        $row[] = $token;
                    } elseif (preg_match('/^0x((?:[0-9A-Fa-f]{2})*)$/', $token, $hex)) {
                        // MySQL hex literal (blob columns in the dump hold page HTML).
                        $row[] = (string) hex2bin($hex[1]);
                    } else {
                        throw new RuntimeException('Unsupported seed literal in '.$table.'.');
                    }
                }
                while ($i < $len && ctype_space($body[$i])) {
                    $i++;
                }
                if ($i < $len && $body[$i] === ',') {
                    $i++;
                    continue;
                }
                if ($i < $len && $body[$i] === ')') {
                    $i++;
                    break;
                }
                throw new RuntimeException('Malformed seed row in '.$table.'.');
            }
            $rows[] = $row;
        }

        return ['table' => $table, 'columns' => $columns, 'rows' => $rows];
    }

    private static function unescape(string $c): string
    {
        return match ($c) {
            '0' => "\0",
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'Z' => "\x1A",
            'b' => "\x08",
            default => $c,
        };
    }

    /** Map a MySQL literal to what the PostgreSQL column type accepts. */
    private static function coerce(?string $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }
        if (str_contains($value, "\0")) {
            throw new RuntimeException('Seed value contains a NUL byte, which PostgreSQL text cannot store.');
        }
        if ($type === 'boolean') {
            return in_array(strtolower($value), ['1', 'true', 't', 'yes'], true) ? 'true' : 'false';
        }
        if (str_starts_with($type, 'timestamp') || $type === 'date') {
            // MySQL zero dates have no PostgreSQL equivalent; they meant "not set".
            if (str_starts_with($value, '0000-00-00')) {
                return null;
            }
        }
        return $value;
    }

    /** @return array<string,string> column name => data_type */
    private function columnTypes(string $table): array
    {
        $statement = $this->db->prepare(
            'SELECT column_name, data_type FROM information_schema.columns
             WHERE table_catalog = current_database() AND table_schema = current_schema() AND table_name = ?'
        );
        $statement->execute([$table]);
        $types = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $types[(string) $row['column_name']] = (string) $row['data_type'];
        }
        if ($types === []) {
            throw new RuntimeException('Seed table '.$table.' is not in the migrated PostgreSQL schema.');
        }
        return $types;
    }

    /** @param list<array{table:string,columns:list<string>,rows:list<list<?string>>}> $inserts */
    private function ensureSeedTablesEmpty(array $inserts): void
    {
        $seen = [];
        foreach ($inserts as $insert) {
            if (isset($seen[$insert['table']])
                || in_array($insert['table'], self::IDENTITY_TABLES, true)
                || in_array($insert['table'], self::LEDGER_TABLES, true)) {
                continue;
            }
            $seen[$insert['table']] = true;
            $this->columnTypes($insert['table']);
            $count = (int) $this->db->query('SELECT COUNT(*) FROM '.self::ident($insert['table']))->fetchColumn();
            if ($count !== 0) {
                throw new RuntimeException('Seed table '.$insert['table'].' already has rows. Seed only a freshly migrated database.');
            }
        }
    }

    /**
     * Credential columns in the dump hold the upstream vendor's demo values
     * (payment gateways, social sign-in, reCAPTCHA, SMTP). A new customer site
     * must never inherit them: clear them and leave every online gateway off
     * until the owner enters their own keys.
     */
    private const CREDENTIAL_COLUMNS = [
        'basic_settings' => ['google_recaptcha_site_key', 'google_recaptcha_secret_key'],
        'basic_settings_extended' => ['smtp_password'],
        'basic_settings_extra' => ['facebook_app_id', 'facebook_app_secret', 'google_client_id', 'google_client_secret'],
    ];

    /** JSON keys in payment_gateways.information that carry credentials. */
    private const GATEWAY_CREDENTIAL_KEY = '/(key|secret|salt|token|client_id|merchant)/i';

    private function scrubVendorCredentials(): int
    {
        $cleared = 0;
        foreach (self::CREDENTIAL_COLUMNS as $table => $columns) {
            $present = $this->columnTypes($table);
            $set = [];
            foreach ($columns as $column) {
                if (isset($present[$column])) {
                    $set[] = self::ident($column).' = NULL';
                }
            }
            if ($set !== []) {
                $cleared += $this->db->exec('UPDATE '.self::ident($table).' SET '.implode(', ', $set));
            }
        }

        $gateways = $this->db->query("SELECT id, information FROM payment_gateways WHERE type = 'automatic'");
        $update = $this->db->prepare('UPDATE payment_gateways SET information = ?, status = 0 WHERE id = ?');
        foreach ($gateways->fetchAll(PDO::FETCH_ASSOC) as $gateway) {
            $info = json_decode((string) $gateway['information'], true);
            if (! is_array($info)) {
                $info = [];
            }
            foreach ($info as $key => $value) {
                if (is_string($key) && preg_match(self::GATEWAY_CREDENTIAL_KEY, $key)) {
                    $info[$key] = '';
                }
            }
            $update->execute([json_encode($info, JSON_UNESCAPED_SLASHES), $gateway['id']]);
            $cleared++;
        }
        return $cleared;
    }

    /**
     * Stable topological order: a table's rows go in after the rows of every
     * other seeded table it references. A cycle cannot be seeded safely.
     *
     * @param list<array{table:string,columns:list<string>,rows:list<list<?string>>}> $inserts
     * @return list<array{table:string,columns:list<string>,rows:list<list<?string>>}>
     */
    private function orderByForeignKeys(array $inserts): array
    {
        $byTable = [];
        foreach ($inserts as $insert) {
            $byTable[$insert['table']][] = $insert;
        }
        $edges = $this->db->query(
            "SELECT DISTINCT child.relname AS child, parent.relname AS parent
             FROM pg_constraint c
             JOIN pg_class child ON child.oid = c.conrelid
             JOIN pg_class parent ON parent.oid = c.confrelid
             JOIN pg_namespace n ON n.oid = child.relnamespace
             WHERE c.contype = 'f' AND n.nspname = current_schema()"
        )->fetchAll(PDO::FETCH_ASSOC);
        $needs = [];
        foreach ($edges as $edge) {
            if ($edge['child'] !== $edge['parent'] && isset($byTable[$edge['child']], $byTable[$edge['parent']])) {
                $needs[$edge['child']][$edge['parent']] = true;
            }
        }
        $ordered = [];
        $done = [];
        $remaining = array_keys($byTable);
        while ($remaining !== []) {
            $progress = false;
            foreach ($remaining as $key => $table) {
                if (array_diff_key($needs[$table] ?? [], $done) === []) {
                    array_push($ordered, ...$byTable[$table]);
                    $done[$table] = true;
                    unset($remaining[$key]);
                    $progress = true;
                }
            }
            if (! $progress) {
                throw new RuntimeException('Seed tables have a foreign key cycle: '.implode(', ', $remaining).'.');
            }
        }
        return $ordered;
    }

    /** Move an id sequence past the seeded ids so the next insert does not collide. */
    private function resetSequence(string $table): void
    {
        $statement = $this->db->prepare('SELECT pg_get_serial_sequence(?, ?)');
        $statement->execute([self::ident($table), 'id']);
        $sequence = $statement->fetchColumn();
        if (! is_string($sequence) || $sequence === '') {
            return;
        }
        $max = $this->db->query('SELECT MAX(id) FROM '.self::ident($table))->fetchColumn();
        if ($max === null || $max === false) {
            return;
        }
        $set = $this->db->prepare('SELECT setval(?::regclass, ?, true)');
        $set->execute([$sequence, (int) $max]);
    }

    private static function ident(string $name): string
    {
        if (! preg_match('/^[a-z_][a-z0-9_]*$/', $name)) {
            throw new RuntimeException('Unsafe identifier in seed data.');
        }
        return '"'.$name.'"';
    }
}
