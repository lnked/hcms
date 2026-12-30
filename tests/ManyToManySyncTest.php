<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Api\ManyToManySync;
use Cms\Database\Connection;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;

final class ManyToManySyncTest extends TestCase
{
    public function testBatchReplacementAndClearing(): void
    {
        $pdo = new class ('sqlite::memory:') extends PDO {
            public int $writes = 0;

            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (preg_match('/^(DELETE|INSERT)/i', $query)) {
                    ++$this->writes;
                }

                return parent::prepare($query, $options);
            }
        };
        $pdo->exec('CREATE TABLE res_posts_tags (left_id INTEGER, right_id INTEGER)');
        $pdo->exec('INSERT INTO res_posts_tags VALUES (1, 101), (2, 102)');
        $sync = new ManyToManySync(new Connection($pdo));
        $sync->sync('posts', 1, ['tags' => range(1, 100)]);
        self::assertSame(range(1, 100), $sync->loadIds('posts', 'tags', 1));
        self::assertSame(2, $pdo->writes);

        $sync->sync('posts', 1, []);
        self::assertSame(2, $pdo->writes);
        $sync->sync('posts', 1, ['tags' => []]);
        self::assertSame([], $sync->loadIds('posts', 'tags', 1));
        self::assertSame([102], $sync->loadIds('posts', 'tags', 2));
    }
}
