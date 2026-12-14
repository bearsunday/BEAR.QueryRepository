<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\ExpiringTags;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

use function array_keys;
use function iterator_to_array;

final class ExpiringTagsTest extends TestCase
{
    private const int ALREADY_EXPIRED = -1;

    public function testSaveGivesTheItemTheLifetime(): void
    {
        $pool = new ArrayAdapter();
        $tags = new ExpiringTags($pool, self::ALREADY_EXPIRED);

        $this->assertTrue($tags->save($tags->getItem('tag')->set('version')));

        $this->assertFalse($pool->hasItem('tag'), 'an item saved with a lifetime in the past is not kept');
    }

    public function testSaveDeferredGivesTheItemTheLifetime(): void
    {
        $pool = new ArrayAdapter();
        $tags = new ExpiringTags($pool, self::ALREADY_EXPIRED);

        $this->assertTrue($tags->saveDeferred($tags->getItem('tag')->set('version')));
        $this->assertTrue($tags->commit());

        $this->assertFalse($pool->hasItem('tag'));
    }

    public function testEveryOtherCallReachesThePool(): void
    {
        $pool = new ArrayAdapter();
        $tags = new ExpiringTags($pool, 60);
        $tags->save($tags->getItem('a')->set('1'));
        $tags->save($tags->getItem('b')->set('2'));
        $tags->save($tags->getItem('c')->set('3'));

        $this->assertTrue($pool->hasItem('a'));
        $this->assertTrue($tags->hasItem('a'));
        $this->assertSame('1', $tags->getItem('a')->get());
        $this->assertSame(['a', 'b'], array_keys(iterator_to_array($tags->getItems(['a', 'b']))));

        $this->assertTrue($tags->deleteItem('a'));
        $this->assertFalse($pool->hasItem('a'));
        $this->assertTrue($tags->deleteItems(['b']));
        $this->assertFalse($pool->hasItem('b'));
        $this->assertTrue($tags->clear());
        $this->assertFalse($pool->hasItem('c'));
    }
}
