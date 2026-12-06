<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use Override;
use Ray\Di\Di\Named;
use Ray\Di\ProviderInterface;

/**
 * Merges runtime credentials resolved by EnvProvider into PDO cache options
 *
 * @implements ProviderInterface<array<string, mixed>>
 * @internal
 */
final readonly class PdoOptionsProvider implements ProviderInterface
{
    /** @param array<string, mixed> $options */
    public function __construct(
        #[Named('pdoRawOptions')]
        private array $options,
        #[Named('pdoUsername')]
        private string|null $username = null,
        #[Named('pdoPassword')]
        private string|null $password = null,
    ) {
    }

    /** @return array<string, mixed> */
    #[Override]
    public function get(): array
    {
        $options = $this->options;
        if ($this->username !== null) {
            $options['db_username'] = $this->username;
        }

        if ($this->password !== null) {
            $options['db_password'] = $this->password;
        }

        return $options;
    }
}
