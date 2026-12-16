<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\ResourceDonut;
use BEAR\Resource\ResourceInterface;
use BEAR\Resource\ResourceObject;
use Override;

use function array_map;
use function preg_match_all;
use function preg_replace_callback;
use function rawurldecode;

/**
 * A page stored as its rendered view, each hole a placeholder
 *
 * @internal
 */
final readonly class DonutTemplate implements DonutCompositionInterface
{
    /** @param array<string, string> $headers */
    public function __construct(
        private string $template,
        private array $headers,
        private int $code,
    ) {
    }

    /** $ro is left untouched until every hole has been read */
    #[Override]
    public function recompose(ResourceInterface $resource, ResourceObject $ro, Dependencies $dependencies): void
    {
        $view = preg_replace_callback(ResourceDonut::URI_REGEX, static function (array $matches) use ($resource, $dependencies): string {
            $reference = rawurldecode($matches[1]);
            // toString(), not (string): the cast turns a render failure into '', which would be served
            $hole = $resource->get($reference);
            $hole->toString();
            $dependencies->hole($hole);

            return (string) $hole->view;
        }, $this->template);
        $ro->headers = $this->headers;
        $ro->view = $view;
        $ro->code = $this->code;
    }

    /** {@inheritDoc} */
    #[Override]
    public function holes(): array
    {
        preg_match_all(ResourceDonut::URI_REGEX, $this->template, $matches);

        return array_map(rawurldecode(...), $matches[1]);
    }
}
