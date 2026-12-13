<?php
declare(strict_types=1);

/**
 * Unit tests for the MySQL INSERT parser in PostgresSeedImporter (Scheduled #15, #49).
 * No database. The PostgreSQL round trip runs in integration/tests/pgsql_install_smoke.php.
 */
require dirname(__DIR__).'/core/app/Support/Install/LegacySqlImporter.php';
require dirname(__DIR__).'/core/app/Support/Install/PostgresSeedImporter.php';

use App\Support\Install\LegacySqlImporter;
use App\Support\Install\PostgresSeedImporter;

$failures = [];
$check = static function (bool $ok, string $what) use (&$failures): void {
    if (! $ok) {
        $failures[] = $what;
    }
};
$rejects = static function (string $sql, string $what) use ($check): void {
    try {
        PostgresSeedImporter::parseInsert($sql);
        $check(false, $what);
    } catch (RuntimeException) {
        $check(true, $what);
    }
};

$parsed = PostgresSeedImporter::parseInsert(
    "INSERT INTO `Pages` (`id`, `title`, `body`, `n`, `note`) VALUES\n"
    ."(1, 'It\\'s ok', 0x3c703e48693c2f703e, -2.5, NULL),\n"
    ."(2, 'a''b\\\\c\\nd', 0x, 7, 'x,y)z')"
);
$check($parsed['table'] === 'pages', 'table name is lowercased and unquoted');
$check($parsed['columns'] === ['id', 'title', 'body', 'n', 'note'], 'columns are unquoted');
$check(count($parsed['rows']) === 2, 'two rows parsed');
$check($parsed['rows'][0] === ['1', "It's ok", '<p>Hi</p>', '-2.5', null], 'backslash quote, hex literal, negative decimal and NULL');
$check($parsed['rows'][1] === ['2', "a'b\\c\nd", '', '7', 'x,y)z'], 'doubled quote, escaped backslash, \\n, empty hex, comma and paren inside a string');

$rejects('INSERT INTO `t` VALUES (1)', 'INSERT without a column list is refused');
$rejects("INSERT INTO `t` (`a`) VALUES (NOW())", 'function call literal is refused');
$rejects("INSERT INTO `t` (`a`) VALUES ('open", 'unterminated string is refused');
$rejects("INSERT INTO `t` (`a`) VALUES (1", 'unterminated row is refused');

// The bundled dump parses completely, and every INSERT has an explicit column list.
$sql = (string) file_get_contents(dirname(__DIR__).'/installer/database.sql');
$sql = str_replace(LegacySqlImporter::PAYUMONEY_SALT_PLACEHOLDER, '', $sql);
$inserts = 0;
$rows = 0;
foreach (LegacySqlImporter::statements($sql) as $statement) {
    if (! preg_match('/^\s*(?:INSERT|REPLACE)\b/i', $statement)) {
        continue;
    }
    $insert = PostgresSeedImporter::parseInsert($statement);
    $inserts++;
    foreach ($insert['rows'] as $row) {
        $rows++;
        if (count($row) !== count($insert['columns'])) {
            $failures[] = 'row width mismatch in '.$insert['table'];
            break;
        }
    }
}
$check($inserts > 100 && $rows > 2000, "bundled dump parsed ($inserts inserts, $rows rows)");

if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures)."\n");
    exit(1);
}
echo "PASS postgres_seed_importer ($inserts inserts, $rows rows)\n";
