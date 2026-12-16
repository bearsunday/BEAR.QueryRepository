<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\TemplateLacksRequiredParameter;
use BEAR\RepositoryModule\Annotation\Purge;
use BEAR\RepositoryModule\Annotation\Refresh;
use Ray\Aop\MethodInvocation;

/**
 * Checks that each #[Purge]/#[Refresh] template on a write method carries the required onGet() parameters of its destination
 *
 * @internal
 */
final class RefreshTemplateValidator
{
    /** @var array<string, true> */
    private array $validated = [];

    public function __construct(
        private readonly RequiredParameterCheck $requiredParameterCheck,
    ) {
    }

    /**
     * @param MethodInvocation<object> $invocation
     *
     * @throws TemplateLacksRequiredParameter
     */
    public function __invoke(MethodInvocation $invocation): void
    {
        $method = $invocation->getMethod();
        $methodName = $method->getDeclaringClass()->getName() . '::' . $method->getName();
        if (isset($this->validated[$methodName])) {
            return;
        }

        foreach ($method->getAnnotations() as $annotation) {
            if ($annotation instanceof Purge || $annotation instanceof Refresh) {
                ($this->requiredParameterCheck)($methodName, $annotation);
            }
        }

        $this->validated[$methodName] = true;
    }
}
