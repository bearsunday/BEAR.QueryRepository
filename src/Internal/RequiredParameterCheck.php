<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use BEAR\QueryRepository\Exception\TemplateLacksRequiredParameter;
use BEAR\QueryRepository\Internal\NamedParam\NamedParams;
use BEAR\RepositoryModule\Annotation\DependsOn;
use BEAR\RepositoryModule\Annotation\Purge;
use BEAR\RepositoryModule\Annotation\Refresh;
use BEAR\Resource\Exception\BadRequestException;
use BEAR\Resource\ResourceInterface;

use function array_fill_keys;
use function method_exists;
use function parse_str;
use function parse_url;
use function preg_match;
use function sprintf;
use function strrchr;
use function substr;
use function uri_template;

use const PHP_URL_QUERY;

/**
 * Checks that a template carries the required onGet() parameters of the resource it names
 *
 * @internal
 */
final readonly class RequiredParameterCheck
{
    /** An exploded query or a reserved expansion, whose keys come with each request */
    private const string KEYS_PER_REQUEST = '/\{(?:[?&][^}]*\*|\+)/';
    private const string ANY_VALUE = '0';

    public function __construct(
        private ResourceInterface $resource,
        private UriTemplates $uriTemplates,
    ) {
    }

    /**
     * @param string $method the method the declaration is on
     *
     * @throws TemplateLacksRequiredParameter
     */
    public function __invoke(string $method, Purge|Refresh|DependsOn $declaration): void
    {
        $template = $declaration->uri;
        if (preg_match(self::KEYS_PER_REQUEST, $template) === 1) {
            return;
        }

        $uri = uri_template($template, array_fill_keys($this->uriTemplates->variables($template), self::ANY_VALUE));
        try {
            $destination = $this->resource->newInstance($uri);
        } catch (BadRequestException) {
            // A path variable picks the destination per request
            return;
        }

        if (! method_exists($destination, 'onGet')) {
            return;
        }

        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
        $missing = NamedParams::onGet($destination)->lacking($query);
        if ($missing === []) {
            return;
        }

        $attribute = substr((string) strrchr($declaration::class, '\\'), 1);

        throw new TemplateLacksRequiredParameter($method, sprintf("#[%s(uri: '%s')]", $attribute, $template), $missing);
    }
}
