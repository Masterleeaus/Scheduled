<?php
declare(strict_types=1);

/**
 * Every 'Controller@method' route action in core/routes must point at a method
 * that exists. An orphan action returns a 500 instead of a 404 (Scheduled #76
 * found the public /backup one; the PostgreSQL boot smoke found 14 more).
 *
 * Static check: reads the route files and the controller sources, no Laravel boot.
 */
$core = dirname(__DIR__).'/core';

/**
 * Known orphan that a view still links to, so removing the route would break
 * that page. admin/portfolio/{create,edit} point a Dropzone at it; the current
 * portfolio form uploads sliders through its own field instead.
 */
$allowed = ['Admin\\PortfolioController@sliderstore'];

$failures = [];
$checked = 0;
foreach (glob($core.'/routes/*.php') as $routeFile) {
    // Ignore commented-out routes.
    $source = (string) preg_replace('~^\s*//.*$~m', '', (string) file_get_contents($routeFile));
    preg_match_all("/'((?:[A-Za-z][A-Za-z0-9]*\\\\)*[A-Z][A-Za-z0-9]*Controller)@([A-Za-z_][A-Za-z0-9_]*)'/", $source, $matches, PREG_SET_ORDER);
    foreach ($matches as [, $class, $method]) {
        $action = $class.'@'.$method;
        if (in_array($action, $allowed, true)) {
            continue;
        }
        $checked++;
        $file = $core.'/app/Http/Controllers/'.str_replace('\\', '/', $class).'.php';
        if (! is_file($file)) {
            $failures[] = basename($routeFile).': missing controller for '.$action;
            continue;
        }
        $controller = (string) file_get_contents($file);
        if (! preg_match('/function\s+'.preg_quote($method, '/').'\s*\(/i', $controller)) {
            // Fall back to inherited methods from the shared base controller or traits.
            $base = (string) file_get_contents($core.'/app/Http/Controllers/Controller.php');
            if (! preg_match('/function\s+'.preg_quote($method, '/').'\s*\(/i', $base)) {
                $failures[] = basename($routeFile).': '.$action.' has no such method';
            }
        }
    }
}

if ($checked < 100) {
    $failures[] = 'expected to check at least 100 route actions, checked '.$checked;
}
if ($failures !== []) {
    fwrite(STDERR, implode("\n", array_unique($failures))."\n");
    exit(1);
}
echo "PASS route_actions_exist ({$checked} actions)\n";
