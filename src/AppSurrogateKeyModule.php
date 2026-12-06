<?php

declare(strict_types=1);

namespace BEAR\QueryRepository;

use BEAR\RepositoryModule\Annotation\AppSurrogateKey;
use Override;
use Ray\Di\AbstractModule;

/** Adds one key to every stored entry and the Surrogate-Key of each stored response, so invalidating it invalidates the whole application */
final class AppSurrogateKeyModule extends AbstractModule
{
    public function __construct(
        private readonly string $key,
        AbstractModule|null $module = null,
    ) {
        parent::__construct($module);
    }

    /** {@inheritDoc} */
    #[Override]
    protected function configure(): void
    {
        $this->bind()->annotatedWith(AppSurrogateKey::class)->toInstance($this->key);
    }
}
