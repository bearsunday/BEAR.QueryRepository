<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\DonutRendererInterface;
use BEAR\QueryRepository\ResourceDonut;
use BEAR\Resource\AbstractRequest;
use BEAR\Resource\Request;
use BEAR\Resource\ResourceObject;
use JsonSerializable;
use Override;
use Stringable;

use function assert;

/**
 * Runs an embedded hole while a donut template renders
 *
 * @internal
 */
final class DonutRequest implements Stringable, JsonSerializable
{
    /** Whether the renderer encoded this request as JSON, where no placeholder can stand for it */
    public bool $isEncoded = false;

    public function __construct(
        public readonly AbstractRequest $request,
        private readonly DonutRendererInterface $donutStorage,
        private readonly Dependencies $dependencies,
    ) {
    }

    /** A Request answers its memoized result so a child onGet() already read does not run again (#226) */
    public static function resultOf(AbstractRequest $request): ResourceObject
    {
        /** @psalm-suppress MixedAssignment $executed - Request::jsonSerialize() answers its memoized ResourceObject */
        $executed = $request instanceof Request ? $request->jsonSerialize() : $request();
        assert($executed instanceof ResourceObject);

        return $executed;
    }

    #[Override]
    public function __toString(): string
    {
        $reference = $this->request->toUri();
        $executed = self::resultOf($this->request);
        // Not (string): the cast turns a render failure into '', which would be stored (#237)
        $view = $executed->toString();

        $this->dependencies->hole($executed);
        $this->donutStorage->setView($reference, $view);

        return ResourceDonut::placeholder($reference);
    }

    #[Override]
    public function jsonSerialize(): null
    {
        $this->isEncoded = true;

        return null;
    }
}
