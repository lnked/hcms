<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Audit\AuditLogger;
use Cms\Core\Settings;
use Cms\Database\Connection;
use Cms\FeatureFlags\FeatureFlagRepository;
use Cms\FeatureFlags\FeatureFlagService;
use Cms\Http\Controllers\FeatureFlagsController;
use Cms\Http\Controllers\KeyValuesController;
use Cms\Http\Controllers\TranslatesController;
use Cms\Http\FeatureTranslatesRoutes;
use Cms\Http\KeyValuesRoutes;
use Cms\Http\Request;
use Cms\Http\Response;
use Cms\Http\Router;
use Cms\KeyValues\KeyValueRepository;
use Cms\KeyValues\KeyValueService;
use Cms\Translates\LocaleRepository;
use Cms\Translates\TranslationRepository;
use Cms\Translates\TranslationService;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PublicDictionaryTest extends TestCase
{
    private PDO $pdo;
    private Router $router;
    private TranslationService $translations;
    private int $rows = 0;

    protected function setUp(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [DictionaryStatement::class, [&$this->rows]]);
        $this->pdo->exec(<<<'SQL'
            CREATE TABLE cms_settings (key TEXT, value_json TEXT);
            CREATE TABLE cms_locales (code TEXT, enabled INTEGER, is_default INTEGER, sort_order INTEGER);
            INSERT INTO cms_locales VALUES ('en',1,1,1), ('ru',1,0,2);
            CREATE TABLE cms_key_values (entry_key TEXT COLLATE NOCASE UNIQUE, value_json TEXT, updated_at TEXT);
            INSERT INTO cms_key_values VALUES ('a','1','2025-01-01'), ('b','2','2025-01-02');
            CREATE TABLE cms_feature_flags (flag_key TEXT COLLATE NOCASE UNIQUE, value_json TEXT, updated_at TEXT,
                enabled INTEGER DEFAULT 1, type TEXT DEFAULT 'integer', ab_test INTEGER DEFAULT 0, rollout_percent INTEGER);
            INSERT INTO cms_feature_flags (flag_key,value_json,updated_at) SELECT * FROM cms_key_values;
            INSERT INTO cms_feature_flags (flag_key,enabled) VALUES ('hidden',0);
            CREATE TABLE cms_translations (id INTEGER PRIMARY KEY, translation_key TEXT COLLATE NOCASE UNIQUE,
                values_json TEXT, updated_at TEXT, description TEXT);
            INSERT INTO cms_translations (translation_key,values_json,updated_at)
                VALUES ('a','{"en":"1","ru":"один"}','2025-01-01'), ('b','{"en":"2"}','2025-01-02');
            SQL);
        $db = new Connection($this->pdo);
        $settings = new Settings($db);
        $audit = new AuditLogger($db);
        $this->router = new Router();
        $kv = new KeyValueService(new KeyValueRepository($db), $settings);
        $flags = new FeatureFlagService(new FeatureFlagRepository($db), $settings);
        $this->translations = new TranslationService(new LocaleRepository($db), new TranslationRepository($db), $settings);
        KeyValuesRoutes::registerPublic($this->router, new KeyValuesController($kv, $audit), '/api/config');
        FeatureTranslatesRoutes::registerPublic(
            $this->router,
            new FeatureFlagsController($flags, $audit),
            new TranslatesController($this->translations, $audit),
            '/api/flags',
            '/api/i18n',
        );
    }

    private function get(string $path, ?string $etag = null): Response
    {
        [$path, $query] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($query, $params);
        $headers = $etag === null ? [] : ['if-none-match' => $etag];
        $request = new Request('GET', '/api/' . $path, $params, $headers, null, '', '', '');
        $match = $this->router->match($request);
        self::assertNotNull($match);
        $this->rows = 0;

        return ($match['route']->handler)($request, $match['params'], null);
    }

    public static function dictionaries(): iterable
    {
        yield 'kv' => ['kv', 'config', 'cms_key_values', 'entry_key', 'key_values.api', '{"a":1,"b":2}', '{"b":2}'];
        yield 'flags' => ['features', 'flags', 'cms_feature_flags', 'flag_key', 'features.api', '{"data":{"a":1,"b":2}}', '{"data":{"b":2}}'];
        yield 'translations' => ['translates', 'i18n', 'cms_translations', 'translation_key', 'translates.api', '{"data":{"a":"1","b":"2"}}', '{"data":{"b":"2"}}'];
    }

    #[DataProvider('dictionaries')]
    public function testRevalidation(
        string $path,
        string $alias,
        string $table,
        string $key,
        string $setting,
        string $both,
        string $one,
    ): void {
        $first = $this->get("$path?locale=en");
        self::assertSame(200, $first->status);
        self::assertSame($both, $first->body);
        self::assertSame('application/json; charset=utf-8', $first->headers['Content-Type']);
        self::assertSame('public, max-age=30', $first->headers['Cache-Control']);
        $tag = $first->headers['ETag'];
        foreach (["v1/$path", $alias, "v1/$alias"] as $mirror) {
            $same = $this->get("$mirror?locale=en", $tag);
            self::assertSame(304, $same->status);
            self::assertSame('', $same->body);
            self::assertSame($tag, $same->headers['ETag']);
            self::assertSame('public, max-age=30', $same->headers['Cache-Control']);
        }

        $this->pdo->exec("INSERT INTO cms_settings VALUES ('$setting','{\"enabled\":false}')");
        self::assertSame(404, $this->get("$path?locale=en", $tag)->status);
        $this->pdo->exec("UPDATE cms_settings SET value_json='{\"requireToken\":true}'");
        self::assertSame(401, $this->get("$path?locale=en", $tag)->status);
        $this->pdo->exec('DELETE FROM cms_settings');

        $this->pdo->exec("DELETE FROM $table WHERE $key='a'");
        $deleted = $this->get("$path?locale=en", $tag);
        self::assertSame(200, $deleted->status);
        self::assertSame($one, $deleted->body);
        self::assertNotSame($tag, $deleted->headers['ETag']);
        $set = $path === 'translates' ? 'values_json=\'{"en":"3"}\'' : "value_json='3'";
        $this->pdo->exec("UPDATE $table SET $set WHERE $key='b'");
        $changed = $this->get("$path?locale=en", $deleted->headers['ETag']);
        self::assertSame(200, $changed->status);
        self::assertSame(str_replace('2', '3', $one), $changed->body);
    }

    #[DataProvider('dictionaries')]
    public function testKeySelection(
        string $path,
        string $alias,
        string $table,
        string $key,
        string $setting,
        string $both,
        string $one,
    ): void {
        $this->pdo->exec("WITH RECURSIVE numbers(n) AS (SELECT 1 UNION ALL SELECT n+1 FROM numbers WHERE n<9998)
            INSERT INTO $table ($key) SELECT 'extra' || n FROM numbers");
        $first = $this->get("$alias?locale=en&keys=b,a,b,hidden");
        self::assertSame($both, $first->body);
        $url = "$path?locale=en&keys=b";
        $selected = $this->get($url, $first->headers['ETag']);
        self::assertSame(1, $this->rows);
        self::assertSame(200, $selected->status);
        self::assertSame($one, $selected->body);
        self::assertSame(304, $this->get($url, $selected->headers['ETag'])->status);
        self::assertSame(1, $this->rows);
        self::assertSame(200, $this->get("$path?locale=en&keys=a", $selected->headers['ETag'])->status);
        $filter = $path === 'kv' ? 'key' : 'keys';
        self::assertSame($one, $this->get("$path?locale=en&{$filter}[]=A&{$filter}[]=b")->body);
    }

    public function testLocaleValidationFallbackAndImport(): void
    {
        $this->pdo->exec("UPDATE cms_translations SET updated_at='9999-01-01'");
        $tag = $this->get('translates?locale=en')->headers['ETag'];
        self::assertSame(422, $this->get('translates', $tag)->status);
        self::assertSame(422, $this->get('translates?locale=de', $tag)->status);
        $ru = $this->get('translates?locale=ru', $tag);
        self::assertSame('{"data":{"a":"один","b":"2"}}', $ru->body);
        $this->translations->import(['b' => ['en' => 'two']]);
        $updated = $this->get('translates?locale=ru', $ru->headers['ETag']);
        self::assertSame('{"data":{"a":"один","b":"two"}}', $updated->body);
    }

    public function testRandomRolloutHasNoValidator(): void
    {
        $this->pdo->exec("UPDATE cms_feature_flags SET type='boolean', ab_test=1, rollout_percent=50 WHERE flag_key='a'");
        $tag = $this->get('features?subject=client')->headers['ETag'];
        $same = $this->get('features?sid=client', $tag);
        self::assertSame(304, $same->status);
        $random = $this->get('features', $tag);
        self::assertSame(200, $random->status);
        self::assertArrayNotHasKey('ETag', $random->headers);
        foreach ([$random, $same] as $response) {
            self::assertSame('private, no-store', $response->headers['Cache-Control']);
            self::assertSame('X-Flag-Subject', $response->headers['Vary']);
        }
        self::assertArrayHasKey('ETag', $this->get('features?keys=b')->headers);
    }
}
