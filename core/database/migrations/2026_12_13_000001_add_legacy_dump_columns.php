<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Columns that exist in the bundled seed dump (installer/database.sql) but that
 * no earlier migration creates. A PostgreSQL install builds its schema from the
 * migrations and then loads the dump's rows, so these columns must exist first.
 * products.is_feature and shipping_charges.days are read by the shop code.
 *
 * Every column is guarded by hasColumn, so on a MySQL install that imported the
 * dump this migration changes nothing. Forward-only: the columns hold seed data.
 */
return new class extends Migration {
    /** table => [column => [type, args, nullable, default]] taken from the dump's CREATE TABLE. */
    private const COLUMNS = [
        'basic_settings_extended' => [
            'open_hour' => ['string', [255], true, null],
            'about_title' => ['string', [25], true, null],
            'about_year' => ['integer', [], false, 0],
            'about_bold_text' => ['string', [255], true, null],
            'about_summary' => ['text', [], true, null],
            'about_signature' => ['string', [50], true, null],
            'about_phone' => ['string', [30], true, null],
            'about_main_image' => ['string', [50], true, null],
            'about_side_image1' => ['string', [50], true, null],
            'about_side_image2' => ['string', [50], true, null],
            'about_section' => ['smallInteger', [], false, 1],
            'menu_section' => ['smallInteger', [], false, 1],
            'special_offer_section' => ['smallInteger', [], false, 1],
            'instagram_section' => ['smallInteger', [], false, 1],
            'map_section' => ['smallInteger', [], false, 1],
        ],
        'features' => [
            'image' => ['string', [50], true, null],
        ],
        'products' => [
            'is_feature' => ['integer', [], false, 0],
        ],
        'shipping_charges' => [
            'days' => ['string', [255], true, null],
        ],
        'sliders' => [
            'side_image' => ['string', [50], true, null],
            'another_button_text' => ['string', [255], true, null],
            'another_button_text_font_size' => ['integer', [], true, null],
            'another_button_url' => ['string', [255], true, null],
        ],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $tableName => $columns) {
            $missing = array_filter(
                $columns,
                static fn (string $column): bool => ! Schema::hasColumn($tableName, $column),
                ARRAY_FILTER_USE_KEY
            );
            if ($missing === []) {
                continue;
            }
            Schema::table($tableName, static function (Blueprint $table) use ($missing): void {
                foreach ($missing as $column => [$type, $args, $nullable, $default]) {
                    $definition = $table->{$type}($column, ...$args);
                    if ($nullable) {
                        $definition->nullable();
                    }
                    if ($default !== null) {
                        $definition->default($default);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        // Forward-only: these columns hold seeded site content.
    }
};
