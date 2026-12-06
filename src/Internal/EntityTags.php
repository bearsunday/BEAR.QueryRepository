<?php

declare(strict_types=1);

namespace BEAR\QueryRepository\Internal;

use function preg_match;
use function preg_match_all;
use function str_starts_with;
use function substr;
use function trim;

/**
 * The opaque-tags an `If-None-Match` value contains; none unless the whole value parses
 *
 * @internal
 */
final class EntityTags
{
    private const string ENTITY_TAG_PATTERN = '(?:W\/)?"[^"]*"|[^,"]+';

    /** @return list<string> */
    public function of(string $fieldValue): array
    {
        $pattern = '(?:' . self::ENTITY_TAG_PATTERN . ')';
        if (! preg_match('/\A[ \t]*' . $pattern . '(?:[ \t]*,[ \t]*' . $pattern . ')*[ \t]*\z/', $fieldValue)) {
            return [];
        }

        $opaqueTags = [];
        preg_match_all('/' . $pattern . '/', $fieldValue, $entityTags);
        foreach ($entityTags[0] as $entityTag) {
            $entityTag = trim($entityTag);
            if (str_starts_with($entityTag, 'W/')) {
                $entityTag = substr($entityTag, 2);
            }

            $opaqueTag = trim($entityTag, '"');
            if ($opaqueTag !== '') {
                $opaqueTags[] = $opaqueTag;
            }
        }

        return $opaqueTags;
    }
}
