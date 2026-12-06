<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\CommandQuery;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\ResourceObject;
use BEAR\Resource\Uri;
use PHPUnit\Framework\TestCase;
use Ray\Di\Injector;
use Ray\Di\InjectorInterface;
use stdClass;

use function array_map;

final class CommandQueryTest extends TestCase
{
    private InjectorInterface $injector;

    protected function setUp(): void
    {
        $this->injector = new Injector(ModuleFactory::getInstance('FakeVendor\HelloWorld'), __DIR__ . '/tmp');
    }

    public function testBaseQueryUsesParameterOrderAndDropsDefaultedAndExtraKeys(): void
    {
        $ro = $this->resource();
        $query = ['extra' => 'x', 'page' => 2, 'token' => 't', 'userId' => 'camel', 'user_id' => 'snake'];

        $this->assertSame(['userId' => 'camel', 'token' => 't'], $this->baseQuery($ro, $query));
        $this->assertSame(['extra' => 'x', 'page' => 2, 'token' => 't', 'userId' => 'camel', 'user_id' => 'snake'], $query);
    }

    public function testBaseQueryOmitsMissingAndNullValuesWithoutSnakeFallback(): void
    {
        $ro = $this->resource();

        $this->assertSame([], $this->baseQuery($ro, []));
        $this->assertSame([], $this->baseQuery($ro, ['user_id' => 'snake', 'token' => null]));
        $this->assertSame([], $this->baseQuery($ro, ['userId' => null, 'user_id' => 'snake']));
    }

    public function testBaseQueryPreservesValuesWithoutConvertingThem(): void
    {
        $ro = $this->resource();
        $object = new stdClass();
        $query = ['userId' => ['nested' => [1, null]], 'token' => $object];

        $this->assertSame($query, $this->baseQuery($ro, $query));
        $this->assertSame(['userId' => 0, 'token' => false], $this->baseQuery($ro, ['userId' => 0, 'token' => false]));
        $this->assertSame(['userId' => '', 'token' => []], $this->baseQuery($ro, ['userId' => '', 'token' => []]));
    }

    public function testBaseQueryKeepsSuppliedVariadicParameter(): void
    {
        $ro = new class extends ResourceObject {
            public function onGet(mixed ...$items): static
            {
                unset($items);

                return $this;
            }
        };

        $this->assertSame(['items' => [1, 2]], $this->baseQuery($ro, ['items' => [1, 2], 'extra' => 3]));
        $this->assertSame([], $this->baseQuery($ro, []));
    }

    public function testBaseQueryWithoutParametersIsEmpty(): void
    {
        $ro = new class extends ResourceObject {
            public function onGet(): static
            {
                return $this;
            }
        };

        $this->assertSame([], $this->baseQuery($ro, ['extra' => 'x']));
    }

    public function testOwnUrisAddTheSnakeCaseSpellingOfTheSameValues(): void
    {
        $ro = $this->resource();
        $ro->uri = new Uri('app://self/user?userId=sent');
        $uris = $this->injector->getInstance(CommandQuery::class)->ownUris($ro, ['userId' => 'u1', 'token' => 't', 'page' => 2]);

        $this->assertSame(['app://self/user?userId=u1&token=t', 'app://self/user?user_id=u1&token=t'], array_map(static fn (AbstractUri $uri): string => (string) $uri, $uris));
        $this->assertSame(['userId' => 'sent'], $ro->uri->query);
    }

    public function testOwnUrisIsOneUriWhenNoNameChangesInSnakeCase(): void
    {
        $ro = $this->resource();
        $ro->uri = new Uri('app://self/user');
        $uris = $this->injector->getInstance(CommandQuery::class)->ownUris($ro, ['token' => 't']);

        $this->assertSame(['app://self/user?token=t'], array_map(static fn (AbstractUri $uri): string => (string) $uri, $uris));
    }

    /**
     * @param array<string, mixed> $getQuery
     *
     * @return array<string, mixed>
     */
    private function baseQuery(ResourceObject $ro, array $getQuery): array
    {
        $ro->uri = new Uri('app://self/user');

        return $this->injector->getInstance(CommandQuery::class)->ownUris($ro, $getQuery)[0]->query;
    }

    private function resource(): ResourceObject
    {
        return new class extends ResourceObject {
            public function onGet(mixed $userId, mixed $token, int $page = 1): static
            {
                unset($userId, $token, $page);

                return $this;
            }
        };
    }
}
