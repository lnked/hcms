<?php

declare(strict_types=1);

namespace Cms\Tests\Backup;

use Cms\Backup\BackupArchiver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;
use ZipArchive;

final class DataBackupServiceTest extends TestCase
{
    private const FILE_MODE_BITS = 0777;
    private const FIRST = 'data-20261231T235959';
    private const NEXT = 'data-20270101T000000';
    private const TIMEOUT_SECONDS = 5;
    private const SIGKILL = 9;
    private string $root;
    private string $backups;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/hcms-backup-' . bin2hex(random_bytes(8));
        $this->backups = $this->root . '/storage/backups';
        mkdir($this->backups, 0700, true);
        mkdir($this->root . '/storage/uploads');
        file_put_contents($this->root . '/storage/uploads/test.txt', 'test media');
        touch($this->root . '/storage/installed.lock');
        file_put_contents($this->root . '/.env', 'DB_DATABASE=isolated');
        copy(\dirname(__DIR__, 2) . '/cms', $this->root . '/cms');
        mkdir($this->root . '/vendor');
        touch($this->root . '/vendor/autoload.php');
    }

    protected function tearDown(): void
    {
        (new BackupArchiver())->removeTree($this->root);
    }

    public function testHttpReservationSurvivesUntilShutdownFinishes(): void
    {
        touch($this->root . '/pause-dump');
        [$process, $input, $output] = $this->start('http');
        try {
            self::assertStringStartsWith('202 ', (string) fgets($output));
            $this->assertBusy();
            fwrite($input, "start\n");
            self::assertSame("dump\n", fgets($output));
            $this->assertBusy();
        } finally {
            fclose($input);
            fclose($output);
            proc_close($process);
        }
        self::assertFileExists($this->root . '/storage/backup.lock');
        self::assertCount(1, glob($this->backups . '/*.zip'));
        $this->assertArchive(self::FIRST);
    }

    /** @return iterable<string, array{string}> */
    public static function zipConsumers(): iterable
    {
        yield 'download' => ['download'];
        yield 'push' => ['push'];
    }

    #[DataProvider('zipConsumers')]
    public function testOnlyCreatorCanArchiveDuringDump(string $mode): void
    {
        touch($this->root . '/pause-dump');
        [$process, $input, $output] = $this->start('cli');
        $path = $this->backups . '/' . self::FIRST;
        try {
            self::assertSame("dump\n", fgets($output));
            file_put_contents($path . '/database.sql', 'incomplete');
            [$code, $response] = $this->runWorker($mode);
            self::assertSame(0, $code);
            self::assertFileDoesNotExist($path . '.zip');
            self::assertStringContainsString('already running', $response);
        } finally {
            fclose($input);
            stream_get_contents($output);
            fclose($output);
            proc_close($process);
        }
        $this->assertArchive(self::FIRST);
    }

    public function testReadyZipRemainsDownloadableWhileAnotherBackupRuns(): void
    {
        $this->create();
        $path = $this->backups . '/' . self::FIRST . '.zip';
        $lock = fopen($this->root . '/storage/backup.lock', 'c');
        try {
            self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
            [$code, $response] = $this->runWorker('download');
            self::assertSame(0, $code);
            self::assertSame('200 ' . file_get_contents($path) . "\n", $response);
        } finally {
            fclose($lock);
        }
        unlink($path);
        $this->runWorker('download');
        $this->assertArchive(self::FIRST);
    }

    /** @return iterable<string, array{string}> */
    public static function localManifestStates(): iterable
    {
        yield 'ZIP only' => ['missing-directory'];
        yield 'cannot update manifest' => ['blocked'];
        yield 'writable manifest' => ['writable'];
    }

    #[DataProvider('localManifestStates')]
    public function testPushReportsSuccessfulUploadRegardlessOfLocalManifest(string $state): void
    {
        $this->create();
        $dir = $this->backups . '/' . self::FIRST;
        $manifest = $dir . '/manifest.json';
        if ($state === 'missing-directory') {
            (new BackupArchiver())->removeTree($dir);
        } elseif ($state === 'blocked') {
            unlink($manifest);
            mkdir($manifest);
        }

        [$code, $response] = $this->runWorker('push');
        self::assertSame(0, $code, $response);
        self::assertSame(self::FIRST . ".zip\n", file_get_contents($this->root . '/uploads.log'));
        self::assertFileEquals($dir . '.zip', $this->root . '/uploaded.zip');
        self::assertStringStartsWith('200 ', $response);
        self::assertSame(
            ['data' => ['id' => self::FIRST, 'provider' => 'dropbox']],
            json_decode(substr($response, \strlen('200 ')), true),
        );
        if ($state === 'missing-directory') {
            self::assertDirectoryDoesNotExist($dir);
        } elseif ($state === 'writable') {
            self::assertSame(['dropbox'], json_decode((string) file_get_contents($manifest), true)['destinations']);
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function manifestModes(): iterable
    {
        yield 'shared group' => ['group-mask', 0660];
        yield 'owner only' => ['private-mask', 0600];
    }

    #[DataProvider('manifestModes')]
    public function testNewManifestMatchesSqlPermissions(string $mask, int $mode): void
    {
        touch($this->root . '/' . $mask);
        $this->create();
        $dir = $this->backups . '/' . self::FIRST;
        self::assertSame($mode, fileperms($dir . '/database.sql') & self::FILE_MODE_BITS);
        self::assertSame($mode, fileperms($dir . '/manifest.json') & self::FILE_MODE_BITS);
    }

    #[DataProvider('manifestModes')]
    public function testPushPreservesManifestModeEvenWhenUmaskChanges(string $mask, int $mode): void
    {
        touch($this->root . '/' . ($mask === 'group-mask' ? 'private-mask' : 'group-mask'));
        $this->create();
        $manifest = $this->backups . '/' . self::FIRST . '/manifest.json';
        chmod($manifest, $mode);
        [, $response] = $this->runWorker('push');
        self::assertStringStartsWith('200 ', $response);
        clearstatcache(true, $manifest);
        self::assertSame($mode, fileperms($manifest) & self::FILE_MODE_BITS);
        self::assertSame(['dropbox'], json_decode((string) file_get_contents($manifest), true)['destinations']);
    }

    public function testFailedChmodDoesNotPublishTemporaryManifest(): void
    {
        touch($this->root . '/group-mask');
        touch($this->root . '/fail-chmod');
        [$code, $response] = $this->runWorker('cli');
        self::assertSame(1, $code, $response);
        self::assertStringContainsString('Cannot write backup manifest', $response);
        $dir = $this->backups . '/' . self::FIRST;
        self::assertDirectoryDoesNotExist($dir);

        unlink($this->root . '/fail-chmod');
        $this->create();
        $previous = file_get_contents($dir . '/manifest.json');
        touch($this->root . '/fail-chmod');
        [, $response] = $this->runWorker('push');
        self::assertStringStartsWith('200 ', $response);
        self::assertSame($previous, file_get_contents($dir . '/manifest.json'));
        self::assertSame([], glob($dir . '/.manifest-*'));
    }

    public function testCreateStillRequiresWritableManifest(): void
    {
        touch($this->root . '/pause-dump');
        [$process, $input, $output] = $this->start('cli');
        $dir = $this->backups . '/' . self::FIRST;
        try {
            self::assertSame("dump\n", fgets($output));
            mkdir($dir . '/manifest.json');
        } finally {
            fclose($input);
            $response = stream_get_contents($output);
            fclose($output);
            $code = proc_close($process);
        }
        self::assertSame(1, $code);
        self::assertStringContainsString('Cannot write backup manifest', (string) $response);
        self::assertDirectoryDoesNotExist($dir);
        self::assertFileDoesNotExist($dir . '.zip');
    }

    /** @return iterable<string, array{string}> */
    public static function creationModes(): iterable
    {
        yield 'HTTP' => ['http'];
        yield 'CLI' => ['cli'];
    }

    #[DataProvider('creationModes')]
    public function testInvalidProviderResponsePreservesBackup(string $mode): void
    {
        touch($this->root . '/invalid-utf8');
        [$code, $response] = $this->runWorker($mode);
        self::assertSame(0, $code, $response);
        if ($mode === 'http') {
            self::assertStringStartsWith('202 ', $response);
        } else {
            self::assertStringContainsString('Backup created: ' . self::FIRST, $response);
            self::assertStringContainsString('Push error (dropbox): upload failed:', $response);
        }
        $this->assertArchive(self::FIRST);
        $manifest = $this->backups . '/' . self::FIRST . '/manifest.json';
        $status = $this->root . '/storage/backup-status.json';
        self::assertSame('done', json_decode((string) file_get_contents($status), true)['state']);
        foreach ([$manifest, $status] as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            self::assertSame("upload failed: \u{FFFD}", $data['pushErrors']['dropbox']);
        }
    }

    private function assertBusy(): void
    {
        [$code, $response] = $this->runWorker('http');
        self::assertSame(0, $code, $response);
        self::assertStringStartsWith('409 ', $response);
        self::assertStringContainsString('BACKUP_BUSY', $response);
        [$code, $response] = $this->runWorker('cli');
        self::assertSame(1, $code, $response);
        self::assertStringContainsString('already running', $response);
    }

    public function testTwoCreatesInOneSecondPreserveBothArchives(): void
    {
        $this->create();
        $this->create();
        $this->assertArchive(self::FIRST);
        $this->assertArchive(self::NEXT);
    }

    public function testRetentionDoesNotReuseRemoteKeysAfterDeletingOldestBackup(): void
    {
        touch($this->root . '/keep-one');
        touch($this->root . '/upload');
        file_put_contents($this->root . '/storage/backup.lock', (string) getmypid());
        $this->create();
        $this->create();
        $this->create();
        self::assertSame(
            [self::FIRST . '.zip', self::NEXT . '.zip', 'data-20270101T000001.zip'],
            file($this->root . '/uploads.log', FILE_IGNORE_NEW_LINES),
        );
        self::assertCount(1, glob($this->backups . '/*.zip'));
        $this->assertArchive('data-20270101T000001');
    }

    public function testRotationKeepsLastTwoGenerationsWhenWallClockDoesNotAdvance(): void
    {
        touch($this->root . '/keep-two');
        $generations = ['one', 'two', 'three', 'four', 'five'];
        foreach ($generations as $generation) {
            file_put_contents($this->root . '/storage/uploads/generation', $generation);
            $this->create();
        }
        $remaining = [];
        foreach (glob($this->backups . '/*.zip') as $archive) {
            $zip = new ZipArchive();
            self::assertTrue($zip->open($archive, ZipArchive::CHECKCONS));
            $remaining[] = $zip->getFromName('uploads/generation');
            $zip->close();
        }
        self::assertSame(['four', 'five'], $remaining);
    }

    public function testIdExhaustionDoesNotWrapOrRemoveExistingArchives(): void
    {
        $last = $this->backups . '/data-99991231T235959.zip';
        file_put_contents($last, 'last');
        [$code, $response] = $this->runWorker('cli');
        self::assertSame(1, $code, $response);
        self::assertSame('last', file_get_contents($last));
        self::assertSame([$last], glob($this->backups . '/*'));
        unlink($last);
        touch($this->backups . '/data-99991232T235959.zip');
        $this->create();
        $this->assertArchive(self::FIRST);
    }

    /** @return iterable<string, array{string}> */
    public static function finalizationFailures(): iterable
    {
        yield 'short final manifest write' => ['short-manifest'];
        yield 'status of next provider' => ['fail-next-status'];
        yield 'final status' => ['fail-done'];
    }

    #[DataProvider('finalizationFailures')]
    public function testFailureAfterUploadPreservesArchiveAndReservesRemoteKey(string $failure): void
    {
        $this->create();
        touch($this->root . '/keep-one');
        touch($this->root . '/upload');
        touch($this->root . '/' . $failure);
        [$code, $response] = $this->runWorker('cli');
        self::assertSame(1, $code, $response);
        self::assertSame(self::NEXT . ".zip\n", file_get_contents($this->root . '/uploads.log'));
        $dir = $this->backups . '/' . self::NEXT;
        self::assertFileEquals($this->root . '/uploaded.zip', $dir . '.zip');
        if ($failure === 'fail-done') {
            self::assertFileDoesNotExist($this->backups . '/' . self::FIRST . '.zip');
        } else {
            $this->assertArchive(self::FIRST);
        }
        $this->assertArchive(self::NEXT);
        self::assertSame(['.', '..', 'database.sql', 'manifest.json', 'uploads'], scandir($dir));
        $manifest = json_decode((string) file_get_contents($dir . '/manifest.json'), true);
        self::assertSame(self::NEXT, $manifest['id']);
        self::assertSame($failure === 'fail-done' ? ['dropbox'] : [], $manifest['destinations']);
        $status = json_decode((string) file_get_contents($this->root . '/storage/backup-status.json'), true);
        self::assertSame('failed', $status['state']);

        unlink($this->root . '/' . $failure);
        $this->create();
        self::assertSame(
            [self::NEXT . '.zip', 'data-20270101T000001.zip'],
            file($this->root . '/uploads.log', FILE_IGNORE_NEW_LINES),
        );
        self::assertCount(1, glob($this->backups . '/*.zip'));
        $this->assertArchive('data-20270101T000001');
    }

    public function testCrashReleasesLockAndRetrySkipsUnfinishedDirectory(): void
    {
        touch($this->root . '/pause-dump');
        [$process, $input, $output] = $this->start('cli');
        try {
            self::assertSame("dump\n", fgets($output));
            $this->assertBusy();
        } finally {
            proc_terminate($process, self::SIGKILL);
            fclose($input);
            fclose($output);
            proc_close($process);
        }
        unlink($this->root . '/pause-dump');
        touch($this->root . '/keep-one');
        $partial = $this->backups . '/' . self::FIRST . '/database.sql';
        file_put_contents($partial, 'interrupted');
        $this->create();
        [, $download] = $this->runWorker('download');
        [, $push] = $this->runWorker('push');
        self::assertFileDoesNotExist($this->backups . '/' . self::FIRST . '.zip');
        self::assertFileDoesNotExist($this->root . '/uploads.log');
        self::assertStringStartsWith('404 ', $download);
        self::assertStringStartsWith('422 ', $push);
        [, $list] = $this->runWorker('list');
        self::assertStringNotContainsString(self::FIRST, $list);
        self::assertStringContainsString(self::NEXT, $list);
        self::assertSame('interrupted', file_get_contents($partial));
        $this->assertArchive(self::NEXT);
    }

    public function testRebuildingZipRequiresSqlAndMatchingManifest(): void
    {
        $dir = $this->backups . '/' . self::FIRST;
        mkdir($dir);
        file_put_contents($dir . '/manifest.json', json_encode(['id' => self::FIRST]));
        [, $response] = $this->runWorker('download');
        self::assertStringStartsWith('404 ', $response);
        file_put_contents($dir . '/database.sql', 'SELECT 1;');
        file_put_contents($dir . '/manifest.json', json_encode(['id' => self::NEXT]));
        [, $response] = $this->runWorker('push');
        self::assertStringStartsWith('422 ', $response);
        self::assertFileDoesNotExist($this->root . '/uploads.log');
        self::assertFileDoesNotExist($dir . '.zip');
    }

    public function testSafetySnapshotCanStillBeArchived(): void
    {
        $id = 'data-pre-restore-20261231T235959';
        $dir = $this->backups . '/' . $id;
        mkdir($dir);
        file_put_contents($dir . '/database.sql', 'SELECT 1;');
        file_put_contents($dir . '/manifest.json', json_encode(['id' => $id, 'kind' => 'pre-restore']));
        [, $response] = $this->runWorker('safety-download');
        self::assertStringStartsWith('200 ', $response);
        self::assertFileExists($dir . '.zip');
        [, $response] = $this->runWorker('list');
        self::assertStringNotContainsString($id, $response);
    }

    /** @return iterable<string, array{string, string}> */
    public static function safetyFailures(): iterable
    {
        yield 'SQL short write' => ['short-write', 'Cannot write SQL dump'];
        yield 'manifest temp file unavailable' => ['fail-tempnam', 'Cannot write backup manifest'];
    }

    #[DataProvider('safetyFailures')]
    public function testFailedSafetySnapshotEndsRestoreBeforeSql(string $failure, string $error): void
    {
        $this->create();
        touch($this->root . '/' . $failure);
        [, $response] = $this->runWorker('restore');
        self::assertStringStartsWith('422 ', $response);
        self::assertStringContainsString($error, $response);
        self::assertFileDoesNotExist($this->root . '/restore-sql-started');
        $status = $this->restoreStatus();
        self::assertSame($error, $status['error']);
        self::assertArrayNotHasKey('safety', $status);
        $this->assertArchive(self::FIRST);
    }

    /** @return array<string, mixed> */
    private function restoreStatus(): array
    {
        [, $response] = $this->runWorker('status');
        self::assertStringStartsWith('200 ', $response);
        $status = json_decode(substr($response, \strlen('200 ')), true)['data'];
        self::assertSame('failed', $status['state']);
        self::assertSame('restore-error', $status['step']);
        self::assertSame(self::FIRST, $status['id']);

        return $status;
    }

    public function testRestoreUsesZipWithoutChangingLegacyDirectory(): void
    {
        $this->create();
        $dir = $this->backups . '/' . self::FIRST;
        file_put_contents($dir . '/manifest.json', '{}');
        file_put_contents($dir . '/database.sql', 'interrupted');
        file_put_contents($dir . '/uploads/test.txt', 'stale media');
        file_put_contents($this->root . '/storage/uploads/test.txt', 'current media');
        touch($this->root . '/accept-sql');
        [, $response] = $this->runWorker('restore');
        self::assertStringStartsWith('200 ', $response);
        self::assertStringContainsString('SET NAMES utf8mb4', (string) file_get_contents($this->root . '/restored.sql'));
        self::assertSame('test media', file_get_contents($this->root . '/storage/uploads/test.txt'));
        self::assertSame('interrupted', file_get_contents($dir . '/database.sql'));
        self::assertSame('{}', file_get_contents($dir . '/manifest.json'));
        self::assertSame('stale media', file_get_contents($dir . '/uploads/test.txt'));
        self::assertSame([], glob($this->backups . '/.restore-*'));
        $this->assertArchive(self::FIRST);
    }

    public function testRestoreCleansTemporaryDirectoryWhenSqlFails(): void
    {
        $this->create();
        $dir = $this->backups . '/' . self::FIRST;
        unlink($dir . '/manifest.json');
        file_put_contents($dir . '/database.sql', 'interrupted');
        [, $response] = $this->runWorker('restore');
        self::assertStringStartsWith('422 ', $response);
        self::assertStringContainsString('Test database boundary reached', $response);
        self::assertSame([], glob($this->backups . '/.restore-*'));
        self::assertSame('interrupted', file_get_contents($dir . '/database.sql'));
        self::assertFileDoesNotExist($dir . '/manifest.json');
        [, $response] = $this->runWorker('download');
        self::assertStringStartsWith('200 ', $response);
    }

    public function testRestoreRejectsSymlinkAndIncompleteBackupWithoutZip(): void
    {
        $this->create();
        $dir = $this->backups . '/' . self::FIRST;
        rename($dir, $this->root . '/other');
        symlink($this->root . '/other', $dir);
        [, $response] = $this->runWorker('restore');
        self::assertStringStartsWith('422 ', $response);
        self::assertTrue(is_link($dir));
        unlink($dir);
        unlink($dir . '.zip');
        mkdir($dir);
        file_put_contents($dir . '/database.sql', 'interrupted');
        [, $response] = $this->runWorker('restore');
        self::assertStringStartsWith('422 ', $response);
        self::assertFileDoesNotExist($this->root . '/restore-sql-started');
        self::assertSame('interrupted', file_get_contents($dir . '/database.sql'));
    }

    public function testRestoreCanRetryWithRepairedZipAfterExtractionFails(): void
    {
        $this->create();
        $dir = $this->backups . '/' . self::FIRST;
        $zip = $dir . '.zip';
        (new BackupArchiver())->removeTree($dir);
        rename($zip, $this->root . '/valid.zip');
        file_put_contents($zip, 'invalid ZIP');
        [, $response] = $this->runWorker('restore');
        self::assertStringContainsString('Cannot open zip', $response);
        self::assertSame('invalid ZIP', file_get_contents($zip));
        self::assertSame([], glob($this->backups . '/data-pre-restore-*'));

        rename($this->root . '/valid.zip', $zip);
        [, $response] = $this->runWorker('restore');
        self::assertStringContainsString('Test database boundary reached', $response);
        self::assertFileExists($dir . '/manifest.json');
        self::assertFileExists($this->root . '/restore-sql-started');
        self::assertSame('data-pre-restore-20261231T235959', $this->restoreStatus()['safety']);
        $this->assertArchive(self::FIRST);
    }

    public function testRestoreRejectsMismatchedManifestExtractedFromZipBeforeDatabaseAccess(): void
    {
        $dir = $this->backups . '/' . self::FIRST;
        $zip = new ZipArchive();
        self::assertTrue($zip->open($dir . '.zip', ZipArchive::CREATE));
        $zip->addFromString('database.sql', 'SELECT 1;');
        $zip->addFromString('manifest.json', json_encode(['id' => self::NEXT]));
        $zip->close();
        [, $response] = $this->runWorker('restore');
        self::assertStringStartsWith('422 ', $response);
        self::assertSame([], glob($this->backups . '/data-pre-restore-*'));
        self::assertFileExists($dir . '.zip');
        self::assertDirectoryDoesNotExist($dir);

        mkdir($dir);
        file_put_contents($dir . '/manifest.json', '{}');
        [, $response] = $this->runWorker('restore');
        self::assertStringStartsWith('422 ', $response);
        self::assertFileDoesNotExist($this->root . '/restore-sql-started');
        self::assertSame([], glob($this->backups . '/.restore-*'));
        self::assertSame('{}', file_get_contents($dir . '/manifest.json'));
        (new BackupArchiver())->removeTree($dir);

        touch($this->root . '/replace-directory');
        [, $response] = $this->runWorker('restore');
        self::assertStringStartsWith('422 ', $response);
        self::assertFileExists($dir . '/other-owner');
    }

    public function testRetentionKeepsCurrentBackupEvenWithFutureIdAndSkipsOrphanZip(): void
    {
        touch($this->root . '/keep-one');
        $orphan = $this->backups . '/' . self::FIRST . '.zip';
        file_put_contents($orphan, 'previous archive');
        $future = 'data-20300101T000000';
        mkdir($this->backups . '/' . $future);
        file_put_contents($this->backups . '/' . $future . '/database.sql', 'SELECT 1;');
        file_put_contents($this->backups . '/' . $future . '/manifest.json', json_encode(['id' => $future]));
        $this->create();
        self::assertSame('previous archive', file_get_contents($orphan));
        self::assertDirectoryDoesNotExist($this->backups . '/' . $future);
        $this->assertArchive('data-20300101T000001');
        $manifest = $this->backups . '/data-20300101T000001/manifest.json';
        $data = json_decode((string) file_get_contents($manifest), true);
        self::assertSame('2026-12-31T23:59:59+00:00', $data['createdAt']);
    }

    /** @return iterable<string, array{string}> */
    public static function failures(): iterable
    {
        yield 'SQL short write' => ['short-write'];
        yield 'occupied zip path' => ['break-zip'];
    }

    #[DataProvider('failures')]
    public function testWriteFailureCleansUpOnlyOwnedFilesAndAllowsRetry(string $failure): void
    {
        $marker = $this->root . '/' . $failure;
        touch($marker);
        [$code, $response] = $this->runWorker('cli');
        self::assertSame(1, $code, $response);
        self::assertDirectoryDoesNotExist($this->backups . '/' . self::FIRST);
        unlink($marker);
        $this->create();
        $this->assertArchive($failure === 'break-zip' ? self::NEXT : self::FIRST);
    }

    public function testInterruptedTraversalDiscardsPartialZip(): void
    {
        $source = $this->root . '/storage/uploads';
        $blocked = $source . '/unreadable';
        $target = $this->root . '/partial.zip';
        mkdir($blocked, 0000);
        try {
            if (is_readable($blocked)) {
                self::markTestSkipped('Cannot simulate an unreadable directory as a privileged user');
            }
            (new BackupArchiver())->zipDirectory($source, $target);
            self::fail('Traversal should have failed');
        } catch (UnexpectedValueException) {
            self::assertFileDoesNotExist($target);
        } finally {
            chmod($blocked, 0700);
        }
    }

    public function testZipWriteFailureIsReported(): void
    {
        $this->expectException(RuntimeException::class);
        @(new BackupArchiver())->zipDirectory($this->root . '/storage/uploads', $this->root . '/missing/test.zip');
    }

    public function testCannotQueueWithoutWritingStatus(): void
    {
        $path = $this->root . '/storage/backup-status.json';
        mkdir($path);
        [$code, $response] = $this->runWorker('http');
        self::assertSame(0, $code, $response);
        self::assertStringStartsWith('409 ', $response);
        self::assertSame([], glob($this->backups . '/*'));
        rmdir($path);
        $this->create();
    }

    private function create(): void
    {
        [$code, $response] = $this->runWorker('cli');
        self::assertSame(0, $code, $response);
        self::assertStringContainsString('Backup created:', $response);
    }

    private function assertArchive(string $id): void
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->backups . '/' . $id . '.zip', ZipArchive::CHECKCONS));
        self::assertStringContainsString('SET FOREIGN_KEY_CHECKS=1;', (string) $zip->getFromName('database.sql'));
        self::assertSame('test media', $zip->getFromName('uploads/test.txt'));
        self::assertSame($id, json_decode((string) $zip->getFromName('manifest.json'), true)['id']);
        $zip->close();
    }

    /** @return array{int, string} */
    private function runWorker(string $mode): array
    {
        [$process, $input, $output] = $this->start($mode);
        fclose($input);
        $response = '';
        $write = $except = null;
        stream_set_blocking($output, false);
        while (!feof($output)) {
            $read = [$output];
            if (stream_select($read, $write, $except, self::TIMEOUT_SECONDS) !== 1) {
                proc_terminate($process);
                break;
            }
            $response .= stream_get_contents($output);
        }
        fclose($output);

        return [proc_close($process), (string) $response];
    }

    /** @return array{resource, resource, resource} */
    private function start(string $mode): array
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/backup-worker.php', $mode],
            [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], self::TIMEOUT_SECONDS);

        return [$process, $pipes[0], $pipes[1]];
    }
}
