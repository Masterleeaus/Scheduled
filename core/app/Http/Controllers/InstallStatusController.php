<?php

namespace App\Http\Controllers;

/**
 * /install page. Unified mode installs from the server's command line, so this page only tells the
 * operator which command to run. Once storage/installed exists it sends visitors to the home page.
 */
class InstallStatusController extends Controller
{
    public function show()
    {
        if (is_file(storage_path('installed'))) {
            return redirect('/');
        }
        return response()->view('install', [], 503)->header('Retry-After', '300');
    }
}
