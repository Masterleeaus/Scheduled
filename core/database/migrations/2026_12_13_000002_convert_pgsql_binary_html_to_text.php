<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The PlusAgency migrations store page HTML in `binary` columns. MySQL maps
 * that to BLOB and returns strings; PostgreSQL maps it to bytea, which PDO
 * returns as a stream, so every page that prints one of these columns fails.
 * They hold UTF-8 HTML, so on PostgreSQL they become text.
 *
 * Runs only on PostgreSQL and only for columns that are still bytea. MySQL
 * installs are not touched. Forward-only.
 */
return new class extends Migration {
    private const COLUMNS = [
        'articles' => ['content'],
        'basic_settings' => ['copyright_text'],
        'basic_settings_extended' => ['cookie_alert_text'],
        'basic_settings_extra' => ['base_currency_symbol'],
        'blogs' => ['content'],
        'jobs' => [
            'job_responsibilities', 'educational_requirements', 'experience_requirements',
            'additional_requirements', 'salary', 'benefits', 'read_before_apply',
        ],
        'offline_gateways' => ['instructions'],
        'package_orders' => ['package_description'],
        'packages' => ['description'],
        'pages' => ['body'],
        'portfolios' => ['content'],
        'services' => ['content', 'html', 'css'],
        'theme_homes' => ['html', 'css'],
    ];

    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                $type = DB::selectOne(
                    'SELECT data_type FROM information_schema.columns
                     WHERE table_catalog = current_database() AND table_schema = current_schema()
                       AND table_name = ? AND column_name = ?',
                    [$table, $column]
                );
                if (! $type || $type->data_type !== 'bytea') {
                    continue;
                }
                // Identifiers come from the constant list above, never from input.
                DB::statement(sprintf(
                    'ALTER TABLE "%s" ALTER COLUMN "%s" TYPE text USING convert_from("%s", \'UTF8\')',
                    $table, $column, $column
                ));
            }
        }
    }

    public function down(): void
    {
        // Forward-only: text is the correct type for this HTML on PostgreSQL.
    }
};
