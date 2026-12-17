<?php

namespace App\Console\Commands;

use App\Services\BackupService;
use Illuminate\Console\Command;
use Throwable;

class BackupTicketingCommand extends Command
{
    protected $signature = 'ticketing:backup
        {--db : Create a compressed SQL database backup (.sql.gz)}
        {--attachments : Create a split-part attachments backup (.zip)}
        {--scope=all : Attachment folders to include (all, attachments, receipts)}
        {--keep-old : Keep previous attachment backup sets instead of auto-replacing them}';

    protected $description = 'Create read-only database (.sql.gz) and/or split-part attachments (.zip) backups for Ticketing System';

    public function handle(BackupService $backupService): int
    {
        $runDb = (bool) $this->option('db');
        $runAttachments = (bool) $this->option('attachments');

        // Default to DB backup if neither flag was explicitly passed
        if (!$runDb && !$runAttachments) {
            $runDb = true;
        }

        $scope = (string) $this->option('scope');
        if ($runAttachments && !array_key_exists($scope, BackupService::VALID_SCOPES)) {
            $this->error("Invalid --scope value '{$scope}'. Allowed: all, attachments, receipts.");
            return self::FAILURE;
        }

        try {
            if ($runDb) {
                $this->info('Starting database backup...');
                $result = $backupService->createDatabaseBackup();
                $this->info(sprintf(
                    'Database backup created: %s (%s, %d tables, %d rows, %.2fs)',
                    $result['filename'],
                    BackupService::formatBytes($result['size_bytes']),
                    $result['tables_count'],
                    $result['rows_count'],
                    $result['duration_ms'] / 1000
                ));
            }

            if ($runAttachments) {
                $this->info("Starting attachments backup (scope: {$scope})...");
                $replacePrevious = !(bool) $this->option('keep-old');

                $result = $backupService->createAttachmentsBackupSync(
                    scope: $scope,
                    replacePrevious: $replacePrevious,
                    onPartComplete: function (array $part): void {
                        $this->line(sprintf(
                            '  [Part %d/%d] %s (%s, %d files)',
                            $part['part_number'],
                            $part['total_parts'],
                            $part['filename'],
                            BackupService::formatBytes($part['size_bytes']),
                            $part['files_added']
                        ));
                    }
                );

                $this->info(sprintf(
                    'Attachments backup finished: %d part(s), %d files, %s total.',
                    $result['total_parts'],
                    $result['total_files'],
                    BackupService::formatBytes($result['total_size_bytes'])
                ));

                if (($result['skipped_count'] ?? 0) > 0) {
                    $this->warn("Skipped {$result['skipped_count']} unreadable/missing file(s).");
                }
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Backup failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
