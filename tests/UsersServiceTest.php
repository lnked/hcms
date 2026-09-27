<?php

declare(strict_types=1);

namespace Cms\Tests;

use Cms\Auth\UsersService;
use Cms\Core\Exception\ValidationFailedException;
use PHPUnit\Framework\TestCase;

final class UsersServiceTest extends TestCase
{
    public function testValidateCreateRequiresEmailAndPassword(): void
    {
        $ok = UsersService::validateCreate([
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => 'password1',
        ]);
        $this->assertSame('ada@example.com', $ok['email']);
        $this->assertSame('active', $ok['status']);

        $this->expectException(ValidationFailedException::class);
        UsersService::validateCreate([
            'name' => 'Ada',
            'email' => 'not-an-email',
            'password' => 'password1',
        ]);
    }

    public function testValidateUpdateStatusAndSelfFields(): void
    {
        $partial = UsersService::validateUpdate(['status' => 'disabled']);
        $this->assertSame(['status' => 'disabled'], $partial);

        $withComments = UsersService::validateUpdate([
            'status' => 'disabled',
            'deleteComments' => true,
        ]);
        $this->assertSame(['status' => 'disabled', 'deleteComments' => true], $withComments);

        $this->expectException(ValidationFailedException::class);
        UsersService::validateUpdate(['status' => 'banned']);
    }

    public function testValidateUpdateIgnoresFalsyDeleteComments(): void
    {
        $partial = UsersService::validateUpdate([
            'status' => 'disabled',
            'deleteComments' => false,
        ]);
        $this->assertSame(['status' => 'disabled'], $partial);
    }

    public function testValidateCreateRejectsShortPassword(): void
    {
        $this->expectException(ValidationFailedException::class);
        UsersService::validateCreate([
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => 'short',
        ]);
    }

    public function testValidateCreateRejectsUnknownRole(): void
    {
        $this->expectException(ValidationFailedException::class);
        UsersService::validateCreate([
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => 'password1',
            'role' => 'hacker',
        ]);
    }

    public function testValidateUpdateRejectsUnknownRole(): void
    {
        $this->expectException(ValidationFailedException::class);
        UsersService::validateUpdate(['role' => 'superuser']);
    }
}
