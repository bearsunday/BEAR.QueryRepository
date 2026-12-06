<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\CacheFailure;
use BEAR\QueryRepository\Internal\CacheIdentityFactory;
use BEAR\QueryRepository\Internal\CacheLogScope;
use BEAR\QueryRepository\Internal\ConditionalRequest;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\QueryRepository\Internal\ResourceStorage;
use BEAR\Resource\AbstractUri;
use BEAR\Resource\Uri;
use BEAR\Sunday\Provide\Transfer\ConditionalResponse;
use FakeVendor\HelloWorld\Resource\Page\Index;
use Koriym\SemanticLogger\NullSemanticLogger;
use PHPUnit\Framework\TestCase;
use Ray\Di\AbstractModule;
use Ray\Di\Injector;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

use function sleep;

/** A validator is answered 304 while the entry that holds it is stored, and not once that entry is gone (#266) */
class EtagWithoutEntryTest extends TestCase
{
    private TagAwareAdapterInterface $pool;
    private ResourceStorage $storage;

    protected function setUp(): void
    {
        $this->pool = new TagAwareAdapter(new ArrayAdapter());
        $this->storage = ResourceStorageTest::getResourceStorageInstance(roPool: $this->pool);
    }

    /** @param array<string, int> $body */
    private function ro(string $uri, array $body = ['v' => 1]): Index
    {
        $ro = new Index();
        $ro->uri = new Uri($uri);
        $ro->code = 200;
        $ro->body = $body;

        return $ro;
    }

    private function repository(ResourceStorageInterface $storage): QueryRepositoryInterface
    {
        $module = ModuleFactory::getInstance('FakeVendor\HelloWorld');
        $module->override(new class ($storage) extends AbstractModule {
            public function __construct(private readonly ResourceStorageInterface $storage)
            {
                parent::__construct();
            }

            protected function configure(): void
            {
                $this->bind(ResourceStorageInterface::class)->toInstance($this->storage);
            }
        });

        return (new Injector($module, __DIR__ . '/tmp'))->getInstance(QueryRepositoryInterface::class);
    }

    public function testTheEtagOfAnInvalidatedEntryIsNotAnswered304(): void
    {
        $ro = $this->ro('page://self/y');
        $this->assertTrue($this->repository($this->storage)->put($ro));
        $etag = (string) $ro->headers[Header::ETAG];
        $this->assertNotModified($ro->uri, $etag, true);

        $this->assertTrue($this->storage->invalidateTags([(new UriTag(new CacheIdentityFactory(new GlobalServerContext())))($ro->uri)]));

        $this->assertNull($this->storage->get($ro->uri), 'precondition: the entry did not survive the invalidation');
        $this->assertNotModified($ro->uri, $etag, false);
    }

    public function testTheEtagOfAnExpiredEntryIsNotAnswered304(): void
    {
        $ro = $this->ro('page://self/z');
        $ro->headers[Header::ETAG] = '"z-etag"';
        $this->assertTrue($this->storage->saveValue($ro, 1));
        $etag = (string) $ro->headers[Header::ETAG];
        $this->assertNotModified($ro->uri, $etag, true);

        sleep(2);

        $this->assertNull($this->storage->get($ro->uri), 'precondition: the entry has expired');
        $this->assertNotModified($ro->uri, $etag, false);
    }

    /** The cleanup before a replacing write drops the stored entry; a pool that then refuses the new one leaves none */
    public function testNoEtagIsAnswered304WhenThePoolRefusesTheEntryThatReplacesAnother(): void
    {
        $ro = $this->ro('page://self/x');
        $this->assertTrue($this->repository($this->storage)->put($ro));
        $replacedEtag = (string) $ro->headers[Header::ETAG];
        $this->assertNotModified($ro->uri, $replacedEtag, true);

        $refusing = ResourceStorageTest::getResourceStorageInstance(roPool: new FakeRefusingPool($this->pool));
        $ro2 = $this->ro('page://self/x', ['v' => 2]);
        $this->assertFalse($this->repository($refusing)->put($ro2), 'the pool refuses the new entry');
        $refusedEtag = (string) $ro2->headers[Header::ETAG];

        $this->assertNotSame($replacedEtag, $refusedEtag);
        $this->assertNull($this->storage->get($ro->uri), 'precondition: the entry is gone');
        $this->assertNotModified($ro->uri, $replacedEtag, false);
        $this->assertNotModified($ro->uri, $refusedEtag, false);
    }

    private function assertNotModified(AbstractUri $uri, string $ifNoneMatch, bool $expected): void
    {
        $httpCache = new HttpCache(new ConditionalRequest($this->storage, new CacheLogScope(new NullSemanticLogger()), new CacheFailure(new NullSemanticLogger()), new ConditionalResponse()));
        $server = [Header::HTTP_IF_NONE_MATCH => $ifNoneMatch];
        $this->assertSame($expected, $httpCache->isNotModifiedFor($uri, $server), 'isNotModifiedFor ' . $ifNoneMatch);
        $this->assertSame($expected, $httpCache->isNotModified($server), 'isNotModified ' . $ifNoneMatch);
    }
}
