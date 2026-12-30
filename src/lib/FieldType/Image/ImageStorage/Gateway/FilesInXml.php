<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\FieldType\Image\ImageStorage\Gateway;

use DOMDocument;

/**
 * Reads the paths of the files from the XML of an image field. Needs the property $redecorator.
 *
 * @internal
 */
trait FilesInXml
{
    /**
     * Extract, stored in DocBook XML, file paths.
     *
     * @return array<string, string>|null
     */
    public function extractFilesFromXml(?string $xml): ?array
    {
        if (empty($xml)) {
            // Empty image value
            return null;
        }

        $files = [];

        $dom = new DOMDocument();
        $dom->loadXml($xml);
        $root = $dom->documentElement;
        if ($root !== null && $root->hasAttribute('dirpath')) {
            $url = $root->getAttribute('url');
            if (empty($url)) {
                return null;
            }

            $files['original'] = $this->redecorator->redecorateFromTarget($url);
            foreach ($root->childNodes as $childNode) {
                /** @var \DOMElement $childNode */
                if ($childNode->nodeName !== 'alias') {
                    continue;
                }

                $files[$childNode->getAttribute('name')] = $this->redecorator->redecorateFromTarget(
                    $childNode->getAttribute('url')
                );
            }

            return $files;
        }

        return null;
    }
}
