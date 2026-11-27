<?php
declare(strict_types=1);

namespace App\Tests\Cases;

use App\Support\Router\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private function router(string $base = ''): Router
    {
        $router = new Router($base);
        $router->get('/', static fn (array $params): string => 'root');
        $router->get('/sum/{group}', static fn (array $params): string => 'sum');
        $router->get('/day/{group}/{date}', static fn (array $params): string => 'day');
        $router->get('/day/{group}/{date}/edit', static fn (array $params): string => 'edit');
        $router->post('/day/{group}/{date}', static fn (array $params): string => 'save');

        return $router;
    }

    public function testRoot(): void
    {
        $match = $this->router()->match('GET', '/');

        self::assertNotNull($match);
        self::assertSame('root', ($match->handler)([]));
        self::assertSame([], $match->params);
    }

    public function testParameters(): void
    {
        $match = $this->router()->match('GET', '/day/viola/2026-05-14');

        self::assertNotNull($match);
        self::assertSame(['group' => 'viola', 'date' => '2026-05-14'], $match->params);
    }

    public function testStaticSegmentHasOwnRoute(): void
    {
        $match = $this->router()->match('GET', '/day/viola/2026-05-14/edit');

        self::assertNotNull($match);
        self::assertSame('edit', ($match->handler)($match->params));
    }

    public function testMethodIsRespected(): void
    {
        self::assertNotNull($this->router()->match('POST', '/day/viola/2026-05-14'));
        self::assertNull($this->router()->match('POST', '/sum/viola'));
    }

    public function testHeadIsTreatedAsGet(): void
    {
        self::assertNotNull($this->router()->match('HEAD', '/sum/viola'));
    }

    public function testBasePathIsStripped(): void
    {
        $router = $this->router('/dev');

        $match = $router->match('GET', '/dev/sum/viola');

        self::assertNotNull($match);
        self::assertSame(['group' => 'viola'], $match->params);
    }

    public function testBasePathAloneIsRoot(): void
    {
        $match = $this->router('/dev')->match('GET', '/dev');

        self::assertNotNull($match);
        self::assertSame('root', ($match->handler)($match->params));
    }

    public function testTrailingSlashIsAccepted(): void
    {
        self::assertNotNull($this->router()->match('GET', '/sum/viola/'));
    }

    public function testUnknownPathIsNotFound(): void
    {
        self::assertNull($this->router()->match('GET', '/nope'));
    }

    public function testPatternConstraint(): void
    {
        $router = new Router();
        $router->get('/day/{group}/{date:[0-9]{4}-[0-9]{2}-[0-9]{2}}', static fn (): string => 'date');

        self::assertNotNull($router->match('GET', '/day/viola/2026-05-14'));
        self::assertNull($router->match('GET', '/day/viola/14-05-2026'));
    }
}
