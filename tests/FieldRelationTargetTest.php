<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Audit\AuditLogger;
use Cms\Auth\AuthContext;
use Cms\Database\Connection;
use Cms\Fields\FieldRepository;
use Cms\Fields\FieldService;
use Cms\Fields\FieldTypeRegistry;
use Cms\Http\Controllers\FieldController;
use Cms\Http\Request;
use Cms\Http\Response;
use Cms\Resources\ResourceRepository;
use PDO;
use PHPUnit\Framework\TestCase;

final class FieldRelationTargetTest extends TestCase
{
    private FieldService $fields;
    private FieldController $controller;
    private AuthContext $auth;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $pdo->exec(<<<'SQL'
            CREATE TABLE cms_content_types (id INTEGER PRIMARY KEY, slug TEXT, label TEXT, is_system INTEGER);
            CREATE TABLE cms_resources (id INTEGER PRIMARY KEY, content_type_id INTEGER, slug TEXT, status TEXT, updated_at TEXT);
            CREATE TABLE cms_fields (id INTEGER PRIMARY KEY, content_type_id INTEGER, name TEXT, type TEXT,
                sort_order INTEGER, spec_json TEXT, created_at TEXT, updated_at TEXT);
            CREATE TABLE cms_audit_logs (user_id, action, entity_type, entity_id, metadata_json, ip, user_agent, created_at);
            INSERT INTO cms_content_types VALUES (1,'posts','Posts',0),(2,'authors','Authors',0),(3,'old','Old',0);
            INSERT INTO cms_resources VALUES (1,1,'posts','draft',NULL),(2,2,'authors','published',NULL),(3,3,'old','archived',NULL);
            INSERT INTO cms_fields VALUES (7,1,'title','string',0,'{}',NULL,NULL);
            SQL);
        $db = new Connection($pdo);
        $this->fields = new FieldService($db, new FieldRepository($db), new ResourceRepository($db), new FieldTypeRegistry());
        $this->controller = new FieldController($this->fields, new AuditLogger($db));
        $this->auth = new AuthContext(['type' => 'admin'], ['id' => 1]);
    }

    public function testManualReplaceRejectsUnavailableTargetsBeforeDeletingFields(): void
    {
        $before = $this->fields->listForResource(1);
        $response = $this->controller->replace($this->request('PUT', [
            'fields' => [
                $this->relation('author', 'authors'),
                $this->relation('typo', 'authorz'),
                $this->relation('parent', 'posts'),
                $this->relation('legacy', 'old'),
            ],
            'import' => true,
        ]), $this->auth, 1);

        $this->assertInvalid($response, 'fields.1.config.relatedSlug', 'typo');
        $this->assertInvalid($response, 'fields.2.config.relatedSlug', 'parent');
        $this->assertInvalid($response, 'fields.3.config.relatedSlug', 'legacy');
        self::assertSame($before, $this->fields->listForResource(1));
    }

    public function testSingleWritesCannotBypassTargetValidation(): void
    {
        $before = $this->fields->listForResource(1);
        $create = $this->controller->create($this->request('POST', $this->relation('author', 'authorz')), $this->auth, 1);
        $this->assertInvalid($create, 'config.relatedSlug', 'author');
        $update = $this->controller->update($this->request('PATCH', $this->relation('parent', 'posts')), $this->auth, 7);
        $this->assertInvalid($update, 'config.relatedSlug', 'parent');
        self::assertSame($before, $this->fields->listForResource(1));
    }

    public function testPublishedTargetCanBeReused(): void
    {
        $request = $this->request('PUT', ['fields' => [
            $this->relation('author', ' authors '),
            $this->relation('editor', 'authors'),
        ]]);
        self::assertSame(200, $this->controller->replace($request, $this->auth, 1)->status);
        $fields = $this->fields->listForResource(1);
        self::assertSame(['author', 'editor'], array_column($fields, 'name'));
        self::assertSame('authors', $fields[0]['config']['relatedSlug']);
    }

    public function testImportWarnsAndPreservesUnresolvedRelations(): void
    {
        $warnings = $this->fields->importSchema(1, [
            $this->relation('author', 'authors'),
            $this->relation('category', 'categories'),
            $this->relation('parent', 'posts'),
        ]);
        self::assertCount(2, $warnings);
        self::assertStringContainsString('categories', $warnings[0]);
        self::assertStringContainsString('parent', $warnings[1]);
        self::assertCount(3, $this->fields->listForResource(1));
    }

    public function testBlockTargetsUseOriginalPathsAndShareTheImportPolicy(): void
    {
        $before = $this->fields->listForResource(1);
        $block = [
            'name' => 'body',
            'type' => 'blocks',
            'config' => ['components' => [
                'hero' => [$this->relation('author', 'authors'), $this->relation('editor', 'editors')],
                'card' => ['fields' => [$this->relation('parent', 'posts')]],
            ]],
        ];
        $response = $this->controller->replace($this->request('PUT', [
            'fields' => [$this->relation('owner', 'authors'), $block],
        ]), $this->auth, 1);
        $this->assertInvalid($response, 'fields.1.config.components.hero.1.config.relatedSlug', 'body.hero.editor');
        $this->assertInvalid($response, 'fields.1.config.components.card.fields.0.config.relatedSlug', 'body.card.parent');
        $create = $this->controller->create($this->request('POST', $block), $this->auth, 1);
        $this->assertInvalid($create, 'config.components.hero.1.config.relatedSlug', 'body.hero.editor');
        $update = $this->controller->update($this->request('PATCH', $block), $this->auth, 7);
        $this->assertInvalid($update, 'config.components.card.fields.0.config.relatedSlug', 'body.card.parent');
        self::assertSame($before, $this->fields->listForResource(1));

        $warnings = $this->fields->importSchema(1, [$block]);
        self::assertCount(2, $warnings);
        self::assertStringContainsString('body.hero.editor', $warnings[0]);
        self::assertStringContainsString('body.card.parent', $warnings[1]);
        self::assertSame($block['config'], $this->fields->listForResource(1)[0]['config']);
        $block['config']['components']['hero'][1]['config']['relatedSlug'] = 'authors';
        $block['config']['components']['card']['fields'][0]['config']['relatedSlug'] = 'authors';
        self::assertSame(200, $this->controller->replace($this->request('PUT', ['fields' => [$block]]), $this->auth, 1)->status);
    }

    private function assertInvalid(Response $response, string $path, string $field): void
    {
        self::assertSame(422, $response->status);
        $error = json_decode($response->body, true, flags: JSON_THROW_ON_ERROR)['error'];
        self::assertSame('VALIDATION_ERROR', $error['code']);
        self::assertStringContainsString($field, $error['fields'][$path][0]);
    }

    /** @return array<string, mixed> */
    private function relation(string $name, string $slug): array
    {
        return ['type' => 'relation', 'name' => $name, 'config' => ['relatedSlug' => $slug]];
    }

    /** @param array<string, mixed> $body */
    private function request(string $method, array $body): Request
    {
        return new Request($method, '/', [], [], $body, '', '127.0.0.1', '');
    }
}
