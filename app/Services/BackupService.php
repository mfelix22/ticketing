<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use PDO;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

class BackupService
{
    public const DEFAULT_MAX_PART_BYTES = 200 * 1024 * 1024; // 200 MB per zip part
    public const DEFAULT_MAX_PART_FILES = 2000;              // 2,000 files per zip part
    public const DEFAULT_MIN_DISK_HEADROOM = 1024 * 1024 * 1024; // 1 GB safety buffer
    public const DEFAULT_MIN_DB_FREE_BYTES = 512 * 1024 * 1024;  // 512 MB safety buffer
    public const STALE_STAGING_SECONDS = 3600;               // 1 hour
    public const ACTIVE_STAGING_GRACE_SECONDS = 600;         // 10 minutes heartbeat window

    public const VALID_SCOPES = [
        'all' => ['attachments', 'receipts'],
        'attachments' => ['attachments'],
        'receipts' => ['receipts'],
    ];

    private string $backupDir;
    private string $publicStorageDir;
    private int $minDiskHeadroomBytes;
    private int $minDbFreeBytes;

    public function __construct(
        ?string $backupDir = null,
        ?string $publicStorageDir = null,
        ?int $minDiskHeadroomBytes = null,
        ?int $minDbFreeBytes = null,
    ) {
        $this->backupDir = rtrim($backupDir ?? storage_path('app/backups'), '/\\');
        $this->publicStorageDir = rtrim($publicStorageDir ?? storage_path('app/public'), '/\\');
        $this->minDiskHeadroomBytes = $minDiskHeadroomBytes ?? self::DEFAULT_MIN_DISK_HEADROOM;
        $this->minDbFreeBytes = $minDbFreeBytes ?? self::DEFAULT_MIN_DB_FREE_BYTES;
    }

    public function getBackupDir(): string
    {
        return $this->backupDir;
    }

    public function getDbBackupDir(): string
    {
        return $this->backupDir . DIRECTORY_SEPARATOR . 'db';
    }

    public function getAttachmentsBackupDir(): string
    {
        return $this->backupDir . DIRECTORY_SEPARATOR . 'attachments';
    }

    /**
     * Ensure backup directories exist and are blocked from direct Apache HTTP access.
     */
    public function ensureBackupDirs(): void
    {
        foreach ([$this->backupDir, $this->getDbBackupDir(), $this->getAttachmentsBackupDir()] as $dir) {
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException("Unable to create backup directory: {$dir}");
            }
        }

        // Defense-in-depth: block direct web access since Dockerfile serves /var/www/html as DocumentRoot
        $htaccessPath = $this->backupDir . DIRECTORY_SEPARATOR . '.htaccess';
        if (!file_exists($htaccessPath)) {
            $htaccessContent = "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";
            @file_put_contents($htaccessPath, $htaccessContent);
        }

        $gitignorePath = $this->backupDir . DIRECTORY_SEPARATOR . '.gitignore';
        if (!file_exists($gitignorePath)) {
            @file_put_contents($gitignorePath, "*\n!.gitignore\n!.htaccess\n");
        }
    }

    /**
     * Sweep abandoned staging folders and temp files older than STALE_STAGING_SECONDS.
     */
    public function cleanupStaleArtifacts(): int
    {
        $this->ensureBackupDirs();
        $cleaned = 0;
        $cutoff = time() - self::STALE_STAGING_SECONDS;

        // Clean stale .tmp_* files in db/
        foreach (glob($this->getDbBackupDir() . DIRECTORY_SEPARATOR . '.tmp_*') ?: [] as $tmpFile) {
            if (is_file($tmpFile) && (@filemtime($tmpFile) ?: 0) < $cutoff) {
                if (@unlink($tmpFile)) {
                    $cleaned++;
                }
            }
        }

        // Clean stale .staging_* directories in attachments/
        foreach (glob($this->getAttachmentsBackupDir() . DIRECTORY_SEPARATOR . '.staging_*') ?: [] as $stagingDir) {
            if (!is_dir($stagingDir)) {
                continue;
            }
            $stateFile = $stagingDir . DIRECTORY_SEPARATOR . 'state.json';
            $lastTouch = file_exists($stateFile)
                ? (@filemtime($stateFile) ?: 0)
                : (@filemtime($stagingDir) ?: 0);

            if ($lastTouch < $cutoff) {
                $this->deleteDirectoryRecursive($stagingDir);
                $cleaned++;
            }
        }

        return $cleaned;
    }

    /**
     * Gather live read-only storage and disk metrics for the UI.
     */
    public function getStorageStats(): array
    {
        $this->ensureBackupDirs();

        $folders = [];
        $totalFiles = 0;
        $totalBytes = 0;

        foreach (['attachments', 'receipts'] as $folder) {
            $path = $this->publicStorageDir . DIRECTORY_SEPARATOR . $folder;
            $stats = $this->scanFolderStats($path);
            $folders[$folder] = $stats;
            $totalFiles += $stats['files'];
            $totalBytes += $stats['bytes'];
        }

        $diskFree = @disk_free_space($this->backupDir);
        $diskTotal = @disk_total_space($this->backupDir);

        $existingBackupBytes = 0;
        foreach ($this->listDatabaseBackups() as $item) {
            $existingBackupBytes += $item['size_bytes'];
        }
        foreach ($this->listAttachmentBackups() as $item) {
            $existingBackupBytes += $item['size_bytes'];
        }

        $estimatedParts = $totalFiles > 0
            ? max(
                (int) ceil($totalBytes / self::DEFAULT_MAX_PART_BYTES),
                (int) ceil($totalFiles / self::DEFAULT_MAX_PART_FILES),
                1
            )
            : 0;

        return [
            'folders' => $folders,
            'total_files' => $totalFiles,
            'total_bytes' => $totalBytes,
            'disk_free_bytes' => $diskFree !== false ? (int) $diskFree : null,
            'disk_total_bytes' => $diskTotal !== false ? (int) $diskTotal : null,
            'existing_backup_bytes' => $existingBackupBytes,
            'estimated_parts' => $estimatedParts,
            'max_part_mb' => (int) round(self::DEFAULT_MAX_PART_BYTES / (1024 * 1024)),
            'max_part_files' => self::DEFAULT_MAX_PART_FILES,
            'zip_available' => class_exists(ZipArchive::class),
            'zlib_available' => function_exists('gzopen'),
            'db_driver' => DB::connection()->getDriverName(),
            'db_database' => DB::connection()->getDatabaseName(),
        ];
    }

    /**
     * List all completed DB backups (.sql.gz), newest first.
     */
    public function listDatabaseBackups(): array
    {
        $this->ensureBackupDirs();
        $items = [];

        foreach (glob($this->getDbBackupDir() . DIRECTORY_SEPARATOR . 'ticketing_db_*.sql.gz') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $name = basename($file);
            if (!$this->isValidDatabaseFilename($name)) {
                continue;
            }

            $items[] = [
                'filename' => $name,
                'size_bytes' => (int) (@filesize($file) ?: 0),
                'created_at' => date('Y-m-d H:i:s', @filemtime($file) ?: time()),
                'timestamp' => (int) (@filemtime($file) ?: 0),
            ];
        }

        usort($items, fn (array $a, array $b) => $b['timestamp'] <=> $a['timestamp']);

        return $items;
    }

    /**
     * List all completed attachment backup parts (.zip), newest first.
     */
    public function listAttachmentBackups(): array
    {
        $this->ensureBackupDirs();
        $items = [];

        foreach (glob($this->getAttachmentsBackupDir() . DIRECTORY_SEPARATOR . 'ticketing_attachments_*.zip') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $name = basename($file);
            $parsed = $this->parseAttachmentFilename($name);
            if ($parsed === null) {
                continue;
            }

            $items[] = [
                'filename' => $name,
                'scope' => $parsed['scope'],
                'batch_id' => $parsed['batch_id'],
                'part_number' => $parsed['part_number'],
                'total_parts' => $parsed['total_parts'],
                'size_bytes' => (int) (@filesize($file) ?: 0),
                'created_at' => date('Y-m-d H:i:s', @filemtime($file) ?: time()),
                'timestamp' => (int) (@filemtime($file) ?: 0),
            ];
        }

        usort($items, function (array $a, array $b) {
            $batchCmp = strcmp($b['batch_id'], $a['batch_id']);
            if ($batchCmp !== 0) {
                return $batchCmp;
            }
            return $a['part_number'] <=> $b['part_number'];
        });

        return $items;
    }

    /**
     * Group attachment backup parts by batch_id + scope for cleaner UI display.
     */
    public function listAttachmentBackupBatches(): array
    {
        $parts = $this->listAttachmentBackups();
        $batches = [];

        foreach ($parts as $part) {
            $key = $part['scope'] . '|' . $part['batch_id'];
            if (!isset($batches[$key])) {
                $batches[$key] = [
                    'batch_id' => $part['batch_id'],
                    'scope' => $part['scope'],
                    'total_parts' => $part['total_parts'],
                    'present_parts' => 0,
                    'total_size_bytes' => 0,
                    'created_at' => $part['created_at'],
                    'timestamp' => $part['timestamp'],
                    'parts' => [],
                ];
            }

            $batches[$key]['present_parts']++;
            $batches[$key]['total_size_bytes'] += $part['size_bytes'];
            $batches[$key]['parts'][] = $part;
        }

        return array_values($batches);
    }

    /**
     * Create a pure-PHP streamed gzipped SQL database backup (.sql.gz).
     * 100% read-only on MySQL (uses REPEATABLE READ snapshot, zero table locks).
     */
    public function createDatabaseBackup(?string $connectionName = null): array
    {
        if (!function_exists('gzopen')) {
            throw new RuntimeException('PHP zlib extension (gzopen) is not available.');
        }

        $this->ensureBackupDirs();
        $this->cleanupStaleArtifacts();

        @set_time_limit(300);
        @ini_set('memory_limit', '512M');

        $this->assertSufficientDiskSpace($this->minDbFreeBytes, 'database backup');

        return $this->withFileLock('db_backup', function () use ($connectionName): array {
            $startedAt = microtime(true);
            $connection = DB::connection($connectionName);
            $driver = $connection->getDriverName();

            $filename = $this->generateUniqueDbFilename();
            $finalPath = $this->getDbBackupDir() . DIRECTORY_SEPARATOR . $filename;
            $tmpPath = $this->getDbBackupDir() . DIRECTORY_SEPARATOR . '.tmp_' . $filename . '_' . bin2hex(random_bytes(4));

            $gz = @gzopen($tmpPath, 'wb6');
            if ($gz === false) {
                throw new RuntimeException('Unable to open temporary database backup file for writing.');
            }

            try {
                if (in_array($driver, ['mysql', 'mariadb'], true)) {
                    [$tablesCount, $rowsCount] = $this->dumpMysqlToGzip($gz, $connectionName);
                } elseif ($driver === 'sqlite') {
                    [$tablesCount, $rowsCount] = $this->dumpSqliteToGzip($gz, $connection->getPdo());
                } else {
                    throw new RuntimeException("Unsupported database driver for backup: {$driver}");
                }

                if (!@gzclose($gz)) {
                    $gz = null;
                    throw new RuntimeException('Failed to finalize gzip stream.');
                }
                $gz = null;

                clearstatcache(true, $tmpPath);
                $sizeBytes = (int) (@filesize($tmpPath) ?: 0);
                if ($sizeBytes <= 0) {
                    throw new RuntimeException('Generated database backup file is empty.');
                }

                if (!@rename($tmpPath, $finalPath)) {
                    throw new RuntimeException('Failed to move completed database backup into place.');
                }

                return [
                    'filename' => $filename,
                    'path' => $finalPath,
                    'size_bytes' => $sizeBytes,
                    'tables_count' => $tablesCount,
                    'rows_count' => $rowsCount,
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'created_at' => date('Y-m-d H:i:s'),
                ];
            } catch (Throwable $e) {
                if (is_resource($gz)) {
                    @gzclose($gz);
                }
                if (file_exists($tmpPath)) {
                    @unlink($tmpPath);
                }
                throw $e;
            }
        });
    }

    /**
     * Step 1 of chunked attachment backup:
     * Scans selected folders read-only, validates free disk space, partitions into ~200 MB / 2,000-file parts,
     * and creates an isolated staging directory.
     */
    public function initAttachmentsBackup(
        string $scope = 'all',
        ?int $maxPartBytes = null,
        ?int $maxPartFiles = null,
    ): array {
        if (!class_exists(ZipArchive::class)) {
            throw new RuntimeException('PHP ZipArchive extension is not available.');
        }

        if (!isset(self::VALID_SCOPES[$scope])) {
            throw new RuntimeException("Invalid attachment backup scope: {$scope}");
        }

        $maxPartBytes = max(1024, $maxPartBytes ?? self::DEFAULT_MAX_PART_BYTES);
        $maxPartFiles = max(1, $maxPartFiles ?? self::DEFAULT_MAX_PART_FILES);

        $this->ensureBackupDirs();
        $this->cleanupStaleArtifacts();

        return $this->withFileLock('att_backup', function () use ($scope, $maxPartBytes, $maxPartFiles): array {
            $activeToken = $this->findActiveStagingToken();
            if ($activeToken !== null) {
                throw new RuntimeException(
                    'Another attachments backup is already in progress. Please wait for it to finish or cancel it first.'
                );
            }

            $folders = self::VALID_SCOPES[$scope];
            $files = [];
            $skipped = [];
            $totalBytes = 0;

            foreach ($folders as $folder) {
                $folderAbs = $this->publicStorageDir . DIRECTORY_SEPARATOR . $folder;
                if (!is_dir($folderAbs)) {
                    continue;
                }

                $iterator = new RecursiveIteratorIterator(
                    new RecursiveDirectoryIterator($folderAbs, RecursiveDirectoryIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::SELF_FIRST
                );

                foreach ($iterator as $fileInfo) {
                    $absPath = $fileInfo->getPathname();
                    $baseName = $fileInfo->getFilename();

                    // Skip directories, symlinks, and dotfiles (e.g. .gitignore)
                    if ($fileInfo->isDir() || is_link($absPath) || str_starts_with($baseName, '.')) {
                        continue;
                    }

                    $relSub = ltrim(
                        str_replace('\\', '/', substr($absPath, strlen($folderAbs))),
                        '/'
                    );
                    $relPath = $folder . '/' . $relSub;

                    if (!is_file($absPath) || !is_readable($absPath)) {
                        $skipped[] = [
                            'path' => $relPath,
                            'reason' => 'Unreadable file during scan',
                        ];
                        continue;
                    }

                    $size = (int) ($fileInfo->getSize() ?: 0);
                    $files[] = [
                        'rel' => $relPath,
                        'size' => $size,
                    ];
                    $totalBytes += $size;
                }
            }

            if (empty($files)) {
                throw new RuntimeException('No attachment files found in the selected folder(s) to back up.');
            }

            // Deterministic ordering
            usort($files, fn (array $a, array $b) => strcmp($a['rel'], $b['rel']));

            // Disk space guard: require (2 * totalBytes) + minDiskHeadroomBytes
            $requiredFree = ($totalBytes * 2) + $this->minDiskHeadroomBytes;
            $this->assertSufficientDiskSpace($requiredFree, 'attachments backup');

            // Partition into independent zip parts
            $parts = [];
            $currentFiles = [];
            $currentBytes = 0;

            foreach ($files as $entry) {
                $wouldExceedBytes = !empty($currentFiles) && (($currentBytes + $entry['size']) > $maxPartBytes);
                $wouldExceedCount = !empty($currentFiles) && (count($currentFiles) >= $maxPartFiles);

                if ($wouldExceedBytes || $wouldExceedCount) {
                    $parts[] = [
                        'part_number' => count($parts) + 1,
                        'files' => $currentFiles,
                        'expected_bytes' => $currentBytes,
                    ];
                    $currentFiles = [];
                    $currentBytes = 0;
                }

                $currentFiles[] = $entry;
                $currentBytes += $entry['size'];
            }

            if (!empty($currentFiles)) {
                $parts[] = [
                    'part_number' => count($parts) + 1,
                    'files' => $currentFiles,
                    'expected_bytes' => $currentBytes,
                ];
            }

            $token = bin2hex(random_bytes(12));
            $batchId = $this->generateUniqueAttachmentBatchId($scope);
            $stagingDir = $this->getStagingDir($token);

            if (!@mkdir($stagingDir, 0755, true) && !is_dir($stagingDir)) {
                throw new RuntimeException('Unable to create staging directory for attachments backup.');
            }

            $state = [
                'token' => $token,
                'scope' => $scope,
                'batch_id' => $batchId,
                'created_at' => date('Y-m-d H:i:s'),
                'updated_at' => time(),
                'total_files' => count($files),
                'total_bytes' => $totalBytes,
                'total_parts' => count($parts),
                'completed_parts' => [],
                'skipped_files' => $skipped,
                'parts' => $parts,
            ];

            $this->writeStagingState($stagingDir, $state);

            return [
                'token' => $token,
                'scope' => $scope,
                'batch_id' => $batchId,
                'total_files' => $state['total_files'],
                'total_bytes' => $state['total_bytes'],
                'total_parts' => $state['total_parts'],
                'skipped_count' => count($skipped),
                'skipped_files' => $skipped,
            ];
        });
    }

    /**
     * Step 2 of chunked attachment backup:
     * Builds ONE fresh STORE-mode .zip part inside the staging folder (~3-5s per 200 MB part).
     */
    public function processAttachmentsPart(string $token, int $partNumber): array
    {
        $this->assertValidToken($token);
        @set_time_limit(180);
        @ini_set('memory_limit', '512M');

        return $this->withFileLock('att_backup', function () use ($token, $partNumber): array {
            $stagingDir = $this->getStagingDir($token);
            $state = $this->readStagingState($stagingDir);

            $totalParts = (int) $state['total_parts'];
            if ($partNumber < 1 || $partNumber > $totalParts) {
                throw new RuntimeException("Invalid part number {$partNumber} (expected 1..{$totalParts}).");
            }

            $partSpec = $state['parts'][$partNumber - 1] ?? null;
            if ($partSpec === null) {
                throw new RuntimeException("Missing manifest for part {$partNumber}.");
            }

            $expectedBytes = (int) ($partSpec['expected_bytes'] ?? 0);
            $this->assertSufficientDiskSpace(
                $expectedBytes + $this->minDiskHeadroomBytes,
                "attachments backup part {$partNumber}"
            );

            $partFilename = $this->formatAttachmentPartFilename(
                $state['scope'],
                $state['batch_id'],
                $partNumber,
                $totalParts
            );
            $finalStagedZip = $stagingDir . DIRECTORY_SEPARATOR . $partFilename;
            $tmpZip = $stagingDir . DIRECTORY_SEPARATOR . '.tmp_' . $partFilename;

            if (file_exists($tmpZip)) {
                @unlink($tmpZip);
            }

            $zip = new ZipArchive();
            $openResult = $zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            if ($openResult !== true) {
                throw new RuntimeException("Unable to create zip archive for part {$partNumber} (code {$openResult}).");
            }

            $addedCount = 0;
            $skippedInPart = [];

            try {
                foreach ($partSpec['files'] as $entry) {
                    $relPath = $entry['rel'];
                    $absPath = $this->resolvePublicFile($relPath);

                    if ($absPath === null || !is_file($absPath) || !is_readable($absPath)) {
                        $skip = [
                            'path' => $relPath,
                            'reason' => 'File missing or unreadable during archive step',
                        ];
                        $skippedInPart[] = $skip;
                        $state['skipped_files'][] = $skip;
                        continue;
                    }

                    if (!$zip->addFile($absPath, $relPath)) {
                        $skip = [
                            'path' => $relPath,
                            'reason' => 'ZipArchive could not add file',
                        ];
                        $skippedInPart[] = $skip;
                        $state['skipped_files'][] = $skip;
                        continue;
                    }

                    // STORE mode avoids CPU overhead on already-compressed images & PDFs
                    $zip->setCompressionName($relPath, ZipArchive::CM_STORE);
                    $addedCount++;
                }

                $infoText = "Ticketing System Attachments Backup\n"
                    . "Batch ID: {$state['batch_id']}\n"
                    . "Scope: {$state['scope']}\n"
                    . "Part: {$partNumber} of {$totalParts}\n"
                    . "Files in this part: {$addedCount}\n"
                    . "Created at: " . date('Y-m-d H:i:s T') . "\n";
                $zip->addFromString('BACKUP_PART_INFO.txt', $infoText);

                if (!$zip->close()) {
                    throw new RuntimeException("Failed to close zip archive for part {$partNumber}.");
                }

                clearstatcache(true, $tmpZip);
                $partSize = (int) (@filesize($tmpZip) ?: 0);
                if ($partSize <= 0) {
                    throw new RuntimeException("Generated zip archive for part {$partNumber} is empty.");
                }

                if (file_exists($finalStagedZip)) {
                    @unlink($finalStagedZip);
                }
                if (!@rename($tmpZip, $finalStagedZip)) {
                    throw new RuntimeException("Failed to stage completed zip archive for part {$partNumber}.");
                }
            } catch (Throwable $e) {
                @$zip->close();
                if (file_exists($tmpZip)) {
                    @unlink($tmpZip);
                }
                throw $e;
            }

            $state['completed_parts'][(string) $partNumber] = [
                'part_number' => $partNumber,
                'filename' => $partFilename,
                'size_bytes' => $partSize,
                'files_added' => $addedCount,
            ];
            $state['updated_at'] = time();
            $this->writeStagingState($stagingDir, $state);

            $completedCount = count($state['completed_parts']);

            return [
                'token' => $token,
                'part_number' => $partNumber,
                'total_parts' => $totalParts,
                'filename' => $partFilename,
                'size_bytes' => $partSize,
                'files_added' => $addedCount,
                'skipped_in_part' => count($skippedInPart),
                'completed_parts' => $completedCount,
                'percent' => (int) round(($completedCount / max(1, $totalParts)) * 100),
            ];
        });
    }

    /**
     * Step 3 of chunked attachment backup:
     * Verifies all parts exist in staging, moves them atomically into attachments/,
     * optionally replaces older sets of the same scope AFTER the new set is safely in place,
     * and deletes the staging directory.
     */
    public function finalizeAttachmentsBackup(string $token, bool $replacePrevious = true): array
    {
        $this->assertValidToken($token);

        return $this->withFileLock('att_backup', function () use ($token, $replacePrevious): array {
            $stagingDir = $this->getStagingDir($token);
            $state = $this->readStagingState($stagingDir);
            $totalParts = (int) $state['total_parts'];
            $scope = $state['scope'];
            $batchId = $state['batch_id'];

            // Verify every single part exists and is non-empty before moving anything
            $stagedFiles = [];
            for ($i = 1; $i <= $totalParts; $i++) {
                $filename = $this->formatAttachmentPartFilename($scope, $batchId, $i, $totalParts);
                $stagedPath = $stagingDir . DIRECTORY_SEPARATOR . $filename;
                clearstatcache(true, $stagedPath);

                if (!is_file($stagedPath) || (@filesize($stagedPath) ?: 0) <= 0) {
                    throw new RuntimeException("Cannot finalize backup: missing or empty part {$i} of {$totalParts}.");
                }

                $stagedFiles[] = [
                    'part_number' => $i,
                    'filename' => $filename,
                    'staged_path' => $stagedPath,
                    'final_path' => $this->getAttachmentsBackupDir() . DIRECTORY_SEPARATOR . $filename,
                    'size_bytes' => (int) filesize($stagedPath),
                ];
            }

            // Capture previous same-scope files BEFORE moving new ones in
            $previousFilesToRemove = [];
            if ($replacePrevious) {
                foreach ($this->listAttachmentBackups() as $existing) {
                    if ($existing['scope'] === $scope && $existing['batch_id'] !== $batchId) {
                        $previousFilesToRemove[] = $this->getAttachmentsBackupDir() . DIRECTORY_SEPARATOR . $existing['filename'];
                    }
                }
            }

            // Move new parts into final directory
            $movedFiles = [];
            $totalSizeBytes = 0;
            try {
                foreach ($stagedFiles as $file) {
                    if (!@rename($file['staged_path'], $file['final_path'])) {
                        throw new RuntimeException("Failed to publish backup part: {$file['filename']}");
                    }
                    $movedFiles[] = [
                        'part_number' => $file['part_number'],
                        'filename' => $file['filename'],
                        'size_bytes' => $file['size_bytes'],
                    ];
                    $totalSizeBytes += $file['size_bytes'];
                }
            } catch (Throwable $e) {
                // Roll back any partially published parts from this batch so previous backup remains clean
                foreach ($movedFiles as $moved) {
                    @unlink($this->getAttachmentsBackupDir() . DIRECTORY_SEPARATOR . $moved['filename']);
                }
                throw $e;
            }

            // Remove staging directory
            $this->deleteDirectoryRecursive($stagingDir);

            // Only AFTER the entire new batch is published cleanly, clean up previous same-scope sets
            $removedOldCount = 0;
            foreach ($previousFilesToRemove as $oldPath) {
                if (is_file($oldPath) && @unlink($oldPath)) {
                    $removedOldCount++;
                }
            }

            return [
                'scope' => $scope,
                'batch_id' => $batchId,
                'total_parts' => $totalParts,
                'total_files' => (int) $state['total_files'],
                'total_size_bytes' => $totalSizeBytes,
                'parts' => $movedFiles,
                'skipped_count' => count($state['skipped_files'] ?? []),
                'skipped_files' => $state['skipped_files'] ?? [],
                'removed_previous_parts' => $removedOldCount,
            ];
        });
    }

    /**
     * Cancel an in-progress attachments backup and wipe its staging directory safely.
     * Never touches storage/app/public or any previously completed backups.
     */
    public function cancelAttachmentsBackup(string $token): bool
    {
        $this->assertValidToken($token);

        return $this->withFileLock('att_backup', function () use ($token): bool {
            $stagingDir = $this->getStagingDir($token);
            if (!is_dir($stagingDir)) {
                return false;
            }

            $this->deleteDirectoryRecursive($stagingDir);
            return true;
        });
    }

    /**
     * Run a full attachments backup synchronously (used by CLI fallback command).
     */
    public function createAttachmentsBackupSync(
        string $scope = 'all',
        bool $replacePrevious = true,
        ?callable $onPartComplete = null,
        ?int $maxPartBytes = null,
        ?int $maxPartFiles = null,
    ): array {
        $init = $this->initAttachmentsBackup($scope, $maxPartBytes, $maxPartFiles);
        $token = $init['token'];

        try {
            for ($part = 1; $part <= $init['total_parts']; $part++) {
                $partResult = $this->processAttachmentsPart($token, $part);
                if ($onPartComplete !== null) {
                    $onPartComplete($partResult);
                }
            }

            return $this->finalizeAttachmentsBackup($token, $replacePrevious);
        } catch (Throwable $e) {
            try {
                $this->cancelAttachmentsBackup($token);
            } catch (Throwable) {
                // Best-effort staging cleanup
            }
            throw $e;
        }
    }

    /**
     * Resolve a validated backup file path safely (prevents directory traversal).
     */
    public function resolveBackupFile(string $type, string $filename): string
    {
        $this->ensureBackupDirs();

        if ($type === 'db') {
            if (!$this->isValidDatabaseFilename($filename)) {
                throw new RuntimeException('Invalid database backup filename.');
            }
            $baseDir = realpath($this->getDbBackupDir());
        } elseif ($type === 'attachments') {
            if ($this->parseAttachmentFilename($filename) === null) {
                throw new RuntimeException('Invalid attachment backup filename.');
            }
            $baseDir = realpath($this->getAttachmentsBackupDir());
        } else {
            throw new RuntimeException('Invalid backup type.');
        }

        if ($baseDir === false) {
            throw new RuntimeException('Backup directory does not exist.');
        }

        $target = realpath($baseDir . DIRECTORY_SEPARATOR . $filename);
        if ($target === false || !is_file($target)) {
            throw new RuntimeException('Backup file not found.');
        }

        $normalizedBase = rtrim(str_replace('\\', '/', $baseDir), '/') . '/';
        $normalizedTarget = str_replace('\\', '/', $target);
        if (!str_starts_with($normalizedTarget, $normalizedBase)) {
            throw new RuntimeException('Access denied: invalid backup file path.');
        }

        return $target;
    }

    public function deleteBackupFile(string $type, string $filename): void
    {
        $path = $this->resolveBackupFile($type, $filename);
        if (!@unlink($path)) {
            throw new RuntimeException("Failed to delete backup file: {$filename}");
        }
    }

    /**
     * Delete all parts belonging to a specific attachment backup batch.
     */
    public function deleteAttachmentBatch(string $scope, string $batchId): int
    {
        if (!isset(self::VALID_SCOPES[$scope]) || !preg_match('/^\d{4}-\d{2}-\d{2}_\d{6}(?:_\d+)?$/', $batchId)) {
            throw new RuntimeException('Invalid attachment backup batch identifier.');
        }

        $deleted = 0;
        foreach ($this->listAttachmentBackups() as $part) {
            if ($part['scope'] === $scope && $part['batch_id'] === $batchId) {
                $this->deleteBackupFile('attachments', $part['filename']);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function isValidDatabaseFilename(string $filename): bool
    {
        return (bool) preg_match('/^ticketing_db_\d{4}-\d{2}-\d{2}_\d{6}(?:_\d+)?\.sql\.gz$/', $filename);
    }

    public function parseAttachmentFilename(string $filename): ?array
    {
        if (!preg_match(
            '/^ticketing_attachments_(all|attachments|receipts)_(\d{4}-\d{2}-\d{2}_\d{6}(?:_\d+)?)_part(\d{2,})of(\d{2,})\.zip$/',
            $filename,
            $m
        )) {
            return null;
        }

        return [
            'scope' => $m[1],
            'batch_id' => $m[2],
            'part_number' => (int) $m[3],
            'total_parts' => (int) $m[4],
        ];
    }

    /**
     * Inspect whether an active (unfinished) staging session exists so the UI can offer a clean Cancel/Reset button.
     */
    public function getActiveStagingInfo(): ?array
    {
        $this->ensureBackupDirs();
        $token = $this->findActiveStagingToken();
        if ($token === null) {
            return null;
        }

        try {
            $state = $this->readStagingState($this->getStagingDir($token));
            return [
                'token' => $token,
                'scope' => $state['scope'] ?? 'all',
                'batch_id' => $state['batch_id'] ?? '',
                'created_at' => $state['created_at'] ?? '',
                'total_parts' => (int) ($state['total_parts'] ?? 0),
                'completed_parts' => count($state['completed_parts'] ?? []),
            ];
        } catch (Throwable) {
            return [
                'token' => $token,
                'scope' => 'unknown',
                'batch_id' => '',
                'created_at' => '',
                'total_parts' => 0,
                'completed_parts' => 0,
            ];
        }
    }

    public static function formatBytes(?int $bytes): string
    {
        if ($bytes === null) {
            return 'N/A';
        }
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = min((int) floor(log($bytes, 1024)), count($units) - 1);
        $value = $bytes / (1024 ** $power);

        return number_format($value, $power === 0 ? 0 : 2) . ' ' . $units[$power];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Private helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Stream MySQL schema + data via a dedicated unbuffered read-only snapshot PDO connection.
     */
    private function dumpMysqlToGzip($gz, ?string $connectionName): array
    {
        $connName = $connectionName ?? config('database.default');
        $cfg = config("database.connections.{$connName}");

        if (!is_array($cfg)) {
            throw new RuntimeException("Database connection config '{$connName}' not found.");
        }

        $pdo = $this->createDedicatedMysqlPdo($cfg);

        $dbName = $cfg['database'] ?? '';
        $this->gzWriteAll($gz, "-- Ticketing System Database Backup\n");
        $this->gzWriteAll($gz, "-- Generated: " . date('Y-m-d H:i:s T') . "\n");
        $this->gzWriteAll($gz, "-- Database: `{$dbName}`\n\n");
        $this->gzWriteAll($gz, "SET NAMES utf8mb4;\n");
        $this->gzWriteAll($gz, "SET TIME_ZONE = '+00:00';\n");
        $this->gzWriteAll($gz, "SET FOREIGN_KEY_CHECKS = 0;\n");
        $this->gzWriteAll($gz, "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");

        // Consistent non-locking snapshot (InnoDB) — never blocks live users
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');

        $tablesCount = 0;
        $rowsCount = 0;

        try {
            // Fetch table list (buffered briefly before streaming)
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
            $tableRows = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM);

            $baseTables = [];
            $views = [];
            foreach ($tableRows as $tr) {
                $name = (string) $tr[0];
                $type = strtoupper((string) ($tr[1] ?? 'BASE TABLE'));
                if ($type === 'VIEW') {
                    $views[] = $name;
                } else {
                    $baseTables[] = $name;
                }
            }

            foreach ($baseTables as $table) {
                $quotedTable = $this->quoteMysqlIdentifier($table);
                $createRow = $pdo->query("SHOW CREATE TABLE {$quotedTable}")->fetch(PDO::FETCH_NUM);
                $createSql = $createRow[1] ?? null;

                if (!$createSql) {
                    continue;
                }

                $this->gzWriteAll($gz, "-- --------------------------------------------------------\n");
                $this->gzWriteAll($gz, "-- Table structure for {$quotedTable}\n");
                $this->gzWriteAll($gz, "-- --------------------------------------------------------\n\n");
                $this->gzWriteAll($gz, "DROP TABLE IF EXISTS {$quotedTable};\n");
                $this->gzWriteAll($gz, $createSql . ";\n\n");
                $tablesCount++;

                // Switch to unbuffered streaming so large tables use near-zero RAM
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
                $stmt = $pdo->query("SELECT * FROM {$quotedTable}");

                $colCount = $stmt->columnCount();
                $colNames = [];
                for ($c = 0; $c < $colCount; $c++) {
                    $meta = $stmt->getColumnMeta($c);
                    $colNames[] = $this->quoteMysqlIdentifier((string) ($meta['name'] ?? "col_{$c}"));
                }
                $insertPrefix = "INSERT INTO {$quotedTable} (" . implode(', ', $colNames) . ") VALUES\n";

                $batch = [];
                $batchBytes = 0;

                while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                    $encodedValues = [];
                    foreach ($row as $val) {
                        if ($val === null) {
                            $encodedValues[] = 'NULL';
                        } else {
                            $encodedValues[] = $pdo->quote((string) $val);
                        }
                    }

                    $tuple = '(' . implode(', ', $encodedValues) . ')';
                    $batch[] = $tuple;
                    $batchBytes += strlen($tuple);
                    $rowsCount++;

                    if (count($batch) >= 200 || $batchBytes >= 512 * 1024) {
                        $this->gzWriteAll($gz, $insertPrefix . implode(",\n", $batch) . ";\n");
                        $batch = [];
                        $batchBytes = 0;
                    }
                }

                if (!empty($batch)) {
                    $this->gzWriteAll($gz, $insertPrefix . implode(",\n", $batch) . ";\n");
                }

                $stmt->closeCursor();
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                $this->gzWriteAll($gz, "\n");
            }

            foreach ($views as $view) {
                $quotedView = $this->quoteMysqlIdentifier($view);
                $createRow = $pdo->query("SHOW CREATE VIEW {$quotedView}")->fetch(PDO::FETCH_NUM);
                $createSql = $createRow[1] ?? null;
                if ($createSql) {
                    $this->gzWriteAll($gz, "DROP VIEW IF EXISTS {$quotedView};\n");
                    $this->gzWriteAll($gz, $createSql . ";\n\n");
                }
            }

            $this->gzWriteAll($gz, "SET FOREIGN_KEY_CHECKS = 1;\n");
        } finally {
            try {
                $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                $pdo->exec('COMMIT');
            } catch (Throwable) {
                // Ignore commit errors on read-only snapshot close
            }
        }

        return [$tablesCount, $rowsCount];
    }

    private function createDedicatedMysqlPdo(array $cfg): PDO
    {
        if (!empty($cfg['unix_socket'])) {
            $dsn = sprintf(
                'mysql:unix_socket=%s;dbname=%s;charset=%s',
                $cfg['unix_socket'],
                $cfg['database'] ?? '',
                $cfg['charset'] ?? 'utf8mb4'
            );
        } else {
            $dsn = sprintf(
                'mysql:host=%s;port=%s;dbname=%s;charset=%s',
                $cfg['host'] ?? '127.0.0.1',
                $cfg['port'] ?? '3306',
                $cfg['database'] ?? '',
                $cfg['charset'] ?? 'utf8mb4'
            );
        }

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_NUM,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ];

        return new PDO($dsn, (string) ($cfg['username'] ?? ''), (string) ($cfg['password'] ?? ''), $options);
    }

    /**
     * SQLite fallback dumper (used for local automated PHPUnit/Pest tests).
     */
    private function dumpSqliteToGzip($gz, PDO $pdo): array
    {
        $this->gzWriteAll($gz, "-- Ticketing System Database Backup (SQLite)\n");
        $this->gzWriteAll($gz, "-- Generated: " . date('Y-m-d H:i:s T') . "\n\n");
        $this->gzWriteAll($gz, "PRAGMA foreign_keys = OFF;\n\n");

        $tables = $pdo->query(
            "SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"
        )->fetchAll(PDO::FETCH_ASSOC);

        $tablesCount = 0;
        $rowsCount = 0;

        foreach ($tables as $t) {
            $table = (string) $t['name'];
            $createSql = (string) ($t['sql'] ?? '');
            if ($createSql === '') {
                continue;
            }

            $quotedTable = '"' . str_replace('"', '""', $table) . '"';
            $this->gzWriteAll($gz, "DROP TABLE IF EXISTS {$quotedTable};\n");
            $this->gzWriteAll($gz, $createSql . ";\n");
            $tablesCount++;

            $stmt = $pdo->query("SELECT * FROM {$quotedTable}");
            $colCount = $stmt->columnCount();
            $colNames = [];
            for ($c = 0; $c < $colCount; $c++) {
                $meta = $stmt->getColumnMeta($c);
                $colNames[] = '"' . str_replace('"', '""', (string) ($meta['name'] ?? "col_{$c}")) . '"';
            }
            $insertPrefix = "INSERT INTO {$quotedTable} (" . implode(', ', $colNames) . ') VALUES ';

            while (($row = $stmt->fetch(PDO::FETCH_NUM)) !== false) {
                $vals = [];
                foreach ($row as $val) {
                    $vals[] = $val === null ? 'NULL' : $pdo->quote((string) $val);
                }
                $this->gzWriteAll($gz, $insertPrefix . '(' . implode(', ', $vals) . ");\n");
                $rowsCount++;
            }

            $this->gzWriteAll($gz, "\n");
        }

        $this->gzWriteAll($gz, "PRAGMA foreign_keys = ON;\n");

        return [$tablesCount, $rowsCount];
    }

    private function quoteMysqlIdentifier(string $identifier): string
    {
        return '`' . str_replace('`', '``', $identifier) . '`';
    }

    private function gzWriteAll($gz, string $data): void
    {
        $len = strlen($data);
        if ($len === 0) {
            return;
        }
        $written = @gzwrite($gz, $data);
        if ($written === false || $written < $len) {
            throw new RuntimeException('Failed to write data to gzip backup stream (disk full or I/O error).');
        }
    }

    private function scanFolderStats(string $dir): array
    {
        if (!is_dir($dir)) {
            return [
                'exists' => false,
                'files' => 0,
                'bytes' => 0,
            ];
        }

        $files = 0;
        $bytes = 0;

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $fileInfo) {
            $abs = $fileInfo->getPathname();
            if ($fileInfo->isDir() || is_link($abs) || str_starts_with($fileInfo->getFilename(), '.')) {
                continue;
            }
            $files++;
            $bytes += (int) ($fileInfo->getSize() ?: 0);
        }

        return [
            'exists' => true,
            'files' => $files,
            'bytes' => $bytes,
        ];
    }

    private function assertSufficientDiskSpace(int $requiredBytes, string $operation): void
    {
        if ($requiredBytes <= 0) {
            return;
        }

        $free = @disk_free_space($this->backupDir);
        if ($free === false) {
            return;
        }

        if ($free < $requiredBytes) {
            throw new RuntimeException(
                sprintf(
                    'Insufficient free disk space for %s: %s available, %s required (including safety margin).',
                    $operation,
                    self::formatBytes((int) $free),
                    self::formatBytes($requiredBytes)
                )
            );
        }
    }

    private function withFileLock(string $lockName, callable $callback): mixed
    {
        $this->ensureBackupDirs();
        $lockPath = $this->backupDir . DIRECTORY_SEPARATOR . ".{$lockName}.lock";
        $fp = @fopen($lockPath, 'c+');
        if ($fp === false) {
            throw new RuntimeException('Unable to open backup lock file.');
        }

        if (!@flock($fp, LOCK_EX | LOCK_NB)) {
            @fclose($fp);
            throw new RuntimeException('Another backup operation is currently running. Please wait a moment and try again.');
        }

        try {
            return $callback();
        } finally {
            @flock($fp, LOCK_UN);
            @fclose($fp);
        }
    }

    private function findActiveStagingToken(): ?string
    {
        $graceCutoff = time() - self::ACTIVE_STAGING_GRACE_SECONDS;

        foreach (glob($this->getAttachmentsBackupDir() . DIRECTORY_SEPARATOR . '.staging_*') ?: [] as $dir) {
            if (!is_dir($dir)) {
                continue;
            }
            $stateFile = $dir . DIRECTORY_SEPARATOR . 'state.json';
            $lastTouch = file_exists($stateFile)
                ? (@filemtime($stateFile) ?: 0)
                : (@filemtime($dir) ?: 0);

            if ($lastTouch >= $graceCutoff) {
                return substr(basename($dir), strlen('.staging_'));
            }
        }

        return null;
    }

    private function assertValidToken(string $token): void
    {
        if (!preg_match('/^[a-f0-9]{24}$/', $token)) {
            throw new RuntimeException('Invalid backup session token.');
        }
    }

    private function getStagingDir(string $token): string
    {
        return $this->getAttachmentsBackupDir() . DIRECTORY_SEPARATOR . '.staging_' . $token;
    }

    private function writeStagingState(string $stagingDir, array $state): void
    {
        $statePath = $stagingDir . DIRECTORY_SEPARATOR . 'state.json';
        $tmpPath = $statePath . '.tmp';
        $json = json_encode($state, JSON_UNESCAPED_SLASHES);
        if ($json === false || @file_put_contents($tmpPath, $json) === false || !@rename($tmpPath, $statePath)) {
            @unlink($tmpPath);
            throw new RuntimeException('Unable to write backup staging state.');
        }
    }

    private function readStagingState(string $stagingDir): array
    {
        $statePath = $stagingDir . DIRECTORY_SEPARATOR . 'state.json';
        if (!is_file($statePath)) {
            throw new RuntimeException('Backup session not found or was already cancelled.');
        }
        $raw = @file_get_contents($statePath);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            throw new RuntimeException('Backup staging state is corrupted.');
        }
        return $decoded;
    }

    private function resolvePublicFile(string $relPath): ?string
    {
        $base = realpath($this->publicStorageDir);
        if ($base === false) {
            return null;
        }
        $target = realpath($base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));
        if ($target === false) {
            return null;
        }
        $normBase = rtrim(str_replace('\\', '/', $base), '/') . '/';
        $normTarget = str_replace('\\', '/', $target);

        return str_starts_with($normTarget, $normBase) ? $target : null;
    }

    private function generateUniqueDbFilename(): string
    {
        $base = 'ticketing_db_' . date('Y-m-d_His');
        $candidate = $base . '.sql.gz';
        $counter = 1;

        while (file_exists($this->getDbBackupDir() . DIRECTORY_SEPARATOR . $candidate)) {
            $candidate = "{$base}_{$counter}.sql.gz";
            $counter++;
        }

        return $candidate;
    }

    private function generateUniqueAttachmentBatchId(string $scope): string
    {
        $base = date('Y-m-d_His');
        $candidate = $base;
        $counter = 1;

        while (!empty(glob($this->getAttachmentsBackupDir() . DIRECTORY_SEPARATOR . "ticketing_attachments_{$scope}_{$candidate}_part*.zip"))) {
            $candidate = "{$base}_{$counter}";
            $counter++;
        }

        return $candidate;
    }

    private function formatAttachmentPartFilename(string $scope, string $batchId, int $part, int $totalParts): string
    {
        return sprintf(
            'ticketing_attachments_%s_%s_part%02dof%02d.zip',
            $scope,
            $batchId,
            $part,
            $totalParts
        );
    }

    private function deleteDirectoryRecursive(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }
}
