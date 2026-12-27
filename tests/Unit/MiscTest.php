<?php
declare(strict_types=1);

namespace Rookery\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Rookery\Http\HttpError;
use Rookery\Http\Request;
use Rookery\Http\Response;
use Rookery\Http\Router;
use Rookery\Migrator;
use Rookery\Security\Passwords;
use Rookery\Security\RecoveryCodes;

final class MiscTest extends TestCase
{
    public function testRouterParamsAnd405(): void
    {
        $r = new Router();
        $r->add('GET', '/api/x/{id}', fn (Request $q) => Response::json(['id' => $q->intParam('id')]));
        $res = $r->dispatch(new Request('GET', '/api/x/42', [], '', '127.0.0.1'));
        $this->assertSame('{"id":42}', $res->body);
        try {
            $r->dispatch(new Request('POST', '/api/x/42', [], '', '127.0.0.1'));
            $this->fail('expected 405');
        } catch (HttpError $e) {
            $this->assertSame(405, $e->status);
        }
    }

    public function testMigrationSplitterIgnoresComments(): void
    {
        $parts = Migrator::splitStatements("-- comment\nCREATE TABLE a (id INT);\n\n-- x\nCREATE TABLE b (id INT);\n");
        $this->assertSame(['CREATE TABLE a (id INT)', 'CREATE TABLE b (id INT)'], $parts);
    }

    public function testPasswordPolicy(): void
    {
        $this->assertTrue(Passwords::verify('correct horse battery', Passwords::hash('correct horse battery')));
        $this->assertFalse(Passwords::verify('anything', null));
        $this->expectException(HttpError::class);
        Passwords::hash('short');
    }

    public function testRepetitivePasswordRejected(): void
    {
        $this->expectException(HttpError::class);
        Passwords::hash('aaaaaaaaaaaaaaaa');
    }

    public function testRecoveryCodeNormalization(): void
    {
        $this->assertSame('ABCDE-FGHJK', RecoveryCodes::normalize(' abcde fghjk '));
        $this->assertSame('ABCDE-FGHJK', RecoveryCodes::normalize('ABCDE-FGHJK'));
    }
}
