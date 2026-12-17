@php
    use App\Services\BackupService;
    $attFolder = $stats['folders']['attachments'] ?? ['files' => 0, 'bytes' => 0, 'exists' => false];
    $recFolder = $stats['folders']['receipts'] ?? ['files' => 0, 'bytes' => 0, 'exists' => false];
@endphp

<x-app-layout>
    <div class="w-full min-h-screen bg-gray-100 p-6 md:p-8 backup-page">
        <div class="w-full space-y-6">
            <!-- Header Banner -->
            <div class="bg-white rounded-lg shadow-lg overflow-hidden">
                <div class="px-6 py-6" style="background: linear-gradient(90deg, #1d4ed8 0%, #1e40af 100%);">
                    <div class="backup-flex-between">
                        <div class="flex items-center">
                            <div class="w-12 h-12 rounded-lg flex items-center justify-center flex-shrink-0"
                                style="background-color: rgba(255,255,255,0.18); margin-right: 1rem;">
                                <i class="fas fa-database text-xl" style="color: #ffffff;"></i>
                            </div>
                            <div>
                                <h2 class="text-2xl font-bold" style="color: #ffffff; margin: 0;">Database &amp; Attachments Backup</h2>
                                <p class="text-sm mt-1" style="color: #dbeafe; margin-bottom: 0;">
                                    Read-only backup utility for Super Admins &mdash; Create, download, and manage compressed SQL &amp; split-part attachment archives.
                                </p>
                            </div>
                        </div>
                        <div class="flex items-center">
                            <span class="inline-flex items-center px-3 py-1.5 rounded-full text-xs font-semibold"
                                style="background-color: rgba(255,255,255,0.16); color: #ffffff; border: 1px solid rgba(255,255,255,0.3);">
                                <i class="fas fa-shield-alt" style="margin-right: 0.5rem;"></i>
                                Safe Mode &middot; Backup Only (No Restore)
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Flash Messages -->
            @if (session('success'))
                <div class="flex items-center p-4 rounded-lg border"
                    style="background-color: #f0fdf4; border-color: #bbf7d0; color: #166534;">
                    <i class="fas fa-check-circle text-lg flex-shrink-0" style="margin-right: 0.75rem; color: #16a34a;"></i>
                    <span class="text-sm font-medium">{{ session('success') }}</span>
                </div>
            @endif

            @if (session('error'))
                <div class="flex items-center p-4 rounded-lg border"
                    style="background-color: #fef2f2; border-color: #fecaca; color: #991b1b;">
                    <i class="fas fa-exclamation-circle text-lg flex-shrink-0" style="margin-right: 0.75rem; color: #dc2626;"></i>
                    <span class="text-sm font-medium">{{ session('error') }}</span>
                </div>
            @endif

            <!-- Active/Interrupted Staging Session Banner -->
            @if ($activeStaging)
                <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-4 p-4 rounded-lg border"
                    style="background-color: #fffbeb; border-color: #fcd34d; color: #78350f;">
                    <div class="flex items-start">
                        <i class="fas fa-exclamation-triangle text-lg mt-0.5 flex-shrink-0"
                            style="margin-right: 0.75rem; color: #d97706;"></i>
                        <div class="text-sm">
                            <p class="font-semibold" style="margin: 0; color: #78350f;">Unfinished Attachments Backup Session Detected</p>
                            <p class="mt-1" style="margin-bottom: 0; color: #92400e;">
                                Scope: <strong>{{ $activeStaging['scope'] }}</strong>
                                &middot; Progress: <strong>{{ $activeStaging['completed_parts'] }}/{{ $activeStaging['total_parts'] }} parts</strong>
                                @if ($activeStaging['created_at'])
                                    &middot; Started: {{ $activeStaging['created_at'] }}
                                @endif
                            </p>
                            <p class="text-xs mt-1" style="margin-bottom: 0; color: #b45309;">
                                If you closed your browser tab mid-backup, clear the temporary staging folder below. Your live files and previous completed backups are untouched.
                            </p>
                        </div>
                    </div>
                    <form method="POST" action="{{ route('admin.backups.attachments.cancel') }}" class="flex-shrink-0">
                        @csrf
                        <input type="hidden" name="token" value="{{ $activeStaging['token'] }}">
                        <button type="submit" class="btn-backup btn-backup-amber">
                            <i class="fas fa-broom" style="margin-right: 0.5rem;"></i>
                            Clear &amp; Reset Staging
                        </button>
                    </form>
                </div>
            @endif

            <!-- Storage & Disk Overview KPIs -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="bg-white rounded-lg shadow p-5" style="border-left: 4px solid #3b82f6;">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider" style="color: #6b7280; margin: 0;">attachments/</p>
                            <p class="text-xl font-bold mt-1" style="color: #111827; margin-bottom: 0;">{{ BackupService::formatBytes($attFolder['bytes']) }}</p>
                            <p class="text-xs mt-1" style="color: #6b7280; margin-bottom: 0;">{{ number_format($attFolder['files']) }} file(s)</p>
                        </div>
                        <div class="w-10 h-10 rounded-lg flex items-center justify-center" style="background-color: #eff6ff;">
                            <i class="fas fa-paperclip" style="color: #2563eb;"></i>
                        </div>
                    </div>
                </div>

                <div class="bg-white rounded-lg shadow p-5" style="border-left: 4px solid #6366f1;">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider" style="color: #6b7280; margin: 0;">receipts/</p>
                            <p class="text-xl font-bold mt-1" style="color: #111827; margin-bottom: 0;">{{ BackupService::formatBytes($recFolder['bytes']) }}</p>
                            <p class="text-xs mt-1" style="color: #6b7280; margin-bottom: 0;">{{ number_format($recFolder['files']) }} file(s)</p>
                        </div>
                        <div class="w-10 h-10 rounded-lg flex items-center justify-center" style="background-color: #eef2ff;">
                            <i class="fas fa-receipt" style="color: #4f46e5;"></i>
                        </div>
                    </div>
                </div>

                <div class="bg-white rounded-lg shadow p-5" style="border-left: 4px solid #10b981;">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider" style="color: #6b7280; margin: 0;">Free Disk Space</p>
                            <p class="text-xl font-bold mt-1" style="color: #111827; margin-bottom: 0;">{{ BackupService::formatBytes($stats['disk_free_bytes']) }}</p>
                            <p class="text-xs mt-1" style="color: #6b7280; margin-bottom: 0;">
                                of {{ BackupService::formatBytes($stats['disk_total_bytes']) }} total
                            </p>
                        </div>
                        <div class="w-10 h-10 rounded-lg flex items-center justify-center" style="background-color: #ecfdf5;">
                            <i class="fas fa-hdd" style="color: #059669;"></i>
                        </div>
                    </div>
                </div>

                <div class="bg-white rounded-lg shadow p-5" style="border-left: 4px solid #64748b;">
                    <div class="flex items-center justify-between">
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wider" style="color: #6b7280; margin: 0;">Stored Backups</p>
                            <p class="text-xl font-bold mt-1" style="color: #111827; margin-bottom: 0;">{{ BackupService::formatBytes($stats['existing_backup_bytes']) }}</p>
                            <p class="text-xs mt-1" style="color: #6b7280; margin-bottom: 0;">
                                {{ count($dbBackups) }} DB &middot; {{ count($attachmentBatches) }} attachment set(s)
                            </p>
                        </div>
                        <div class="w-10 h-10 rounded-lg flex items-center justify-center" style="background-color: #f1f5f9;">
                            <i class="fas fa-archive" style="color: #475569;"></i>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Action Cards: Database Backup + Split-Part Attachments Backup -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <!-- Database Backup Action Card -->
                <div class="bg-white rounded-lg shadow-lg overflow-hidden flex flex-col">
                    <div class="px-6 py-4 bg-gray-50 border-b border-gray-200 flex items-center justify-between gap-2">
                        <div class="flex items-center">
                            <i class="fas fa-database" style="color: #2563eb; margin-right: 0.625rem;"></i>
                            <h3 class="text-base font-semibold text-gray-900" style="margin: 0;">1. Database Backup (.sql.gz)</h3>
                        </div>
                        <span class="text-xs px-2.5 py-1 rounded-full font-semibold"
                            style="background-color: #dbeafe; color: #1e40af;">
                            {{ strtoupper($stats['db_driver']) }}
                        </span>
                    </div>
                    <div class="p-6 flex-1 flex flex-col justify-between space-y-5">
                        <div class="space-y-3 text-sm text-gray-600">
                            <p style="margin: 0;">
                                Creates a full, compressed SQL snapshot of the active Ticketing database
                                (<code class="px-1.5 py-0.5 bg-gray-100 rounded text-xs text-gray-800">{{ $stats['db_database'] }}</code>)
                                using pure-PHP unbuffered streaming.
                            </p>
                            <ul class="space-y-1.5 text-xs text-gray-600" style="list-style: none; padding-left: 0; margin: 0;">
                                <li class="flex items-center">
                                    <i class="fas fa-check" style="color: #059669; margin-right: 0.5rem; width: 1rem;"></i>
                                    Non-locking consistent snapshot &mdash; live users are never blocked
                                </li>
                                <li class="flex items-center">
                                    <i class="fas fa-check" style="color: #059669; margin-right: 0.5rem; width: 1rem;"></i>
                                    Atomic temp write &mdash; partial files are auto-deleted on error
                                </li>
                                <li class="flex items-center">
                                    <i class="fas fa-check" style="color: #059669; margin-right: 0.5rem; width: 1rem;"></i>
                                    Gzip compressed (<code class="text-xs">.sql.gz</code>) for fast download
                                </li>
                            </ul>
                        </div>

                        <form method="POST" action="{{ route('admin.backups.database.create') }}" id="db-backup-form">
                            @csrf
                            <button type="submit" id="db-backup-btn"
                                @disabled(!$stats['zlib_available'])
                                class="btn-backup btn-backup-blue w-full py-3">
                                <i class="fas fa-download" id="db-backup-icon" style="margin-right: 0.5rem;"></i>
                                <span id="db-backup-label">Create Database Backup (.sql.gz)</span>
                            </button>
                            @if (!$stats['zlib_available'])
                                <p class="text-xs text-red-600 mt-2">PHP zlib extension is unavailable on this server.</p>
                            @endif
                        </form>
                    </div>
                </div>

                <!-- Attachments Backup Action Card -->
                <div class="bg-white rounded-lg shadow-lg overflow-hidden flex flex-col">
                    <div class="px-6 py-4 bg-gray-50 border-b border-gray-200 flex items-center justify-between gap-2">
                        <div class="flex items-center">
                            <i class="fas fa-file-archive" style="color: #4f46e5; margin-right: 0.625rem;"></i>
                            <h3 class="text-base font-semibold text-gray-900" style="margin: 0;">2. Attachments Backup (Split-Part .zip)</h3>
                        </div>
                        <span class="text-xs px-2.5 py-1 rounded-full font-semibold"
                            style="background-color: #e0e7ff; color: #3730a3;">
                            Max {{ $stats['max_part_mb'] }} MB / {{ number_format($stats['max_part_files']) }} files per part
                        </span>
                    </div>
                    <div class="p-6 flex-1 flex flex-col justify-between space-y-4">
                        <div class="space-y-3">
                            <p class="text-sm text-gray-600" style="margin: 0;">
                                Packs <code class="px-1.5 py-0.5 bg-gray-100 rounded text-xs text-gray-800">storage/app/public/</code>
                                read-only into independent STORE-mode <code class="text-xs">.zip</code> parts one step at a time (safe against Cloudflare timeouts &amp; low RAM).
                            </p>

                            <!-- Scope Selector -->
                            <div>
                                <label for="att-scope" class="block text-xs font-semibold uppercase tracking-wider mb-1.5" style="color: #374151;">
                                    Folders to Back Up
                                </label>
                                <select id="att-scope"
                                    class="w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-800">
                                    <option value="all">
                                        All (attachments/ + receipts/) &mdash; {{ number_format($stats['total_files']) }} files ({{ BackupService::formatBytes($stats['total_bytes']) }})
                                    </option>
                                    <option value="attachments">
                                        attachments/ only &mdash; {{ number_format($attFolder['files']) }} files ({{ BackupService::formatBytes($attFolder['bytes']) }})
                                    </option>
                                    <option value="receipts">
                                        receipts/ only &mdash; {{ number_format($recFolder['files']) }} files ({{ BackupService::formatBytes($recFolder['bytes']) }})
                                    </option>
                                </select>
                            </div>

                            <!-- Replace Previous Checkbox -->
                            <label class="flex items-start gap-2 text-xs text-gray-600 cursor-pointer select-none">
                                <input type="checkbox" id="att-replace-previous" checked
                                    style="margin-top: 2px; accent-color: #4f46e5;">
                                <span>
                                    Auto-replace previous attachment backup of the same scope <strong>only after</strong> all new parts finish cleanly (keeps server disk usage low).
                                </span>
                            </label>
                        </div>

                        <!-- Live Chunk Progress Container -->
                        <div id="att-progress-box" class="hidden rounded-lg p-4 space-y-3 border"
                            style="background-color: #eef2ff; border-color: #c7d2fe; margin-top: 0.75rem;">
                            <div class="flex items-center justify-between text-xs font-semibold" style="color: #312e81;">
                                <span id="att-progress-status">Initializing backup...</span>
                                <span id="att-progress-percent">0%</span>
                            </div>
                            <div class="w-full rounded-full overflow-hidden" style="background-color: #c7d2fe; height: 10px;">
                                <div id="att-progress-bar" class="rounded-full transition-all duration-300"
                                    style="background-color: #4f46e5; height: 10px; width: 0%;"></div>
                            </div>
                            <div id="att-progress-log" class="max-h-28 overflow-y-auto text-xs font-mono space-y-1"
                                style="color: #3730a3;"></div>
                            <div class="flex justify-end">
                                <button type="button" id="att-cancel-btn" class="btn-backup btn-backup-red text-xs px-3 py-1.5">
                                    <i class="fas fa-times" style="margin-right: 0.375rem;"></i>
                                    Cancel Backup
                                </button>
                            </div>
                        </div>

                        <!-- Inline Alert for AJAX Status -->
                        <div id="att-alert-box" class="hidden rounded-lg p-3 text-xs font-medium border" style="margin-top: 0.75rem;"></div>

                        <div style="margin-top: 1rem;">
                            <button type="button" id="att-start-btn"
                                @disabled(!$stats['zip_available'] || $stats['total_files'] === 0)
                                class="btn-backup btn-backup-indigo w-full py-3">
                                <i class="fas fa-file-archive" id="att-start-icon" style="margin-right: 0.5rem;"></i>
                                <span id="att-start-label">Start Attachments Backup (.zip)</span>
                            </button>
                            @if (!$stats['zip_available'])
                                <p class="text-xs text-red-600 mt-2">PHP ZipArchive extension is unavailable on this server.</p>
                            @elseif ($stats['total_files'] === 0)
                                <p class="text-xs text-gray-500 mt-2">No files currently exist inside storage/app/public/attachments or receipts.</p>
                            @endif
                        </div>
                    </div>
                </div>
            </div>

            <!-- Database Backups Archive Table -->
            <div class="bg-white rounded-lg shadow-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-gray-900" style="margin: 0;">Database Backups (.sql.gz)</h3>
                        <p class="text-xs text-gray-500 mt-0.5" style="margin-bottom: 0;">Stored securely outside public web paths in storage/app/backups/db/</p>
                    </div>
                    <span class="text-xs font-semibold px-2.5 py-1 rounded-full bg-gray-100 text-gray-700">
                        {{ count($dbBackups) }} file(s)
                    </span>
                </div>

                @if (empty($dbBackups))
                    <div class="px-6 py-10 text-center text-gray-500">
                        <i class="fas fa-database text-3xl text-gray-300 mb-2"></i>
                        <p class="text-sm font-medium" style="margin: 0;">No database backups yet</p>
                        <p class="text-xs text-gray-400 mt-1" style="margin-bottom: 0;">Click "Create Database Backup (.sql.gz)" above to generate your first snapshot.</p>
                    </div>
                @else
                    <div class="overflow-x-auto">
                        <table class="w-full">
                            <thead class="bg-gray-50 border-b border-gray-200">
                                <tr>
                                    <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Filename</th>
                                    <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Size</th>
                                    <th class="px-6 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Created At</th>
                                    <th class="px-6 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Actions</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-gray-200 bg-white">
                                @foreach ($dbBackups as $backup)
                                    <tr class="hover:bg-gray-50 transition-colors">
                                        <td class="px-6 py-3.5 text-sm font-mono text-gray-900">
                                            <i class="fas fa-file-code" style="color: #2563eb; margin-right: 0.5rem;"></i>
                                            {{ $backup['filename'] }}
                                        </td>
                                        <td class="px-6 py-3.5 text-sm text-gray-700">
                                            {{ BackupService::formatBytes($backup['size_bytes']) }}
                                        </td>
                                        <td class="px-6 py-3.5 text-sm text-gray-600">
                                            {{ $backup['created_at'] }}
                                        </td>
                                        <td class="px-6 py-3.5 text-right whitespace-nowrap">
                                            <a href="{{ route('admin.backups.download', ['type' => 'db', 'filename' => $backup['filename']]) }}"
                                                class="btn-backup btn-backup-blue text-xs px-3 py-1.5" style="margin-right: 0.5rem;">
                                                <i class="fas fa-download" style="margin-right: 0.375rem;"></i>
                                                Download
                                            </a>
                                            <form method="POST"
                                                action="{{ route('admin.backups.destroy', ['type' => 'db', 'filename' => $backup['filename']]) }}"
                                                class="inline"
                                                onsubmit="return confirm('Delete database backup {{ $backup['filename'] }} from server?');">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn-backup btn-backup-red-outline text-xs px-3 py-1.5">
                                                    <i class="fas fa-trash-alt" style="margin-right: 0.375rem;"></i>
                                                    Delete
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            <!-- Attachments Backups Grouped by Batch -->
            <div class="bg-white rounded-lg shadow-lg overflow-hidden">
                <div class="px-6 py-4 border-b border-gray-200 flex items-center justify-between">
                    <div>
                        <h3 class="text-base font-semibold text-gray-900" style="margin: 0;">Attachments Backups (.zip Parts)</h3>
                        <p class="text-xs text-gray-500 mt-0.5" style="margin-bottom: 0;">Download all parts in a set, then delete the set from the server to reclaim disk space</p>
                    </div>
                    <span class="text-xs font-semibold px-2.5 py-1 rounded-full bg-gray-100 text-gray-700">
                        {{ count($attachmentBatches) }} set(s)
                    </span>
                </div>

                @if (empty($attachmentBatches))
                    <div class="px-6 py-10 text-center text-gray-500">
                        <i class="fas fa-file-archive text-3xl text-gray-300 mb-2"></i>
                        <p class="text-sm font-medium" style="margin: 0;">No attachment backups yet</p>
                        <p class="text-xs text-gray-400 mt-1" style="margin-bottom: 0;">Select a scope above and click "Start Attachments Backup (.zip)".</p>
                    </div>
                @else
                    <div class="divide-y divide-gray-200">
                        @foreach ($attachmentBatches as $batch)
                            <div class="p-6" style="display: flex; flex-direction: column; gap: 0.75rem;">
                                <div class="backup-flex-between">
                                    <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem;">
                                        <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-semibold uppercase"
                                            style="background-color: #e0e7ff; color: #3730a3;">
                                            {{ $batch['scope'] }}
                                        </span>
                                        <span class="text-sm font-semibold text-gray-900 font-mono">
                                            Batch {{ $batch['batch_id'] }}
                                        </span>
                                        <span class="text-xs text-gray-500">
                                            &middot; {{ $batch['present_parts'] }}/{{ $batch['total_parts'] }} part(s)
                                            &middot; {{ BackupService::formatBytes($batch['total_size_bytes']) }} total
                                            &middot; {{ $batch['created_at'] }}
                                        </span>
                                    </div>
                                    <form method="POST"
                                        action="{{ route('admin.backups.attachments.destroy-batch', ['scope' => $batch['scope'], 'batchId' => $batch['batch_id']]) }}"
                                        onsubmit="return confirm('Delete all {{ $batch['present_parts'] }} part(s) of batch {{ $batch['batch_id'] }} from server?');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn-backup btn-backup-red text-xs px-3 py-1.5">
                                            <i class="fas fa-trash-alt" style="margin-right: 0.375rem;"></i>
                                            Delete All Parts
                                        </button>
                                    </form>
                                </div>

                                <div class="overflow-x-auto border border-gray-200 rounded-lg">
                                    <table class="w-full">
                                        <thead class="bg-gray-50 border-b border-gray-200">
                                            <tr>
                                                <th class="px-4 py-2.5 text-left text-xs font-semibold text-gray-500 uppercase">Part</th>
                                                <th class="px-4 py-2.5 text-left text-xs font-semibold text-gray-500 uppercase">Filename</th>
                                                <th class="px-4 py-2.5 text-left text-xs font-semibold text-gray-500 uppercase">Size</th>
                                                <th class="px-4 py-2.5 text-right text-xs font-semibold text-gray-500 uppercase">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody class="divide-y divide-gray-100 bg-white">
                                            @foreach ($batch['parts'] as $part)
                                                <tr class="hover:bg-gray-50">
                                                    <td class="px-4 py-2.5 text-xs font-semibold whitespace-nowrap" style="color: #4338ca;">
                                                        Part {{ $part['part_number'] }} / {{ $part['total_parts'] }}
                                                    </td>
                                                    <td class="px-4 py-2.5 text-xs font-mono text-gray-800">
                                                        <i class="fas fa-file-archive" style="color: #4f46e5; margin-right: 0.375rem;"></i>
                                                        {{ $part['filename'] }}
                                                    </td>
                                                    <td class="px-4 py-2.5 text-xs text-gray-700 whitespace-nowrap">
                                                        {{ BackupService::formatBytes($part['size_bytes']) }}
                                                    </td>
                                                    <td class="px-4 py-2.5 text-right whitespace-nowrap">
                                                        <a href="{{ route('admin.backups.download', ['type' => 'attachments', 'filename' => $part['filename']]) }}"
                                                            class="btn-backup btn-backup-indigo text-xs px-3 py-1" style="margin-right: 0.375rem;">
                                                            <i class="fas fa-download" style="margin-right: 0.375rem;"></i>
                                                            Download
                                                        </a>
                                                        <form method="POST"
                                                            action="{{ route('admin.backups.destroy', ['type' => 'attachments', 'filename' => $part['filename']]) }}"
                                                            class="inline"
                                                            onsubmit="return confirm('Delete {{ $part['filename'] }} from server?');">
                                                            @csrf
                                                            @method('DELETE')
                                                            <button type="submit" class="btn-backup btn-backup-red-outline text-xs px-2.5 py-1" title="Delete part">
                                                                <i class="fas fa-trash-alt"></i>
                                                            </button>
                                                        </form>
                                                    </td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>

            <!-- Notes & CLI Fallback Info Box -->
            <div class="rounded-lg p-5 border" style="background-color: #eff6ff; border-color: #bfdbfe;">
                <div class="flex items-start">
                    <i class="fas fa-info-circle text-lg mt-0.5 flex-shrink-0" style="color: #2563eb; margin-right: 0.75rem;"></i>
                    <div class="text-xs space-y-1.5" style="color: #1e3a8a;">
                        <p class="font-semibold text-sm" style="margin: 0; color: #1e3a8a;">Operational Notes &amp; CLI Fallback</p>
                        <p style="margin: 0;">
                            <strong>Extracting Split Parts:</strong> Every <code class="px-1 rounded" style="background-color: rgba(255,255,255,0.85);">.zip</code> part is a standalone standard zip archive preserving relative paths (<code class="px-1 rounded" style="background-color: rgba(255,255,255,0.85);">attachments/...</code> and <code class="px-1 rounded" style="background-color: rgba(255,255,255,0.85);">receipts/...</code>). Simply extract all parts into <code class="px-1 rounded" style="background-color: rgba(255,255,255,0.85);">storage/app/public/</code>.
                        </p>
                        <p style="margin: 0;">
                            <strong>CLI Fallback (for very large archives or scheduled cron):</strong>
                            <code class="px-1.5 py-0.5 rounded font-mono" style="background-color: rgba(255,255,255,0.85); color: #172554;">php artisan ticketing:backup --db --attachments --scope=all</code>
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <style>
        .backup-page .backup-flex-between {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
        }
        .backup-page code {
            color: #1f2937;
            background-color: #f3f4f6;
            padding: 0.1rem 0.35rem;
            border-radius: 0.25rem;
            font-size: 0.85em;
        }
        .backup-page .btn-backup {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: 600;
            font-size: 0.875rem;
            border-radius: 0.5rem;
            padding: 0.5rem 1rem;
            border: 1px solid transparent;
            text-decoration: none;
            cursor: pointer;
            transition: background-color 0.15s ease, opacity 0.15s ease;
        }
        .backup-page .btn-backup:disabled {
            opacity: 0.55;
            cursor: not-allowed;
        }
        .backup-page .btn-backup-blue {
            background-color: #2563eb;
            color: #ffffff;
        }
        .backup-page .btn-backup-blue:hover:not(:disabled) {
            background-color: #1d4ed8;
            color: #ffffff;
        }
        .backup-page .btn-backup-indigo {
            background-color: #4f46e5;
            color: #ffffff;
        }
        .backup-page .btn-backup-indigo:hover:not(:disabled) {
            background-color: #4338ca;
            color: #ffffff;
        }
        .backup-page .btn-backup-red {
            background-color: #dc2626;
            color: #ffffff;
        }
        .backup-page .btn-backup-red:hover:not(:disabled) {
            background-color: #b91c1c;
            color: #ffffff;
        }
        .backup-page .btn-backup-amber {
            background-color: #d97706;
            color: #ffffff;
        }
        .backup-page .btn-backup-amber:hover:not(:disabled) {
            background-color: #b45309;
            color: #ffffff;
        }
        .backup-page .btn-backup-red-outline {
            background-color: #fef2f2;
            border-color: #fecaca;
            color: #b91c1c;
        }
        .backup-page .btn-backup-red-outline:hover:not(:disabled) {
            background-color: #fee2e2;
            color: #991b1b;
        }
    </style>

    @push('scripts')
        <script>
            (function () {
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

                // Prevent double-submit on Database Backup form
                const dbForm = document.getElementById('db-backup-form');
                const dbBtn = document.getElementById('db-backup-btn');
                const dbIcon = document.getElementById('db-backup-icon');
                const dbLabel = document.getElementById('db-backup-label');

                if (dbForm && dbBtn) {
                    dbForm.addEventListener('submit', function () {
                        dbBtn.disabled = true;
                        if (dbIcon) dbIcon.className = 'fas fa-spinner fa-spin';
                        if (dbLabel) dbLabel.textContent = 'Creating Database Backup... Please wait';
                    });
                }

                // Chunked Split-Part Attachments Backup Runner
                const startBtn = document.getElementById('att-start-btn');
                const startIcon = document.getElementById('att-start-icon');
                const startLabel = document.getElementById('att-start-label');
                const scopeSelect = document.getElementById('att-scope');
                const replaceCheckbox = document.getElementById('att-replace-previous');
                const progressBox = document.getElementById('att-progress-box');
                const progressStatus = document.getElementById('att-progress-status');
                const progressPercent = document.getElementById('att-progress-percent');
                const progressBar = document.getElementById('att-progress-bar');
                const progressLog = document.getElementById('att-progress-log');
                const cancelBtn = document.getElementById('att-cancel-btn');
                const alertBox = document.getElementById('att-alert-box');

                const routes = {
                    init: @json(route('admin.backups.attachments.init')),
                    part: @json(route('admin.backups.attachments.part')),
                    finalize: @json(route('admin.backups.attachments.finalize')),
                    cancel: @json(route('admin.backups.attachments.cancel')),
                };

                let running = false;
                let cancelled = false;
                let currentToken = null;

                function formatBytes(bytes) {
                    if (!bytes || bytes <= 0) return '0 B';
                    const units = ['B', 'KB', 'MB', 'GB'];
                    const pow = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
                    return (bytes / Math.pow(1024, pow)).toFixed(pow === 0 ? 0 : 2) + ' ' + units[pow];
                }

                function showAlert(type, message) {
                    alertBox.style.backgroundColor = type === 'error' ? '#fef2f2' : '#f0fdf4';
                    alertBox.style.borderColor = type === 'error' ? '#fecaca' : '#bbf7d0';
                    alertBox.style.color = type === 'error' ? '#991b1b' : '#166534';
                    alertBox.textContent = message;
                    alertBox.classList.remove('hidden');
                }

                function appendLog(line) {
                    const div = document.createElement('div');
                    div.textContent = line;
                    progressLog.appendChild(div);
                    progressLog.scrollTop = progressLog.scrollHeight;
                }

                function setProgress(percent, text) {
                    const p = Math.max(0, Math.min(100, percent));
                    progressBar.style.width = p + '%';
                    progressPercent.textContent = p + '%';
                    progressStatus.textContent = text;
                }

                async function postJson(url, payload) {
                    const res = await fetch(url, {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            'Accept': 'application/json',
                            'X-CSRF-TOKEN': csrfToken,
                        },
                        body: JSON.stringify(payload),
                    });

                    let data = null;
                    try {
                        data = await res.json();
                    } catch (e) {
                        throw new Error('Server returned an unexpected non-JSON response (HTTP ' + res.status + ').');
                    }

                    if (!res.ok || !data || data.ok === false) {
                        throw new Error((data && data.message) ? data.message : ('Request failed with HTTP ' + res.status));
                    }

                    return data.data;
                }

                async function cleanupToken(token) {
                    if (!token) return;
                    try {
                        await fetch(routes.cancel, {
                            method: 'POST',
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': csrfToken,
                            },
                            body: JSON.stringify({ token }),
                        });
                    } catch (e) {
                        // Best-effort cleanup
                    }
                }

                function resetControls() {
                    running = false;
                    currentToken = null;
                    if (startBtn) startBtn.disabled = false;
                    if (scopeSelect) scopeSelect.disabled = false;
                    if (replaceCheckbox) replaceCheckbox.disabled = false;
                    if (startIcon) startIcon.className = 'fas fa-file-archive';
                    if (startLabel) startLabel.textContent = 'Start Attachments Backup (.zip)';
                    if (cancelBtn) {
                        cancelBtn.disabled = false;
                        cancelBtn.innerHTML = '<i class="fas fa-times" style="margin-right: 0.375rem;"></i>Cancel Backup';
                    }
                }

                if (cancelBtn) {
                    cancelBtn.addEventListener('click', async function () {
                        if (!running) return;
                        cancelled = true;
                        cancelBtn.disabled = true;
                        cancelBtn.innerHTML = '<i class="fas fa-spinner fa-spin" style="margin-right: 0.375rem;"></i>Cancelling...';
                        appendLog('Cancellation requested — cleaning up staging folder...');
                    });
                }

                if (startBtn) {
                    startBtn.addEventListener('click', async function () {
                        if (running) return;

                        running = true;
                        cancelled = false;
                        currentToken = null;

                        alertBox.classList.add('hidden');
                        progressLog.innerHTML = '';
                        progressBox.classList.remove('hidden');

                        startBtn.disabled = true;
                        scopeSelect.disabled = true;
                        replaceCheckbox.disabled = true;
                        startIcon.className = 'fas fa-spinner fa-spin';
                        startLabel.textContent = 'Backing up attachments...';

                        try {
                            const scope = scopeSelect.value;
                            const replacePrevious = replaceCheckbox.checked;

                            setProgress(2, 'Scanning ' + scope + ' files & verifying free disk space...');
                            const initData = await postJson(routes.init, { scope });
                            currentToken = initData.token;

                            appendLog(
                                'Planned ' + initData.total_parts + ' part(s) for '
                                + initData.total_files.toLocaleString() + ' file(s) ('
                                + formatBytes(initData.total_bytes) + ').'
                            );

                            for (let part = 1; part <= initData.total_parts; part++) {
                                if (cancelled) {
                                    await cleanupToken(currentToken);
                                    progressBox.classList.add('hidden');
                                    showAlert('error', 'Attachments backup cancelled. Temporary staging files were removed cleanly.');
                                    resetControls();
                                    return;
                                }

                                setProgress(
                                    Math.round(((part - 1) / initData.total_parts) * 95),
                                    'Building Part ' + part + ' of ' + initData.total_parts + '...'
                                );

                                const partData = await postJson(routes.part, {
                                    token: currentToken,
                                    part: part,
                                });

                                appendLog(
                                    'Part ' + partData.part_number + '/' + partData.total_parts
                                    + ' ready: ' + partData.filename
                                    + ' (' + formatBytes(partData.size_bytes) + ', '
                                    + partData.files_added.toLocaleString() + ' files)'
                                );
                            }

                            if (cancelled) {
                                await cleanupToken(currentToken);
                                progressBox.classList.add('hidden');
                                showAlert('error', 'Attachments backup cancelled before publish. Temporary files were cleaned up.');
                                resetControls();
                                return;
                            }

                            setProgress(98, 'Verifying all parts & publishing backup...');
                            const finalData = await postJson(routes.finalize, {
                                token: currentToken,
                                replace_previous: replacePrevious,
                            });

                            setProgress(100, 'Completed! Refreshing backup list...');
                            appendLog(
                                'Published ' + finalData.total_parts + ' part(s) ('
                                + formatBytes(finalData.total_size_bytes) + '). Reloading...'
                            );

                            currentToken = null;
                            setTimeout(function () {
                                window.location.reload();
                            }, 700);
                        } catch (err) {
                            if (currentToken) {
                                await cleanupToken(currentToken);
                            }
                            progressBox.classList.add('hidden');
                            const cleanMsg = (err.message || 'Unknown error').replace(/\.+$/, '');
                            showAlert('error', 'Attachments backup failed: ' + cleanMsg + ' — staging cleaned up, live files untouched.');
                            resetControls();
                        }
                    });
                }
            })();
        </script>
    @endpush
</x-app-layout>
