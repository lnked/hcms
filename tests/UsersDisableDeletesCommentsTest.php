<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Auth\UsersRepository;
use Cms\Auth\UsersService;
use Cms\Content\EntryCommentService;
use Cms\Database\Connection;
use PDO;
use PHPUnit\Framework\TestCase;

final class UsersDisableDeletesCommentsTest extends TestCase
{
    private UsersService $users;

    private EntryCommentService $comments;

    private PDO $pdo;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->exec('CREATE TABLE cms_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            email TEXT NOT NULL,
            password_hash TEXT NOT NULL,
            status TEXT NOT NULL,
            role TEXT NOT NULL DEFAULT \'admin\',
            acl_enabled INTEGER NOT NULL DEFAULT 0,
            totp_enabled INTEGER NOT NULL DEFAULT 0,
            totp_secret TEXT NULL,
            last_login_at TEXT NULL,
            created_at TEXT NULL,
            updated_at TEXT NULL
        )');
        $this->pdo->exec('CREATE TABLE cms_entry_comments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            resource_id INTEGER NOT NULL,
            entry_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            body TEXT NOT NULL,
            created_at TEXT NOT NULL
        )');

        $db = new Connection($this->pdo);
        $this->comments = new EntryCommentService($db);
        $this->users = new UsersService(new UsersRepository($db), null, null, null, $this->comments);

        $this->pdo->exec(
            "INSERT INTO cms_users (id, name, email, password_hash, status, role, created_at, updated_at)
             VALUES (1, 'Alice', 'alice@example.com', 'hash', 'active', 'editor', '2020-01-01', '2020-01-01')",
        );
        $this->pdo->exec(
            "INSERT INTO cms_users (id, name, email, password_hash, status, role, created_at, updated_at)
             VALUES (2, 'Bob', 'bob@example.com', 'hash', 'active', 'editor', '2020-01-01', '2020-01-01')",
        );
        $this->comments->create(1, 10, 1, 'from alice');
        $this->comments->create(1, 10, 2, 'from bob');
    }

    public function testDisableWithoutFlagKeepsComments(): void
    {
        $updated = $this->users->update(1, ['status' => 'disabled']);
        self::assertSame('disabled', $updated['status']);
        self::assertCount(2, $this->comments->list(1, 10));
    }

    public function testDisableWithDeleteCommentsRemovesOnlyThatUser(): void
    {
        $updated = $this->users->update(1, [
            'status' => 'disabled',
            'deleteComments' => true,
        ]);
        self::assertSame('disabled', $updated['status']);

        $remaining = $this->comments->list(1, 10);
        self::assertCount(1, $remaining);
        self::assertSame(2, $remaining[0]['userId']);
        self::assertSame('from bob', $remaining[0]['body']);
    }

    public function testDeleteCommentsIgnoredWhenAlreadyDisabled(): void
    {
        $this->users->update(1, ['status' => 'disabled']);
        $this->users->update(1, [
            'status' => 'disabled',
            'deleteComments' => true,
        ]);
        self::assertCount(2, $this->comments->list(1, 10));
    }

    public function testDeleteByUserIdDirectly(): void
    {
        $deleted = $this->comments->deleteByUserId(1);
        self::assertSame(1, $deleted);
        self::assertCount(1, $this->comments->list(1, 10));
        self::assertSame(0, $this->comments->deleteByUserId(0));
    }
}
