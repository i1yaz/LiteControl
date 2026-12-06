<?php

namespace App\Http\Controllers\Backup;

use App\Domains\Backup\Actions\AddBackupScheduleAction;
use App\Domains\Backup\Actions\CreateBackupAction;
use App\Domains\Backup\Actions\RemoveBackupScheduleAction;
use App\Domains\Backup\Actions\RestoreBackupAction;
use App\Domains\Backup\Contracts\BackupDriverInterface;
use App\Domains\Backup\Models\Backup;
use App\Domains\Backup\Models\BackupSchedule;
use App\Domains\Backup\ValueObjects\BackupFrequency;
use App\Domains\Backup\ValueObjects\RetentionCount;
use App\Domains\Identity\Acl\Enums\ResellerPermission;
use App\Domains\Identity\Acl\Enums\TeamPermission;
use App\Domains\Identity\Models\User;
use App\Exceptions\System\LcCliException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Backup\CreateBackupRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class BackupController extends Controller
{
    public function __construct(
        protected BackupDriverInterface $backupDriver
    ) {}

    /**
     * Display a listing of backups and schedules.
     */
    public function index(Request $request): Response
    {
        $user = Auth::user();
        $canViewAllUsers = $user->can('viewAny', User::class);

        $backups = Backup::with('user:id,username')
            ->visibleTo($user)
            ->latest()
            ->get();

        $schedules = BackupSchedule::with('user:id,username')
            ->visibleTo($user)
            ->latest()
            ->get();

        // Also fetch filesystem backups reported by lc-cli, strictly scoped by role
        if ($user->isAdmin()) {
            $cliBackups = $this->backupDriver->listBackups(null);
        } elseif ($user->isReseller()) {
            $scopedUsernames = array_values(array_unique(array_merge(
                [$user->username],
                User::query()->where('reseller_id', $user->id)->pluck('username')->all()
            )));
            $cliBackups = $this->backupDriver->listBackups($scopedUsernames);
        } else {
            $ownerUsername = $user->effectiveAccountOwner()?->username ?? $user->username;
            $cliBackups = $this->backupDriver->listBackups($ownerUsername);
        }

        return Inertia::render('Backup/Index', [
            'backups' => $backups,
            'cliBackups' => $cliBackups,
            'schedules' => $schedules,
            'users' => $canViewAllUsers ? User::visibleTo($user)->where('role', 'user')->get(['id', 'username']) : [],
        ]);
    }

    /**
     * Create an on-demand full backup.
     */
    public function create(CreateBackupRequest $request, CreateBackupAction $createBackupAction)
    {
        $context = $request->tenantContext('user_id', ResellerPermission::BackupsManage, TeamPermission::BackupsManage);

        try {
            $backup = $createBackupAction->handle($context->owner, $context->actor, $request->ip());

            return back()->with('success', "Backup '{$backup->filename}' created successfully.");
        } catch (LcCliException $e) {
            return back()->with('error', 'Backup creation failed: '.$e->getMessage());
        } catch (\Throwable $e) {
            return back()->with('error', 'Backup creation failed: '.$e->getMessage());
        }
    }

    /**
     * Restore an existing backup archive.
     */
    public function restore(Request $request, RestoreBackupAction $restoreBackupAction)
    {
        $user = Auth::user();

        $validated = $request->validate([
            'backup_id' => ['nullable', 'integer'],
            'backup_path' => ['required_without:backup_id', 'nullable', 'string'],
        ]);

        $backup = ! empty($validated['backup_id'])
            ? Backup::findOrFail((int) $validated['backup_id'])
            : Backup::where('path', $validated['backup_path'])->firstOrFail();

        Gate::authorize('restore', $backup);

        try {
            $restoreBackupAction->handle($backup, $user, $request->ip());

            return back()->with('success', 'Backup restored successfully.');
        } catch (LcCliException $e) {
            return back()->with('error', 'Restore failed: '.$e->getMessage());
        } catch (\Throwable $e) {
            return back()->with('error', 'Restore failed: '.$e->getMessage());
        }
    }

    /**
     * Delete a backup archive.
     */
    public function destroy(Request $request, Backup $backup)
    {
        Gate::authorize('delete', $backup);

        if (file_exists($backup->path)) {
            @unlink($backup->path);
        }

        $filename = $backup->filename;
        $backup->delete();

        return back()->with('success', "Backup '{$filename}' deleted.");
    }

    /**
     * Store automated backup schedule.
     */
    public function storeSchedule(Request $request, AddBackupScheduleAction $addBackupScheduleAction)
    {
        $user = Auth::user();
        $targetOwner = $user->effectiveAccountOwner();
        if (! $targetOwner instanceof User) {
            abort(403, 'Active account ownership could not be resolved.');
        }

        $validated = $request->validate([
            'frequency' => ['required', 'in:daily,weekly,monthly'],
            'retention_count' => ['required', 'integer', 'min:1', 'max:30'],
            'destination' => ['required', 'in:local,sftp,s3'],
        ]);

        try {
            $addBackupScheduleAction->handle(
                $targetOwner,
                new BackupFrequency($validated['frequency']),
                new RetentionCount((int) $validated['retention_count']),
                $validated['destination'],
                $user,
                $request->ip()
            );

            return back()->with('success', 'Automated backup schedule configured.');
        } catch (LcCliException $e) {
            return back()->with('error', 'Failed to configure schedule: '.$e->getMessage());
        } catch (\Throwable $e) {
            return back()->with('error', 'Failed to configure schedule: '.$e->getMessage());
        }
    }

    /**
     * Delete automated backup schedule.
     */
    public function destroySchedule(
        Request $request,
        BackupSchedule $schedule,
        RemoveBackupScheduleAction $removeBackupScheduleAction
    ) {
        Gate::authorize('delete', $schedule);

        try {
            $removeBackupScheduleAction->handle($schedule, $request->user(), $request->ip());

            return back()->with('success', 'Backup schedule removed.');
        } catch (LcCliException $e) {
            return back()->with('error', 'Failed to remove schedule: '.$e->getMessage());
        } catch (\Throwable $e) {
            return back()->with('error', 'Failed to remove schedule: '.$e->getMessage());
        }
    }
}
