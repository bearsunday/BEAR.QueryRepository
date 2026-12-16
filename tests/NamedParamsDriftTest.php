<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BackedEnum;
use BEAR\QueryRepository\Internal\NamedParam\NamedParams;
use BEAR\Resource\NamedParamMetasInterface;
use BEAR\Resource\ParamInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ray\Di\Injector;
use Ray\Di\InjectorInterface;
use ReflectionClass;

use function array_map;
use function get_object_vars;
use function in_array;
use function is_object;

/** NamedParams reads a query as BEAR.Resource's NamedParamMetas does */
final class NamedParamsDriftTest extends TestCase
{
    /** The kinds BEAR.Resource reads from the query alone */
    private const array QUERY_KINDS = ['InputParam', 'ClassParam', 'OptionalParam', 'RequiredParam'];

    private InjectorInterface $injector;

    /** @var array<string, ParamInterface> */
    private array $metas;

    protected function setUp(): void
    {
        $this->injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
        $this->metas = $this->injector->getInstance(NamedParamMetasInterface::class)([new FakeEveryParam(), 'onGet']);
    }

    public function testEachParameterIsClassifiedInTheOrderOfBearResource(): void
    {
        $kinds = array_map(static fn (ParamInterface $param): string => (new ReflectionClass($param))->getShortName(), $this->metas);

        $this->assertSame($kinds, NamedParams::onGet(new FakeEveryParam())->kinds);
    }

    /** @return array<string, array{array<string, string>}> */
    public static function queryProvider(): array
    {
        return [
            'snake_case keys, the defaulted parameter absent' => [['user_id' => '1', 'color' => 'red', 'id' => '2', 'name' => 'kuma']],
            'parameter names, the defaulted parameter given' => [['userId' => '1', 'color' => 'red', 'id' => '2', 'name' => 'kuma', 'perPage' => '20']],
        ];
    }

    /** @param array<string, string> $query */
    #[DataProvider('queryProvider')]
    public function testTheArgumentsAreReadAsBearResourceReadsThem(array $query): void
    {
        $arguments = [];
        foreach ($this->metas as $name => $param) {
            if (! in_array((new ReflectionClass($param))->getShortName(), self::QUERY_KINDS, true)) {
                continue;
            }

            $argument = $param($name, $query, $this->injector);
            $arguments += match (true) {
                $argument instanceof BackedEnum => [$name => $argument->value],
                is_object($argument) => get_object_vars($argument),
                default => [$name => $argument],
            };
        }

        $this->assertSame($arguments, NamedParams::onGet(new FakeEveryParam())->arguments($query));
    }
}
