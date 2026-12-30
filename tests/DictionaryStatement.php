<?php

declare(strict_types=1);

namespace Cms\Tests;

use PDO;
use PDOStatement;

final class DictionaryStatement extends PDOStatement
{
    protected function __construct(private int &$count)
    {
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $rows = parent::fetchAll($mode, ...$args);
        if (preg_match('/FROM cms_(key_values|translations|feature_flags)\b/i', $this->queryString)) {
            $this->count += \count($rows);
        }

        return $rows;
    }
}
