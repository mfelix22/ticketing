<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    private string $tempRoot;
    private string $tempBackupDir;
    private string $tempPublicDir;
    private BackupService $backupService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ticketing_backup_test_' . bin2hex(random_bytes(6));
        $this->tempBackupDir = $this->tempRoot . DIRECTORY_SEPARATOR . 'backups';
        $this->tempPublicDir = $this->tempRoot . DIRECTORY_SEPARATOR . 'public';

        mkdir($this->tempPublicDir . DIRECTORY_SEPARATOR . 'attachments', 0755, true);
        mkdir($this->tempPublicDir . DIRECTORY_SEPARATOR . 'receipts', 0755, true);

        $this->backupService = new BackupService(
            backupDir: $this->tempBackupDir,
            publicStorageDir: $this->tempPublicDir,
            minDiskHeadroomBytes: 1024,
            minDbFreeBytes: 1024,
        );

        $this->app->instance(BackupService::class, $this->backupService);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempRoot);
        parent::tearDown();
    }

    private function createUserWithRole(string $role): User
    {
        return User::factory()->create([
            'username' => $role . '_' . bin2hex(random_bytes(3)),
            'role' => $role,
            'status' => 'Requester',
        ]);
    }

    private function seedSamplePublicFiles(): array
    {
        $files = [
            'attachments/ticket_101_photo.jpg' => str_repeat("JPGDATA101", 200),
            'attachments/sub/invoice_102.pdf' => "%PDF-1.4\nSample PDF content 102\n",
            'attachments/note_103.txt' => "Attachment note 103",
            'receipts/receipt_201.pdf' => "%PDF-1.4\nReceipt 201\n",
            'receipts/receipt_202.pdf' => "%PDF-1.4\nReceipt 202\n",
        ];

        foreach ($files as $rel => $content) {
            $abs = $this->tempPublicDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $dir = dirname($abs);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents($abs, $content);
        }

        // Also place a dotfile (.gitignore) to confirm dotfiles are excluded from backup zips
        file_put_contents($this->tempPublicDir . DIRECTORY_SEPARATOR . '.gitignore', "*\n!.gitignore\n");

        return $files;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    public function test_non_super_admins_are_blocked_from_all_backup_routes(): void
    {
        $this->get(route('admin.backups.index'))->assertRedirect(route('login'));

        foreach (['user', 'admin', 'manager', 'operations_manager'] as $role) {
            $actor = $this->createUserWithRole($role);

            $this->actingAs($actor)->get(route('admin.backups.index'))->assertForbidden();
            $this->actingAs($actor)->post(route('admin.backups.database.create'))->assertForbidden();
            $this->actingAs($actor)->postJson(route('admin.backups.attachments.init'), ['scope' => 'all'])->assertForbidden();
            $this->actingAs($actor)->postJson(route('admin.backups.attachments.part'), [
                'token' => str_repeat('a', 24),
                'part' => 1,
            ])->assertForbidden();
            $this->actingAs($actor)->postJson(route('admin.backups.attachments.finalize'), [
                'token' => str_repeat('a', 24),
            ])->assertForbidden();
            $this->actingAs($actor)->postJson(route('admin.backups.attachments.cancel'), [
                'token' => str_repeat('a', 24),
            ])->assertForbidden();
        }
    }

    public function test_super_admin_can_view_backup_page_with_live_stats_and_no_restore_ui(): void
    {
        $this->seedSamplePublicFiles();
        $superAdmin = $this->createUserWithRole('super_admin');

        $response = $this->actingAs($superAdmin)->get(route('admin.backups.index'));

        $response->assertOk();
        $response->assertSee('Database &amp; Attachments Backup', false);
        $response->assertSee('Safe Mode');
        $response->assertSee('3 file(s)'); // attachments/
        $response->assertSee('2 file(s)'); // receipts/
        $response->assertDontSee('Restore Database');

        // Confirm Apache deny .htaccess was dropped in backups directory
        $htaccess = $this->tempBackupDir . DIRECTORY_SEPARATOR . '.htaccess';
        $this->assertFileExists($htaccess);
        $this->assertStringContainsString('Require all denied', file_get_contents($htaccess));
    }

    public function test_database_backup_creates_valid_gzipped_sql_downloads_and_deletes(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin');

        $this->actingAs($superAdmin)
            ->post(route('admin.backups.database.create'))
            ->assertRedirect(route('admin.backups.index'))
            ->assertSessionHas('success');

        $backups = $this->backupService->listDatabaseBackups();
        $this->assertCount(1, $backups);

        $filename = $backups[0]['filename'];
        $fullPath = $this->backupService->resolveBackupFile('db', $filename);
        $sql = gzdecode(file_get_contents($fullPath));

        $this->assertIsString($sql);
        $this->assertStringContainsString('CREATE TABLE', $sql);
        $this->assertStringContainsString('users', $sql);
        $this->assertStringContainsString($superAdmin->email, $sql);

        // Download works cleanly
        $download = $this->actingAs($superAdmin)->get(route('admin.backups.download', [
            'type' => 'db',
            'filename' => $filename,
        ]));
        $download->assertOk();
        $download->assertHeader('X-Content-Type-Options', 'nosniff');

        // Same-second second backup produces unique filename without overwriting
        $second = $this->backupService->createDatabaseBackup();
        $this->assertNotEquals($filename, $second['filename']);
        $this->assertCount(2, $this->backupService->listDatabaseBackups());

        // Delete removes only the targeted file
        $this->actingAs($superAdmin)
            ->delete(route('admin.backups.destroy', ['type' => 'db', 'filename' => $filename]))
            ->assertRedirect(route('admin.backups.index'))
            ->assertSessionHas('success');

        $this->assertCount(1, $this->backupService->listDatabaseBackups());
    }

    public function test_split_part_attachments_backup_preserves_byte_for_byte_integrity_and_keeps_live_files_untouched(): void
    {
        $expectedFiles = $this->seedSamplePublicFiles();

        // Force split into multiple parts (max 2 files per part -> 3 parts for 5 files)
        $init = $this->backupService->initAttachmentsBackup('all', maxPartBytes: 1024 * 1024, maxPartFiles: 2);
        $this->assertSame(5, $init['total_files']);
        $this->assertSame(3, $init['total_parts']);

        for ($part = 1; $part <= $init['total_parts']; $part++) {
            $step = $this->backupService->processAttachmentsPart($init['token'], $part);
            $this->assertSame($part, $step['part_number']);
            $this->assertGreaterThan(0, $step['size_bytes']);
        }

        $final = $this->backupService->finalizeAttachmentsBackup($init['token'], replacePrevious: true);
        $this->assertSame(3, $final['total_parts']);
        $this->assertSame(5, $final['total_files']);

        // Staging dir must be completely removed after finalize
        $this->assertEmpty(glob($this->tempBackupDir . '/attachments/.staging_*'));

        // Extract every zip part and verify 100% byte-for-byte match
        $extracted = [];
        foreach ($final['parts'] as $partMeta) {
            $zipPath = $this->backupService->resolveBackupFile('attachments', $partMeta['filename']);
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($zipPath) === true);
            $this->assertNotFalse($zip->locateName('BACKUP_PART_INFO.txt'));

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = $zip->getNameIndex($i);
                if ($entryName === 'BACKUP_PART_INFO.txt') {
                    continue;
                }
                $extracted[$entryName] = $zip->getFromIndex($i);
            }
            $zip->close();
        }

        ksort($expectedFiles);
        ksort($extracted);
        $this->assertSame($expectedFiles, $extracted);

        // Confirm live storage/app/public files remain 100% intact
        foreach ($expectedFiles as $rel => $content) {
            $abs = $this->tempPublicDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $this->assertFileExists($abs);
            $this->assertSame($content, file_get_contents($abs));
        }
    }

    public function test_http_chunked_attachments_flow_scopes_and_safe_replace_previous(): void
    {
        $this->seedSamplePublicFiles();
        $superAdmin = $this->createUserWithRole('super_admin');

        // 1. Run receipts-only via HTTP AJAX endpoints
        $initReceipts = $this->actingAs($superAdmin)
            ->postJson(route('admin.backups.attachments.init'), ['scope' => 'receipts'])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->json('data');

        $this->assertSame(2, $initReceipts['total_files']);
        $this->assertSame(1, $initReceipts['total_parts']);

        $this->actingAs($superAdmin)
            ->postJson(route('admin.backups.attachments.part'), [
                'token' => $initReceipts['token'],
                'part' => 1,
            ])
            ->assertOk()
            ->assertJsonPath('data.files_added', 2);

        $receiptsFinal = $this->actingAs($superAdmin)
            ->postJson(route('admin.backups.attachments.finalize'), [
                'token' => $initReceipts['token'],
                'replace_previous' => true,
            ])
            ->assertOk()
            ->json('data');

        // 2. Run attachments-only via HTTP AJAX -> must NOT delete receipts backup
        $initAtt = $this->actingAs($superAdmin)
            ->postJson(route('admin.backups.attachments.init'), ['scope' => 'attachments'])
            ->assertOk()
            ->json('data');

        $this->assertSame(3, $initAtt['total_files']);

        $this->actingAs($superAdmin)
            ->postJson(route('admin.backups.attachments.part'), [
                'token' => $initAtt['token'],
                'part' => 1,
            ])
            ->assertOk();

        $attFinal1 = $this->actingAs($superAdmin)
            ->postJson(route('admin.backups.attachments.finalize'), [
                'token' => $initAtt['token'],
                'replace_previous' => true,
            ])
            ->assertOk()
            ->json('data');

        // Both receipts + attachments sets exist
        $this->assertCount(2, $this->backupService->listAttachmentBackupBatches());

        // 3. Re-run attachments-only with replace_previous=true -> replaces older attachments batch ONLY, keeps receipts!
        $initAtt2 = $this->actingAs($superAdmin)
            ->postJson(route('admin.backups.attachments.init'), ['scope' => 'attachments'])
            ->assertOk()
            ->json('data');

        $this->actingAs($superAdmin)
            ->postJson(route('admin.backups.attachments.part'), [
                'token' => $initAtt2['token'],
                'part' => 1,
            ])
            ->assertOk();

        $attFinal2 = $this->actingAs($superAdmin)
            ->postJson(route('admin.backups.attachments.finalize'), [
                'token' => $initAtt2['token'],
                'replace_previous' => true,
            ])
            ->assertOk()
            ->json('data');

        $this->assertSame(1, $attFinal2['removed_previous_parts']);
        $batches = $this->backupService->listAttachmentBackupBatches();
        $this->assertCount(2, $batches);

        // Verify download & batch delete routes
        $partFilename = $attFinal2['parts'][0]['filename'];
        $this->actingAs($superAdmin)
            ->get(route('admin.backups.download', ['type' => 'attachments', 'filename' => $partFilename]))
            ->assertOk();

        $this->actingAs($superAdmin)
            ->delete(route('admin.backups.attachments.destroy-batch', [
                'scope' => 'receipts',
                'batchId' => $receiptsFinal['batch_id'],
            ]))
            ->assertRedirect(route('admin.backups.index'))
            ->assertSessionHas('success');

        $this->assertCount(1, $this->backupService->listAttachmentBackupBatches());
    }

    public function test_mid_backup_cancel_and_incomplete_finalize_never_corrupt_previous_backups_or_live_files(): void
    {
        $expectedFiles = $this->seedSamplePublicFiles();
        $superAdmin = $this->createUserWithRole('super_admin');

        // Create an existing completed backup first
        $completed = $this->backupService->createAttachmentsBackupSync('all', true);
        $this->assertCount(1, $this->backupService->listAttachmentBackups());

        // Start a 3-part backup, build only part 1, then attempt finalize -> MUST fail safely
        $init = $this->backupService->initAttachmentsBackup('all', maxPartBytes: 1024 * 1024, maxPartFiles: 2);
        $this->backupService->processAttachmentsPart($init['token'], 1);

        try {
            $this->backupService->finalizeAttachmentsBackup($init['token'], true);
            $this->fail('Expected finalize to fail when parts 2 and 3 are missing.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('missing or empty part', $e->getMessage());
        }

        // Previous completed backup is still intact
        $this->assertCount(1, $this->backupService->listAttachmentBackups());
        $this->assertSame($completed['parts'][0]['filename'], $this->backupService->listAttachmentBackups()[0]['filename']);

        // Cancel via HTTP cleans staging completely
        $this->actingAs($superAdmin)
            ->postJson(route('admin.backups.attachments.cancel'), ['token' => $init['token']])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertEmpty(glob($this->tempBackupDir . '/attachments/.staging_*'));
        $this->assertNull($this->backupService->getActiveStagingInfo());

        // Live files untouched
        foreach ($expectedFiles as $rel => $content) {
            $abs = $this->tempPublicDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
            $this->assertSame($content, file_get_contents($abs));
        }
    }

    public function test_stale_staging_folders_older_than_one_hour_are_auto_swept(): void
    {
        $this->backupService->ensureBackupDirs();
        $staleDir = $this->tempBackupDir . DIRECTORY_SEPARATOR . 'attachments' . DIRECTORY_SEPARATOR . '.staging_' . str_repeat('b', 24);
        mkdir($staleDir, 0755, true);
        $stateFile = $staleDir . DIRECTORY_SEPARATOR . 'state.json';
        file_put_contents($stateFile, '{}');
        touch($stateFile, time() - 7200);
        touch($staleDir, time() - 7200);

        $cleaned = $this->backupService->cleanupStaleArtifacts();
        $this->assertGreaterThanOrEqual(1, $cleaned);
        $this->assertDirectoryDoesNotExist($staleDir);
    }

    public function test_path_traversal_and_invalid_filenames_are_rejected(): void
    {
        $superAdmin = $this->createUserWithRole('super_admin');

        $this->actingAs($superAdmin)
            ->get('/admin/backups/db/..%2F.env/download')
            ->assertStatus(404);

        $this->actingAs($superAdmin)
            ->get(route('admin.backups.download', ['type' => 'db', 'filename' => 'malicious.sql.gz']))
            ->assertStatus(404);

        $this->expectException(RuntimeException::class);
        $this->backupService->resolveBackupFile('db', '../.htaccess');
    }

    public function test_artisan_cli_backup_command_creates_both_db_and_attachments_backups(): void
    {
        $this->seedSamplePublicFiles();

        $exitCode = Artisan::call('ticketing:backup', [
            '--db' => true,
            '--attachments' => true,
            '--scope' => 'all',
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertCount(1, $this->backupService->listDatabaseBackups());
        $this->assertCount(1, $this->backupService->listAttachmentBackupBatches());
    }
}
