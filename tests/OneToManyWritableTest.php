<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Audit\AuditLogger;
use Cms\Auth\AuthContext;
use Cms\Core\Config;
use Cms\Core\Env;
use Cms\Core\FileCache;
use Cms\Core\MetadataCache;
use Cms\Database\Connection;
use Cms\Fields\FieldRepository;
use Cms\Fields\FieldService;
use Cms\Fields\FieldTypeRegistry;
use Cms\Http\Controllers\FieldController;
use Cms\Http\Request;
use Cms\OpenApi\OpenApiGenerator;
use Cms\Resources\ResourceApiRepository;
use Cms\Resources\ResourceRepository;
use PDO;
use PHPUnit\Framework\TestCase;

final class OneToManyWritableTest extends TestCase
{
    private const PATH = '/admin/api/resources/1/fields';
    private const CHILDREN = [
        'name' => 'children',
        'type' => 'relation',
        'required' => true,
        'config' => ['cardinality' => 'oneToMany', 'relatedSlug' => 'posts', 'foreignKey' => 'parent_id'],
    ];

    private FieldController $controller;
    private AuthContext $auth;
    private FieldRepository $fields;
    private OpenApiGenerator $generator;

    protected function setUp(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE cms_content_types (id INTEGER PRIMARY KEY, slug TEXT, label TEXT, is_system INTEGER);
            CREATE TABLE cms_resources (
                id INTEGER PRIMARY KEY, content_type_id INTEGER, slug TEXT, endpoint TEXT,
                status TEXT, settings_json TEXT, updated_at TEXT
            );
            CREATE TABLE cms_fields (
                id INTEGER PRIMARY KEY, content_type_id INTEGER, name TEXT, type TEXT,
                sort_order INTEGER, spec_json TEXT, created_at TEXT, updated_at TEXT
            );
            CREATE TABLE cms_resource_apis (
                id INTEGER PRIMARY KEY, resource_id INTEGER, slug TEXT, label TEXT, enabled INTEGER,
                methods_json TEXT, fields_json TEXT, joins_json TEXT, settings_json TEXT, created_at TEXT, updated_at TEXT
            );
            CREATE TABLE cms_audit_logs (user_id, action, entity_type, entity_id, metadata_json, ip, user_agent, created_at)');
        $pdo->exec(<<<'SQL'
            INSERT INTO cms_content_types VALUES (1, 'posts', 'Posts', 0);
            INSERT INTO cms_resources VALUES (1, 1, 'posts', '/api/posts', 'published', '{}', NULL);
            INSERT INTO cms_resource_apis VALUES
                (1, 1, 'edit', 'Edit', 1, '["POST","PATCH"]', NULL, '[]', '{}', NULL, NULL);
            SQL);
        $db = new Connection($pdo);
        $resources = new ResourceRepository($db);
        $this->fields = new FieldRepository($db);
        $this->controller = new FieldController(
            new FieldService($db, $this->fields, $resources, new FieldTypeRegistry()),
            new AuditLogger($db),
        );
        $this->auth = new AuthContext(['type' => 'admin'], ['id' => 1]);
        $this->generator = new OpenApiGenerator(
            Config::fromEnv(new Env()),
            $resources,
            $this->fields,
            apis: new ResourceApiRepository($db),
        );
    }

    public function testReplaceAndReadBack(): void
    {
        $fields = [
            ['name' => 'parent_id', 'type' => 'relation', 'config' => ['relatedSlug' => 'posts']],
            self::CHILDREN,
            ['name' => 'title', 'type' => 'string', 'writable' => false],
            ['name' => 'tags', 'type' => 'relation', 'config' => ['cardinality' => 'manyToMany', 'relatedSlug' => 'posts']],
            ['name' => 'peer', 'type' => 'relation', 'config' => ['cardinality' => 'oneToOne', 'relatedSlug' => 'posts']],
        ];
        $put = new Request('PUT', self::PATH, [], [], ['fields' => $fields], '', '127.0.0.1', 'test');
        $response = $this->controller->replace($put, $this->auth, 1);
        $this->assertSame(200, $response->status, $response->body);
        $stored = $this->fields->forContentType(1);
        $this->assertFalse(json_decode($stored[1]['spec_json'], true)['writable']);
        $this->assertSame([true, false, false, true, true], $this->writableFlags());
        $this->assertInputs(['parent_id', 'tags', 'peer']);
    }

    public function testCreateAndUpdateCannotForceWrites(): void
    {
        $post = new Request('POST', self::PATH, [], [], self::CHILDREN + ['writable' => true], '', '127.0.0.1', 'test');
        $created = $this->controller->create($post, $this->auth, 1);
        $this->assertSame(201, $created->status, $created->body);
        $field = json_decode($created->body, true)['data'];
        $this->assertFalse($field['writable']);
        $patch = new Request('PATCH', '/admin/api/fields/' . $field['id'], [], [], ['writable' => true], '', '127.0.0.1', 'test');
        $updated = $this->controller->update($patch, $this->auth, $field['id']);
        $this->assertSame(200, $updated->status, $updated->body);
        $this->assertFalse(json_decode($this->fields->find($field['id'])['spec_json'], true)['writable']);
    }

    public function testCachedInputsKeepEmptyPropertiesAsObjects(): void
    {
        $this->fields->create([
            'content_type_id' => 1, 'name' => 'children', 'type' => 'relation', 'sort_order' => 0,
            'spec' => ['config' => self::CHILDREN['config'], 'required' => true],
        ]);
        $fresh = $this->generator->generate();
        $directory = sys_get_temp_dir() . '/hcms-openapi-' . bin2hex(random_bytes(8));
        $metadata = new MetadataCache(new FileCache($directory));
        try {
            $metadata->setOpenApi($fresh);
            $cached = (new OpenApiGenerator(Config::fromEnv(new Env()), metadata: $metadata))->generate();
            foreach (['PostsInput', 'PostsEditInput'] as $name) {
                $schema = $fresh['components']['schemas'][$name];
                $this->assertSame('{}', json_encode($schema['properties']));
                $this->assertSame(json_encode($schema), json_encode($cached['components']['schemas'][$name]));
            }
        } finally {
            $metadata->invalidate();
            rmdir($directory);
        }
    }

    public function testLegacySpecsAreReadOnlyWithoutResaving(): void
    {
        $spec = ['config' => self::CHILDREN['config'], 'required' => true];
        foreach (['children' => $spec, 'replies' => $spec + ['writable' => true]] as $name => $legacy) {
            $this->fields->create([
                'content_type_id' => 1, 'name' => $name, 'type' => 'relation', 'sort_order' => 0, 'spec' => $legacy,
            ]);
        }
        $this->fields->create([
            'content_type_id' => 1, 'name' => 'title', 'type' => 'string', 'sort_order' => 1, 'spec' => [],
        ]);
        $this->assertInputs(['title']);
        $this->assertSame([false, false, true], $this->writableFlags());
    }

    /** @return list<bool> */
    private function writableFlags(): array
    {
        $get = new Request('GET', self::PATH, [], [], null, '', '127.0.0.1', 'test');
        $response = $this->controller->index($get, $this->auth, 1);
        $this->assertSame(200, $response->status, $response->body);

        return array_column(json_decode($response->body, true)['data'], 'writable');
    }

    /** @param list<string> $expected */
    private function assertInputs(array $expected): void
    {
        $schemas = $this->generator->generate()['components']['schemas'];
        $this->assertArrayHasKey('children', $schemas['Posts']['properties']);
        foreach (['PostsInput', 'PostsEditInput'] as $name) {
            $this->assertSame($expected, array_keys($schemas[$name]['properties']));
            $this->assertArrayNotHasKey('required', $schemas[$name]);
        }
    }
}
