<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\UriTemplates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UriTemplatesTest extends TestCase
{
    /** @return array<string, array{string, array<string, mixed>, list<string>}> */
    public static function unboundProvider(): array
    {
        return [
            'simple' => ['app://self/tag-page?id={tag}', [], ['tag']],
            'null' => ['app://self/tag-page?id={tag}', ['tag' => null], ['tag']],
            'reserved' => ['app://self/page?{+query}', [], ['query']],
            'empty string is a value' => ['app://self/tag-page?id={tag}', ['tag' => ''], []],
            'each variable once' => ['app://self/p?a={x}&b={x}', [], ['x']],
            'prefix' => ['app://self/p?id={tag:3}', [], ['tag']],
            'query' => ['app://self/tag-page{?id}', [], []],
            'continuation' => ['app://self/tag-page?a=1{&id}', [], []],
            'path segment' => ['app://self/todos{/id}', [], []],
            'label' => ['app://self/file{.ext}', [], []],
            'path parameter' => ['app://self/map{;x}', [], []],
            'fragment' => ['app://self/page{#part}', [], []],
        ];
    }

    /**
     * @param array<string, mixed> $values
     * @param list<string>         $expected
     */
    #[DataProvider('unboundProvider')]
    public function testUnbound(string $template, array $values, array $expected): void
    {
        $this->assertSame($expected, (new UriTemplates())->unbound($template, $values));
    }
}
