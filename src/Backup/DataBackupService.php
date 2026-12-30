<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Core\Paths;
use Cms\Core\Version;
use Cms\Database\Connection;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
use Throwable;

final class DataBackupService
{
    private const ID_TIME_FORMAT = 'Ymd\THis';
    private const DIRECTORY_MODE = 0755;
    private const PRIVATE_DIRECTORY_MODE = 0700;
    private const RESTORE_SUFFIX_BYTES = 16;
    private const FILE_MODE_BITS = 0777;
    private const FILE_READ_WRITE_BITS = 0666;

    private readonly BackupArchiver $archiver;
    private readonly SqlDumper $dumper;
    private readonly SqlRestorer $restorer;

    public function __construct(
        private readonly Paths $paths,
        private readonly Connection $db,
        private readonly BackupRemoteSettings $remoteSettings,
        private readonly RemoteDriverFactory $drivers,
    ) {
        $this->archiver = new BackupArchiver();
        $this->dumper = new SqlDumper($db);
        $this->restorer = new SqlRestorer($db);
    }

    public function backupsDir(): string
    {
        return $this->paths->storage() . '/backups';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $dir = $this->backupsDir();
        if (!is_dir($dir)) {
            return [];
        }
        $items = [];
        foreach (scandir($dir) ?: [] as $name) {
            if (!str_starts_with($name, 'data-') || str_starts_with($name, 'data-pre-restore-')) {
                continue;
            }
            $path = $dir . '/' . $name;
            if (!is_dir($path)) {
                continue;
            }
            $manifest = $this->readyManifest($path);
            $zip = $path . '.zip';
            if ($manifest === null && !is_file($zip)) {
                continue;
            }
            $items[] = [
                'id' => $name,
                'createdAt' => $manifest['createdAt'] ?? null,
                'appVersion' => $manifest['appVersion'] ?? null,
                'tables' => $manifest['tables'] ?? [],
                'mediaBytes' => $manifest['mediaBytes'] ?? 0,
                'destinations' => $manifest['destinations'] ?? [],
                'hasZip' => is_file($zip),
                'sizeBytes' => $this->dirSize($path) + (is_file($zip) ? (int) filesize($zip) : 0),
            ];
        }
        usort(
            $items,
            static fn (array $a, array $b): int => strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? '')),
        );

        return $items;
    }

    /**
     * @param list<string> $pushTo
     * @return array<string, mixed>
     */
    public function create(array $pushTo = []): array
    {
        $lock = $this->acquireCreateLock();
        try {
            return $this->createLocked($pushTo);
        } finally {
            fclose($lock);
        }
    }

    /** @return resource */
    private function acquireCreateLock()
    {
        // Never unlink this file: every contender must lock the same inode.
        $lock = @fopen($this->paths->storage() . '/backup.lock', 'c');
        if ($lock === false) {
            throw new RuntimeException('Cannot open backup lock');
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            throw new RuntimeException('A backup job is already running');
        }

        return $lock;
    }

    private function nextBackupTimestamp(): int
    {
        $names = @scandir($this->backupsDir(), SCANDIR_SORT_DESCENDING);
        if ($names === false) {
            throw new RuntimeException('Cannot list backup directory');
        }

        // Retention always leaves the newest ID. Never fill gaps left by older
        // generations: their ZIP names may still exist on remote providers.
        $now = time();
        $utc = new DateTimeZone('UTC');
        foreach ($names as $name) {
            if (preg_match('/^data-(\d{8}T\d{6})(?:\.zip)?$/D', $name, $matches) !== 1) {
                continue;
            }
            $date = DateTimeImmutable::createFromFormat(self::ID_TIME_FORMAT, $matches[1], $utc);
            if ($date !== false && $date->format(self::ID_TIME_FORMAT) === $matches[1]) {
                return max($now, $date->getTimestamp() + 1);
            }
        }

        return $now;
    }

    private function reserveDirectory(): string
    {
        $this->assertWritable();
        for ($timestamp = $this->nextBackupTimestamp();; ++$timestamp) {
            $id = $this->assertBackupId('data-' . gmdate(self::ID_TIME_FORMAT, $timestamp));
            $dir = $this->backupsDir() . '/' . $id;
            if (file_exists($dir . '.zip') || is_link($dir . '.zip')) {
                continue;
            }
            if (@mkdir($dir, self::DIRECTORY_MODE)) {
                return $id;
            }
            if (!file_exists($dir) && !is_link($dir)) {
                throw new RuntimeException('Cannot create backup directory');
            }
        }
    }

    /**
     * @param list<string> $pushTo
     * @return array<string, mixed>
     */
    private function createLocked(array $pushTo): array
    {
        $id = null;
        $dir = null;
        $complete = false;
        try {
            $id = $this->reserveDirectory();
            $dir = $this->backupsDir() . '/' . $id;
            $this->writeCreateStatus('running', 'dump', null, ['id' => $id]);
            $tables = $this->dumper->dumpToFile($dir . '/database.sql');
            $this->writeCreateStatus('running', 'media', null, ['id' => $id]);
            $mediaBytes = $this->archiver->copyTree($this->paths->media(), $dir . '/uploads');

            $manifest = [
                'id' => $id,
                'createdAt' => gmdate('c'),
                'appVersion' => Version::current(),
                'phpVersion' => PHP_VERSION,
                'tables' => $tables,
                'mediaBytes' => $mediaBytes,
                'destinations' => [],
            ];
            $this->writeManifest($dir, $manifest);

            $this->writeCreateStatus('running', 'archive', null, ['id' => $id]);
            $zipPath = $this->backupsDir() . '/' . $id . '.zip';
            $this->archiver->zipDirectory($dir, $zipPath);

            // A provider may accept this ZIP before later metadata writes fail.
            // Keep the local copy and its ID so a retry cannot reuse the remote key.
            $complete = true;
            $pushed = [];
            $errors = [];
            foreach ($pushTo as $provider) {
                $provider = strtolower(trim($provider));
                if (!\in_array($provider, BackupRemoteSettings::ALL_PROVIDERS, true)) {
                    continue;
                }
                $this->writeCreateStatus('running', 'push:' . $provider, null, ['id' => $id]);
                try {
                    $driver = $this->drivers->make($provider);
                    if (!$driver->connected()) {
                        throw new RuntimeException($provider . ' is not connected');
                    }
                    $driver->upload($zipPath, $id . '.zip');
                    $pushed[] = $provider;
                } catch (Throwable $e) {
                    $errors[$provider] = $e->getMessage();
                }
            }

            $manifest['destinations'] = $pushed;
            if ($errors !== []) {
                $manifest['pushErrors'] = $errors;
            }
            $this->writeManifest($dir, $manifest);

            $this->enforceRetention($id);
            $this->writeCreateStatus('done', 'complete', null, [
                'id' => $id,
                'destinations' => $pushed,
                'pushErrors' => $errors,
            ]);

            return [
                'id' => $id,
                'destinations' => $pushed,
                'pushErrors' => $errors,
                'tables' => \count($tables),
                'mediaBytes' => $mediaBytes,
            ];
        } catch (Throwable $e) {
            if (!$complete && $dir !== null) {
                $this->archiver->removeTree($dir);
            }
            $this->writeStatus('failed', 'error', $e->getMessage(), ['id' => $id]);

            throw $e;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function push(string $id, string $provider): array
    {
        $id = $this->assertBackupId($id);
        $zipPath = $this->ensureZip($id);
        $driver = $this->drivers->make($provider);
        if (!$driver->connected()) {
            throw new RuntimeException($provider . ' is not connected');
        }
        $dir = $this->backupsDir() . '/' . $id;
        $hasDirectory = is_dir($dir);
        $driver->upload($zipPath, $id . '.zip');
        if ($hasDirectory) {
            try {
                $this->recordDestination($dir, $provider);
            } catch (RuntimeException | \JsonException) {
                // The remote upload succeeded. Retrying would send the same archive again.
            }
        }

        return ['id' => $id, 'provider' => $provider];
    }

    private function recordDestination(string $dir, string $provider): void
    {
        $manifest = $this->readManifest($dir);
        $dest = $manifest['destinations'] ?? [];
        if (!\is_array($dest)) {
            $dest = [];
        }
        if (!\in_array($provider, $dest, true)) {
            $dest[] = $provider;
        }
        $manifest['destinations'] = array_values($dest);
        $this->writeManifest($dir, $manifest);
    }

    /**
     * @return array{id: string, safetyBackup: string}
     */
    public function restore(string $id, bool $confirm): array
    {
        if (!$confirm) {
            throw new RuntimeException('Restore requires confirm=true');
        }
        $id = $this->assertBackupId($id);
        $dir = $this->backupsDir() . '/' . $id;
        if (is_link($dir)) {
            throw new RuntimeException('Incomplete backup: ' . $id);
        }
        if ($this->readyManifest($dir) !== null) {
            return $this->restoreFromDirectory($dir, $id);
        }

        $zip = $dir . '.zip';
        if (!is_file($zip)) {
            throw new RuntimeException('Backup not found: ' . $id);
        }
        // Older backups can have an empty local manifest but a valid archived one.
        // Never extract over the existing directory or use its unverified contents.
        $temporary = is_dir($dir);
        if ($temporary) {
            $dir = $this->backupsDir() . '/.restore-' . bin2hex(random_bytes(self::RESTORE_SUFFIX_BYTES));
        }
        if (!@mkdir($dir, $temporary ? self::PRIVATE_DIRECTORY_MODE : self::DIRECTORY_MODE)) {
            throw new RuntimeException('Cannot extract backup');
        }

        $created = @lstat($dir);
        $validated = false;
        try {
            $this->archiver->extractZip($zip, $dir);
            if ($this->readyManifest($dir, $id) === null) {
                throw new RuntimeException('Incomplete backup: ' . $id);
            }
            $validated = true;

            return $this->restoreFromDirectory($dir, $id);
        } finally {
            // A concurrent operation may have replaced the extraction directory.
            if (($temporary || !$validated) && $created !== false) {
                clearstatcache(true, $dir);
                $current = @lstat($dir);
                if (
                    $current !== false
                    && $current['dev'] === $created['dev']
                    && $current['ino'] === $created['ino']
                ) {
                    $this->archiver->removeTree($dir);
                }
            }
        }
    }

    /** @return array{id: string, safetyBackup: string} */
    private function restoreFromDirectory(string $dir, string $id): array
    {
        $context = ['id' => $id];
        try {
            $this->writeStatus('running', 'pre-restore-backup', null, $context);
            $context['safety'] = $this->createSafetySnapshot();
            $this->writeStatus('running', 'restore-sql', null, $context);
            $this->restorer->restoreFromFile($dir . '/database.sql');

            $uploadsSrc = $dir . '/uploads';
            if (is_dir($uploadsSrc)) {
                $this->writeStatus('running', 'restore-media', null, ['id' => $id]);
                $media = $this->paths->media();
                $this->archiver->removeTree($media);
                $this->archiver->copyTree($uploadsSrc, $media);
            }

            $this->writeStatus('done', 'restored', null, $context);

            return ['id' => $id, 'safetyBackup' => $context['safety']];
        } catch (Throwable $e) {
            $this->writeStatus('failed', 'restore-error', $e->getMessage(), $context);

            throw $e;
        }
    }

    public function delete(string $id): void
    {
        $id = $this->assertBackupId($id);
        $this->archiver->removeTree($this->backupsDir() . '/' . $id);
        @unlink($this->backupsDir() . '/' . $id . '.zip');
    }

    public function zipPath(string $id): string
    {
        return $this->ensureZip($this->assertBackupId($id));
    }

    private function ensureZip(string $id): string
    {
        $dir = $this->backupsDir() . '/' . $id;
        $zip = $dir . '.zip';
        if (is_file($zip)) {
            return $zip;
        }

        $lock = $this->acquireCreateLock();
        try {
            if (!is_file($zip)) {
                if ($this->readyManifest($dir) === null) {
                    throw new RuntimeException('Backup not found: ' . $id);
                }
                $this->archiver->zipDirectory($dir, $zip);
            }

            return $zip;
        } finally {
            fclose($lock);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $file = $this->statusFile();
        if (!is_file($file)) {
            return ['state' => 'idle'];
        }
        $json = json_decode((string) file_get_contents($file), true);

        return \is_array($json) ? $json : ['state' => 'idle'];
    }

    /**
     * Create backup asynchronously via shutdown (for HTTP).
     *
     * @param list<string> $pushTo
     * @return array{state: string, pushTo: list<string>}
     */
    public function enqueueCreate(array $pushTo = []): array
    {
        $lock = $this->acquireCreateLock();
        try {
            $this->writeCreateStatus('queued', 'starting', null, ['pushTo' => $pushTo]);
            register_shutdown_function(function () use ($pushTo, $lock): void {
                try {
                    $this->createLocked($pushTo);
                } catch (Throwable) {
                    // createLocked reports failures through the status file.
                } finally {
                    fclose($lock);
                }
            });
        } catch (Throwable $e) {
            fclose($lock);

            throw $e;
        }

        return ['state' => 'queued', 'pushTo' => $pushTo];
    }

    private function createSafetySnapshot(): string
    {
        $id = 'data-pre-restore-' . gmdate('Ymd\THis');
        $dir = $this->backupsDir() . '/' . $id;
        if (!mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create safety backup');
        }
        $tables = $this->dumper->dumpToFile($dir . '/database.sql');
        $mediaBytes = $this->archiver->copyTree($this->paths->media(), $dir . '/uploads');
        $this->writeManifest($dir, [
            'id' => $id,
            'createdAt' => gmdate('c'),
            'appVersion' => Version::current(),
            'phpVersion' => PHP_VERSION,
            'tables' => $tables,
            'mediaBytes' => $mediaBytes,
            'destinations' => [],
            'kind' => 'pre-restore',
        ]);

        return $id;
    }

    private function enforceRetention(string $currentId): void
    {
        $keep = $this->remoteSettings->raw()['retention'];
        $all = [$currentId];
        foreach ($this->list() as $item) {
            $id = (string) ($item['id'] ?? '');
            $dir = $this->backupsDir() . '/' . $id;
            if ($id !== $currentId && $this->readyManifest($dir) !== null) {
                $all[] = $id;
            }
        }
        if (\count($all) <= $keep) {
            return;
        }
        foreach (\array_slice($all, $keep) as $old) {
            $this->delete($old);
        }
    }

    private function assertWritable(): void
    {
        $dir = $this->backupsDir();
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new RuntimeException('Cannot create backups directory');
        }
        if (!is_writable($dir)) {
            throw new RuntimeException('Backups directory is not writable');
        }
    }

    private function assertBackupId(string $id): string
    {
        $id = trim($id);
        if (preg_match('/^data-(pre-restore-)?\d{8}T\d{6}$/', $id) !== 1) {
            throw new RuntimeException('Invalid backup id');
        }

        return $id;
    }

    /**
     * The first manifest is published only after the SQL dump and media copy finish.
     *
     * @return array<string, mixed>|null
     */
    private function readyManifest(string $dir, ?string $expectedId = null): ?array
    {
        if (is_link($dir) || !is_file($dir . '/database.sql')) {
            return null;
        }
        $manifest = $this->readManifest($dir);

        return ($manifest['id'] ?? null) === ($expectedId ?? basename($dir)) ? $manifest : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(string $dir): array
    {
        $file = $dir . '/manifest.json';
        if (!is_file($file)) {
            return [];
        }
        $json = json_decode((string) file_get_contents($file), true);

        return \is_array($json) ? $json : [];
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function writeManifest(string $dir, array $manifest): void
    {
        $json = json_encode(
            $manifest,
            JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR,
        );
        $target = $dir . '/manifest.json';
        $replacing = is_file($target);
        $permissions = @fileperms($replacing ? $target : $dir . '/database.sql');
        if ($permissions === false) {
            throw new RuntimeException('Cannot write backup manifest');
        }
        // A new manifest must be no more accessible than its dump. Replacements
        // retain the existing mode even if CLI and HTTP have different umasks.
        $mode = $permissions & ($replacing ? self::FILE_MODE_BITS : self::FILE_READ_WRITE_BITS & ~umask());
        $temporary = @tempnam($dir, '.manifest-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot write backup manifest');
        }
        try {
            // tempnam may fall back to the system temp directory. Only a sibling
            // file guarantees that rename replaces the manifest atomically.
            if (
                \dirname($temporary) !== realpath($dir)
                || @file_put_contents($temporary, $json) !== \strlen($json)
                || !@chmod($temporary, $mode)
                || !@rename($temporary, $target)
            ) {
                throw new RuntimeException('Cannot write backup manifest');
            }
        } catch (Throwable $e) {
            @unlink($temporary);

            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $extra
     */
    private function writeCreateStatus(string $state, string $step, ?string $error, array $extra): void
    {
        if (!$this->writeStatus($state, $step, $error, $extra)) {
            throw new RuntimeException('Cannot write backup status');
        }
    }

    /** @param array<string, mixed> $extra */
    private function writeStatus(string $state, ?string $step, ?string $error, array $extra = []): bool
    {
        $payload = array_merge([
            'state' => $state,
            'step' => $step,
            'error' => $error,
            'updatedAt' => gmdate('c'),
        ], $extra);
        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json !== false && @file_put_contents($this->statusFile(), $json) === \strlen($json);
    }

    private function statusFile(): string
    {
        return $this->paths->storage() . '/backup-status.json';
    }

    private function dirSize(string $dir): int
    {
        $size = 0;
        if (!is_dir($dir)) {
            return 0;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
        );
        foreach ($it as $file) {
            if ($file->isFile()) {
                $size += (int) $file->getSize();
            }
        }

        return $size;
    }
}
