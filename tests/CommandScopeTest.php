<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\CommandScope;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\Resource\ResourceObject;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use PHPUnit\Framework\TestCase;
use Ray\Aop\ReflectiveMethodInvocation;
use Ray\Di\Injector;

final class CommandScopeTest extends TestCase
{
    use SemanticLogTreeTrait;

    public function testAStringCodeIsLoggedAsItsIntegerAndRunsNoCommand(): void
    {
        $injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
        $logger = $injector->getInstance(SemanticLoggerInterface::class, CacheLog::class);
        $logger->flush();
        $ro = new class extends ResourceObject {
            public function onPut(): static
            {
                return $this;
            }
        };
        // ResourceObject::$code has no native type, so a resource can hold the status as a string
        $ro->code = '500'; // @phpstan-ignore assign.propertyType
        $ran = false;

        /** @var ReflectiveMethodInvocation<object> $invocation */
        $invocation = new ReflectiveMethodInvocation($ro, 'onPut', []);

        $injector->getInstance(CommandScope::class)->run(
            $invocation,
            $ro,
            static function () use (&$ran): void {
                $ran = true;
            },
        );

        $this->assertFalse($ran);
        $this->assertSame('500', $ro->code);
        $close = self::closeContextJsonOf($this->flushAndValidate($logger), 'command_result');
        $this->assertNotNull($close);
        $this->assertStringContainsString('"code":500', $close);
    }
}
