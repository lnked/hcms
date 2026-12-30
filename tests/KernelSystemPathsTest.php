<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Audit\ApiLogRepository;
use Cms\Auth\MemoryRateLimitStore;
use Cms\Auth\RateLimiter;
use Cms\Core\Config;
use Cms\Core\Env;
use Cms\Core\Paths;
use Cms\Database\Connection;
use Cms\Http\ExceptionHandler;
use Cms\Http\Kernel;
use Cms\Http\Request;
use Cms\Http\Response;
use Cms\Http\Router;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class KernelSystemPathsTest extends TestCase
{
    public function testSystemPathsBypassExhaustedIpLimitAndApiLog(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE cms_api_logs (method, path, status, duration_ms, api_key_id, ip, created_at)');
        $router = new Router();
        $kernel = $this->kernel($router, new ApiLogRepository(new Connection($pdo)));
        $systemPaths = [
            '/admin/api/health',
            '/admin/api/settings/locale',
            '/api/docs',
            '/api/openapi.json',
            '/api/graphql',
            '/api/v1/docs',
            '/api/v1/openapi.json',
            '/api/v1/graphql',
        ];
        foreach ([...$systemPaths, '/api/posts', '/media/42'] as $path) {
            $router->add('GET', $path, static fn (): Response => new Response(200, ''), true);
        }
        $get = static fn (string $path): Response => $kernel->handle(
            new Request('GET', $path, [], [], null, '', '127.0.0.1', 'test'),
        );

        self::assertSame(200, $get('/api/posts')->status);
        self::assertSame(429, $get('/api/posts')->status);
        self::assertSame(429, $get('/media/42')->status);
        foreach ($systemPaths as $path) {
            self::assertSame(200, $get($path)->status, $path);
        }
        self::assertSame(['/api/posts'], $pdo->query('SELECT path FROM cms_api_logs')->fetchAll(PDO::FETCH_COLUMN));
    }

    private function kernel(Router $router, ApiLogRepository $logs): Kernel
    {
        // Boot normally wires both services to MySQL. Isolate dispatch with a fixed clock and SQLite.
        $paths = new Paths(\dirname(__DIR__));
        $config = Config::fromEnv(new Env());
        $class = new ReflectionClass(Kernel::class);
        $kernel = $class->newInstanceWithoutConstructor();
        $class->getMethod('__construct')->invokeArgs($kernel, [
            'paths' => $paths,
            'config' => $config,
            'router' => $router,
            'exceptions' => new ExceptionHandler($config, $paths),
            'db' => null,
            'tokens' => null,
            'installed' => true,
            'ipLimiter' => new RateLimiter(new MemoryRateLimitStore(), 60, 1, static fn (): int => 120),
            'tokenLimiter' => null,
            'apiTokenLimiter' => null,
            'loginGuard' => null,
            'audit' => null,
            'apiLogs' => $logs,
            'adminTtlHours' => 12,
        ]);

        return $kernel;
    }
}
