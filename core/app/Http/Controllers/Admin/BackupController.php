<?php

namespace App\Http\Controllers\Admin;

use App\Backup;
use App\Http\Controllers\Controller;
use App\Support\Backup\DatabaseDump;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Session;
use Throwable;

/**
 * Admin-only database backups (#76).
 *
 * Files live in storage/app/backups, which is never linked into the public web root. Downloads and
 * deletes look a backup up by its id and only ever open a file name this controller generated, so a
 * posted path cannot reach any other file. Every create, download and delete is written to the log
 * with the admin's id as an audit record. The routes sit inside the "Basic Settings" permission group,
 * the same permission that shows the Backup link in the admin menu.
 *
 * Tenant boundary: a dump holds every tenant's data, so only the built-in administrator (an admin
 * with no role) may use these actions. Admins with a role, even one that has "Basic Settings",
 * get a 403 and the attempt is logged.
 */
class BackupController extends Controller
{
    public function __construct()
    {
        $this->middleware(function ($request, $next) {
            $admin = Auth::guard('admin')->user();
            if (! $admin || $admin->role_id !== null) {
                $this->audit('denied', null, '-');
                abort(403);
            }
            return $next($request);
        });
    }

    public function index()
    {
        $data['backups'] = Backup::orderBy('id', 'DESC')->paginate(10);
        return view('admin.backup', $data);
    }

    public function store()
    {
        $filename = DatabaseDump::newFilename();
        try {
            DatabaseDump::toFile(config('database.default'), DatabaseDump::path($filename));
        } catch (Throwable $e) {
            @unlink(DatabaseDump::path($filename));
            $this->audit('failed', null, $filename, get_class($e));
            Session::flash('warning', 'The backup could not be created. Check that the database dump tool is installed on the server.');
            return back();
        }

        $backup = new Backup;
        $backup->filename = $filename;
        $backup->save();
        $this->audit('created', $backup->id, $filename);

        Session::flash('success', 'Backup saved successfully');
        return back();
    }

    public function download(Request $request)
    {
        $backup = Backup::find((int) $request->input('id'));
        $path = $backup ? DatabaseDump::existingPath((string) $backup->filename) : null;
        if ($path === null) {
            abort(404);
        }
        $this->audit('downloaded', $backup->id, $backup->filename);
        $stamp = $backup->created_at ? $backup->created_at->format('Y-m-d-His') : (string) $backup->id;
        return response()->download($path, 'backup-'.$stamp.'.sql');
    }

    public function delete($id)
    {
        $backup = Backup::find((int) $id);
        if (! $backup) {
            abort(404);
        }
        $path = DatabaseDump::existingPath((string) $backup->filename);
        if ($path !== null) {
            @unlink($path);
        }
        $this->audit('deleted', $backup->id, (string) $backup->filename);
        $backup->delete();

        Session::flash('success', 'Database sql file deleted successfully!');
        return back();
    }

    private function audit(string $action, ?int $backupId, string $filename, ?string $error = null): void
    {
        Log::info('admin.backup.'.$action, array_filter([
            'admin_id' => Auth::guard('admin')->id(),
            'backup_id' => $backupId,
            'filename' => $filename,
            'error' => $error,
        ], static fn ($v) => $v !== null));
    }
}
