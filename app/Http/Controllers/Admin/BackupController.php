<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\BackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class BackupController extends Controller
{
    public function __construct(
        private readonly BackupService $backupService
    ) {
    }

    private function checkSuperAdmin(): void
    {
        if (!Auth::user() || !Auth::user()->isSuperAdmin()) {
            abort(403, 'Only Super Admins can access database and attachment backups.');
        }
    }

    /**
     * Display Database & Attachments Backup management page.
     */
    public function index()
    {
        $this->checkSuperAdmin();

        $this->backupService->cleanupStaleArtifacts();

        $stats = $this->backupService->getStorageStats();
        $dbBackups = $this->backupService->listDatabaseBackups();
        $attachmentBatches = $this->backupService->listAttachmentBackupBatches();
        $activeStaging = $this->backupService->getActiveStagingInfo();

        return view('admin.backups.index', compact(
            'stats',
            'dbBackups',
            'attachmentBatches',
            'activeStaging'
        ));
    }

    /**
     * Create a new compressed SQL database backup (.sql.gz).
     */
    public function createDatabase(): RedirectResponse
    {
        $this->checkSuperAdmin();

        try {
            $result = $this->backupService->createDatabaseBackup();

            return redirect()
                ->route('admin.backups.index')
                ->with('success', sprintf(
                    'Database backup created: %s (%s, %d tables, %d rows in %.2fs).',
                    $result['filename'],
                    BackupService::formatBytes($result['size_bytes']),
                    $result['tables_count'],
                    $result['rows_count'],
                    $result['duration_ms'] / 1000
                ));
        } catch (Throwable $e) {
            Log::error('Ticketing DB backup failed', ['error' => $e->getMessage()]);

            return redirect()
                ->route('admin.backups.index')
                ->with('error', 'Database backup failed: ' . $e->getMessage());
        }
    }

    /**
     * Step 1 (AJAX): Initialize a chunked split-part attachments backup.
     */
    public function initAttachments(Request $request): JsonResponse
    {
        $this->checkSuperAdmin();

        $validated = $request->validate([
            'scope' => 'required|in:all,attachments,receipts',
        ]);

        try {
            $result = $this->backupService->initAttachmentsBackup($validated['scope']);
            return response()->json(['ok' => true, 'data' => $result]);
        } catch (Throwable $e) {
            Log::warning('Ticketing attachments backup init failed', ['error' => $e->getMessage()]);
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    /**
     * Step 2 (AJAX): Build one ~200 MB / 2,000-file zip part in staging.
     */
    public function processAttachmentsPart(Request $request): JsonResponse
    {
        $this->checkSuperAdmin();

        $validated = $request->validate([
            'token' => ['required', 'string', 'regex:/^[a-f0-9]{24}$/'],
            'part' => ['required', 'integer', 'min:1'],
        ]);

        try {
            $result = $this->backupService->processAttachmentsPart(
                $validated['token'],
                (int) $validated['part']
            );
            return response()->json(['ok' => true, 'data' => $result]);
        } catch (Throwable $e) {
            Log::error('Ticketing attachments backup part failed', [
                'part' => $validated['part'],
                'error' => $e->getMessage(),
            ]);
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Step 3 (AJAX): Verify all parts, publish atomically, and clean up staging.
     */
    public function finalizeAttachments(Request $request): JsonResponse
    {
        $this->checkSuperAdmin();

        $validated = $request->validate([
            'token' => ['required', 'string', 'regex:/^[a-f0-9]{24}$/'],
            'replace_previous' => ['nullable', 'boolean'],
        ]);

        try {
            $replacePrevious = array_key_exists('replace_previous', $validated)
                ? (bool) $validated['replace_previous']
                : true;

            $result = $this->backupService->finalizeAttachmentsBackup(
                $validated['token'],
                $replacePrevious
            );

            return response()->json(['ok' => true, 'data' => $result]);
        } catch (Throwable $e) {
            Log::error('Ticketing attachments backup finalize failed', ['error' => $e->getMessage()]);
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Cancel an in-progress (or abandoned) attachments backup staging session.
     */
    public function cancelAttachments(Request $request): JsonResponse|RedirectResponse
    {
        $this->checkSuperAdmin();

        $validated = $request->validate([
            'token' => ['required', 'string', 'regex:/^[a-f0-9]{24}$/'],
        ]);

        try {
            $this->backupService->cancelAttachmentsBackup($validated['token']);

            if ($request->expectsJson()) {
                return response()->json(['ok' => true]);
            }

            return redirect()
                ->route('admin.backups.index')
                ->with('success', 'Unfinished attachments backup staging session was cleared safely.');
        } catch (Throwable $e) {
            if ($request->expectsJson()) {
                return response()->json(['ok' => false, 'message' => $e->getMessage()], 422);
            }

            return redirect()
                ->route('admin.backups.index')
                ->with('error', 'Failed to cancel staging session: ' . $e->getMessage());
        }
    }

    /**
     * Download a completed database (.sql.gz) or attachment part (.zip) archive.
     */
    public function download(string $type, string $filename): BinaryFileResponse
    {
        $this->checkSuperAdmin();

        try {
            $path = $this->backupService->resolveBackupFile($type, $filename);
        } catch (Throwable $e) {
            abort(404, $e->getMessage());
        }

        $contentType = $type === 'db' ? 'application/gzip' : 'application/zip';

        return response()->download($path, basename($path), [
            'Content-Type' => $contentType,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ]);
    }

    /**
     * Delete a single backup archive file.
     */
    public function destroy(string $type, string $filename): RedirectResponse
    {
        $this->checkSuperAdmin();

        try {
            $this->backupService->deleteBackupFile($type, $filename);

            return redirect()
                ->route('admin.backups.index')
                ->with('success', "Backup file '{$filename}' deleted.");
        } catch (Throwable $e) {
            return redirect()
                ->route('admin.backups.index')
                ->with('error', 'Delete failed: ' . $e->getMessage());
        }
    }

    /**
     * Delete all .zip parts of an attachment backup batch at once.
     */
    public function destroyBatch(string $scope, string $batchId): RedirectResponse
    {
        $this->checkSuperAdmin();

        try {
            $deleted = $this->backupService->deleteAttachmentBatch($scope, $batchId);

            return redirect()
                ->route('admin.backups.index')
                ->with('success', "Deleted {$deleted} attachment backup part(s) for batch {$batchId}.");
        } catch (Throwable $e) {
            return redirect()
                ->route('admin.backups.index')
                ->with('error', 'Failed to delete attachment batch: ' . $e->getMessage());
        }
    }
}
