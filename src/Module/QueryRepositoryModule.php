<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\QueryRepository\Internal\BaseUriTag;
use BEAR\QueryRepository\Internal\CacheDependency;
use BEAR\QueryRepository\Internal\CacheDependencyCollector;
use BEAR\QueryRepository\Internal\CacheFailure;
use BEAR\QueryRepository\Internal\CacheLogScope;
use BEAR\QueryRepository\Internal\CacheTags;
use BEAR\QueryRepository\Internal\CommandQuery;
use BEAR\QueryRepository\Internal\CommandScope;
use BEAR\QueryRepository\Internal\DependsOnRows;
use BEAR\QueryRepository\Internal\DependsOnTags;
use BEAR\QueryRepository\Internal\EmbeddedUris;
use BEAR\QueryRepository\Internal\EntityTags;
use BEAR\QueryRepository\Internal\GlobalServerContext;
use BEAR\QueryRepository\Internal\MatchQuery;
use BEAR\QueryRepository\Internal\ProcessRequestState;
use BEAR\QueryRepository\Internal\PurgeAllCommand;
use BEAR\QueryRepository\Internal\QueryRepository;
use BEAR\QueryRepository\Internal\RefreshAnnotatedCommand;
use BEAR\QueryRepository\Internal\ReplacedEntry;
use BEAR\QueryRepository\Internal\ResourceBodyEvaluator;
use BEAR\QueryRepository\Internal\ResourceParamSources;
use BEAR\QueryRepository\Internal\ResourceStorage;
use BEAR\QueryRepository\Internal\UnsafeMethodMatcher;
use BEAR\RepositoryModule\Annotation\CacheLog;
use BEAR\RepositoryModule\Annotation\ResourceObjectPool;
use BEAR\RepositoryModule\Annotation\TagsPool;
use BEAR\Resource\NamedParameter;
use BEAR\Resource\NamedParameterInterface;
use Koriym\SemanticLogger\NullSemanticLogger;
use Koriym\SemanticLogger\SemanticLoggerInterface;
use Override;
use Ray\Di\AbstractModule;
use Ray\Di\Scope;
use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;

/**
 *  Provides ResourceStorageInterface and derived bindings
 *
 *  The following bindings are provided:
 *
 *  TagAwareAdapterInterface-ResourceObjectPool::class (NullAdapter by default)
 *  QueryRepositoryInterface
 *  CacheDependencyInterface
 *  EtagSetterInterface
 *  NamedParameterInterface
 *  ResourceStorageInterface
 *  SemanticLoggerInterface (null by default - install Dev/ProdQueryRepositoryLogModule to record)
 *  UriTag
 *  DeclaredCacheControl
 *
 *  The following module are installed.
 *
 *  CacheableModule
 *  DonutCacheModule
 */
final class QueryRepositoryModule extends AbstractModule
{
    /**
     * {@inheritDoc}
     */
    #[Override]
    protected function configure(): void
    {
        $this->bind(AdapterInterface::class)->annotatedWith(ResourceObjectPool::class)->to(NullAdapter::class);
        $this->bind(SemanticLoggerInterface::class)->annotatedWith(CacheLog::class)->to(NullSemanticLogger::class)->in(Scope::SINGLETON);
        $this->bind(AdapterInterface::class)->annotatedWith(TagsPool::class)->toInstance(null);
        $this->bind(TagAwareAdapterInterface::class)->annotatedWith(ResourceObjectPool::class)->toConstructor(
            TagAwareAdapter::class,
            [
                'itemsPool' => ResourceObjectPool::class,
                'tagsPool' => TagsPool::class,
            ],
        );
        $this->bind(QueryRepositoryInterface::class)->to(QueryRepository::class)->in(Scope::SINGLETON);
        $this->bind(CacheDependencyInterface::class)->to(CacheDependency::class);
        $this->bind(CacheTags::class);
        $this->bind(EntityTags::class);
        $this->bind(ResourceBodyEvaluator::class);
        $this->bind(CommandScope::class);
        $this->bind(PurgeAllCommand::class);
        $this->bind(CacheFailure::class);
        $this->bind(CacheLogScope::class);
        $this->bind(ResourceParamSources::class);
        $this->bind(DependsOnRows::class);
        $this->bind(DependsOnTags::class)->in(Scope::SINGLETON);
        $this->bind(CacheDependencyCollector::class);
        $this->bind(BaseUriTag::class);
        $this->bind(EmbeddedUris::class);
        $this->bind(EtagSetterInterface::class)->to(EtagSetter::class);
        $this->bind(NamedParameterInterface::class)->to(NamedParameter::class);
        $this->bind(ResourceStorageInterface::class)->to(ResourceStorage::class)->in(Scope::SINGLETON);
        $this->bind(MatchQuery::class);
        /** @psalm-suppress DeprecatedInterface */
        $this->bind(MatchQueryInterface::class)->to(MatchQuery::class);
        $this->bind(RefreshAnnotatedCommand::class);
        $this->bind(CommandQuery::class);
        $this->bind(UnsafeMethodMatcher::class);
        $this->bind(ServerContextInterface::class)->to(GlobalServerContext::class);
        $this->bind(RequestStateInterface::class)->to(ProcessRequestState::class)->in(Scope::SINGLETON);
        $this->bind(ReplacedEntry::class);
        $this->install(new CacheableModule());
        $this->install(new DonutCacheModule());
    }
}
