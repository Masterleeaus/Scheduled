<?php
declare(strict_types=1);

/*
 * Installer seed secrets (#10, #54).
 *
 * The installer dump must not carry the original vendor's reCAPTCHA secret, SMTP password,
 * Facebook app secret or Google client secret. Each of these settings columns must be empty
 * (or NULL) in every seeded row, so a new site starts with its own credentials only.
 */
$root = dirname(__DIR__);
require $root.'/core/vendor/autoload.php';

use App\Support\Install\LegacySqlImporter;
use App\Support\Install\PostgresSeedImporter;

$secretColumns = [
    'basic_settings' => ['google_recaptcha_secret_key'],
    'basic_settings_extended' => ['smtp_password'],
    'basic_settings_extra' => ['facebook_app_secret', 'google_client_secret'],
];
$rowsChecked = [];
$failures = [];
foreach (LegacySqlImporter::statements((string) file_get_contents($root.'/installer/database.sql')) as $statement) {
    if (preg_match('/^INSERT INTO `?(\w+)`?/i', ltrim($statement), $m) !== 1 || ! isset($secretColumns[$m[1]])) {
        continue;
    }
    $parsed = PostgresSeedImporter::parseInsert($statement);
    foreach ($parsed['rows'] as $row) {
        $record = array_combine($parsed['columns'], $row);
        $rowsChecked[$m[1]] = ($rowsChecked[$m[1]] ?? 0) + 1;
        foreach ($secretColumns[$m[1]] as $column) {
            if (! array_key_exists($column, $record)) {
                $failures[] = "{$m[1]}.{$column} is missing from the seed";
            } elseif ($record[$column] !== null && $record[$column] !== '') {
                $failures[] = "{$m[1]}.{$column} carries a credential (value not shown)";
            }
        }
    }
}
foreach (array_keys($secretColumns) as $table) {
    if (($rowsChecked[$table] ?? 0) < 1) {
        $failures[] = "no seed rows found for {$table}";
    }
}
if ($failures !== []) {
    fwrite(STDERR, implode("\n", array_unique($failures))."\n");
    exit(1);
}
echo 'PASS installer_seed_settings_secrets ('.array_sum($rowsChecked)." rows)\n";
