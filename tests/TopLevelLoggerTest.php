<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Log\Context\CacheHitContext;
use BEAR\QueryRepository\Log\Context\CacheMissContext;
use BEAR\QueryRepository\Log\Context\GetContext;
use BEAR\QueryRepository\Log\TopLevelLogger;
use PHPUnit\Framework\TestCase;

class TopLevelLoggerTest extends TestCase
{
    use SemanticLogTreeTrait;

    public function testItIsTopLevelOnlyWhileNoScopeIsOpen(): void
    {
        $logger = new TopLevelLogger();
        $this->assertTrue($logger->isTopLevel());

        $outer = $logger->open(new GetContext('page://self/a'));
        $inner = $logger->open(new GetContext('page://self/b'));
        $logger->event(new CacheHitContext('view'));
        $logger->close(new CacheHitContext('view'), $inner);
        $this->assertFalse($logger->isTopLevel(), 'the outer scope is still open');

        $logger->close(new CacheHitContext('view'), $outer);
        $this->assertTrue($logger->isTopLevel());
        $this->assertSame(2, self::maxOpenDepth($logger->flush()->toArray()));
    }

    public function testACloseWithoutAnOpenKeepsItTopLevel(): void
    {
        $logger = new TopLevelLogger();

        $logger->close(new CacheMissContext('resource'), 'no-such-open-id');
        $logger->open(new GetContext('page://self/a'));

        $this->assertFalse($logger->isTopLevel(), 'the depth did not go below zero');
    }

    public function testFlushStartsANewSessionAtTheTopLevel(): void
    {
        $logger = new TopLevelLogger();
        $logger->open(new GetContext('page://self/unclosed'));

        $unclosed = $logger->flush()->toArray();

        $this->assertStringContainsString('unclosed_at_flush', (string) self::eventContextJsonOf($unclosed, 'semantic_logger_error'));
        $this->assertTrue($logger->isTopLevel());
        $logger->close(new CacheHitContext('view'), $logger->open(new GetContext('page://self/next')));
        $this->assertCount(1, $logger->flush()->toArray()['log'], 'the unclosed scope did not reach the next session');
    }
}
