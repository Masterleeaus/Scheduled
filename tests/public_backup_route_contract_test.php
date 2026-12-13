<?php
declare(strict_types=1);

/**
 * Static regression for Scheduled issue #76.
 *
 * Does not replace a disposable HTTP/Laravel route test: it prevents the
 * accidental reintroduction of an unauthenticated frontend backup route.
 * CI discovers every tests/*.php file, including this one.
 */
$path = dirname(__DIR__) . '/core/routes/web.php';
$routes = file_get_contents($path);
if ($routes === false) {
    fwrite(STDERR, "Could not inspect Scheduled web routes\n");
    exit(1);
}

$public = "Route::get('/backup', 'Front\\FrontendController@backup');";
$admin = "Route::get('/backup', 'Admin\\BackupController@index')->name('admin.backup.index');";
$guard = "Route::group(['prefix' => 'admin', 'middleware' => ['auth:admin', 'checkstatus', 'setLfmPath']], function () {";

$failures = [];
if (str_contains($routes, $public)) {
    $failures[] = 'obsolete public FrontendController backup route still registered';
}
if (substr_count($routes, "Route::get('/backup',") !== 1) {
    $failures[] = 'expected exactly one named GET backup route (authenticated admin only)';
}
if (!str_contains($routes, $admin)) {
    $failures[] = 'authenticated named admin backup route missing';
}
$guardPos = strpos($routes, $guard);
$adminPos = strpos($routes, $admin);
if ($guardPos === false || $adminPos === false || $adminPos < $guardPos) {
    $failures[] = 'admin backup route not placed after the authenticated admin group declaration';
}
$permissionGroup = "Route::group(['middleware' => 'checkpermission:Basic Settings'], function () {";
$permPos = strpos($routes, $permissionGroup, $guardPos === false ? 0 : $guardPos);
if ($permPos === false || $adminPos === false || $adminPos < $permPos
    || strpos(substr($routes, $permPos, $adminPos - $permPos), '});') !== false) {
    $failures[] = 'admin backup routes are not inside the Basic Settings permission group';
}
$controller = file_get_contents(dirname(__DIR__) . '/core/app/Http/Controllers/Admin/BackupController.php');
if ($controller === false || preg_match('/\$request->(filename|input\(\s*[\'"]filename)/', $controller)) {
    $failures[] = 'backup download must not take a file name from the request';
}
if ($controller === false || str_contains($controller, 'storage/app/public')) {
    $failures[] = 'backups must not be written under the public storage folder';
}
$dump = file_get_contents(dirname(__DIR__) . '/core/app/Support/Backup/DatabaseDump.php');
if ($dump === false || str_contains($dump, "'-p'") || preg_match('/-p%s|--password/', $dump)) {
    $failures[] = 'the database password must not be passed on the dump command line';
}
if (count($failures) > 0) {
    foreach ($failures as $failure) {
        fwrite(STDERR, "FAIL: $failure\n");
    }
    exit(1);
}

echo "PASS: only the authenticated admin backup routes are registered, behind Basic Settings, with private files\n";
