<?php
declare(strict_types=1);

/*
 * Every site template's starter document must pass the site document rules, or creating a site
 * from that template fails. All presets link their button to "#contact" on the same page, which the
 * CTA rule refused until same-page anchors were allowed. Unsafe links must still be refused.
 * Run: php tests/site_presets_build_test.php
 */
$core = dirname(__DIR__).'/core';
require $core.'/vendor/autoload.php';
$app = require $core.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Sites\BusinessVerticals;
use App\Services\Sites\SiteDocument;
use App\Services\Sites\SiteOnboarding;
use App\Services\Sites\SiteTemplates;

$failures = [];
$checks = 0;
$verticals = BusinessVerticals::all();
$vertical = reset($verticals);
foreach (array_keys(SiteTemplates::catalog()) as $template) {
    $checks++;
    try {
        $doc = SiteOnboarding::build($template, ['business_name' => 'Alpha Clean', 'vertical_key' => $vertical['key'], 'tone' => 'friendly', 'generation_mode' => 'manual']);
        if (!is_array($doc)) {
            $failures[] = "$template: no document";
        }
    } catch (Throwable $e) {
        $failures[] = "$template: ".$e->getMessage();
    }
}
$base = SiteOnboarding::build((string) array_key_first(SiteTemplates::catalog()), ['business_name' => 'Alpha Clean', 'vertical_key' => $vertical['key'], 'tone' => 'friendly', 'generation_mode' => 'manual']);
foreach (['#contact' => true, '#book-now' => true, '/contact' => true, 'https://example.com/a' => true,
    'javascript:alert(1)' => false, '#"><script>' => false, '//evil.example' => false, '#' => false, 'http://example.com' => false] as $url => $allowed) {
    $checks++;
    $doc = $base;
    $doc['cta_url'] = $url;
    try {
        SiteDocument::decode(SiteDocument::encode($doc), (string) array_key_first(SiteTemplates::catalog()));
        $ok = true;
    } catch (Illuminate\Validation\ValidationException $e) {
        $ok = false;
    }
    if ($ok !== $allowed) {
        $failures[] = "cta_url $url should be ".($allowed ? 'allowed' : 'refused');
    }
}
if ($failures !== []) {
    fwrite(STDERR, "FAIL site_presets_build\n - ".implode("\n - ", $failures)."\n");
    exit(1);
}
echo "PASS site_presets_build ($checks checks)\n";
