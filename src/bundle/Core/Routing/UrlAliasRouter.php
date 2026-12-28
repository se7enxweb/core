<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\Core\Routing;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Values\Content\URLAlias;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Symfony\Routing\UrlAliasRouter as BaseUrlAliasRouter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class UrlAliasRouter extends BaseUrlAliasRouter
{
    /** @var ConfigResolverInterface */
    protected $configResolver;

    /** @var bool */
    private $isPathPrefixAccepted = false;

    public function setConfigResolver(ConfigResolverInterface $configResolver)
    {
        $this->configResolver = $configResolver;
    }

    /**
     * Exponential serves the content below the tree root with and without the path of the root: "/site-a/news" and
     * "/news" are the same page. Addresses with it exist in content, search engines and bookmarks.
     */
    public function setPathPrefixAccepted(bool $isPathPrefixAccepted): void
    {
        $this->isPathPrefixAccepted = $isPathPrefixAccepted;
    }

    public function matchRequest(Request $request)
    {
        // UrlAliasRouter might be disabled from configuration.
        // An example is for running the admin interface: it needs to be entirely run through the legacy kernel.
        if ($this->configResolver->getParameter('url_alias_router') === false) {
            throw new ResourceNotFoundException('Config requires bypassing UrlAliasRouter');
        }

        return parent::matchRequest($request);
    }

    /**
     * Will return the right UrlAlias in regards to configured root location.
     *
     * @param string $pathinfo
     *
     * @throws NotFoundException if the path does not exist or is not valid for the given language
     *
     * @return URLAlias
     */
    protected function getUrlAlias($pathinfo)
    {
        $pathPrefix = $this->generator->getPathPrefixByRootLocationId($this->rootLocationId);

        if (
            $this->rootLocationId === null ||
            $this->generator->isUriPrefixExcluded($pathinfo) ||
            $pathPrefix === '/' ||
            $this->hasAcceptedPathPrefix($pathinfo, $pathPrefix)
        ) {
            return parent::getUrlAlias($pathinfo);
        }

        return $this->urlAliasService->lookup($pathPrefix . $pathinfo);
    }

    protected function needsCaseRedirect(
        URLAlias $loadedUrlAlias,
        $requestedPath,
        $pathPrefix
    ) {
        if ($this->hasAcceptedPathPrefix($requestedPath, $pathPrefix)) {
            return $loadedUrlAlias->path !== rtrim($requestedPath, '/');
        }

        return parent::needsCaseRedirect($loadedUrlAlias, $requestedPath, $pathPrefix);
    }

    /**
     * True when the path starts with the whole path of the tree root, in any case: "/Site-A/news", not "/site-another".
     */
    private function hasAcceptedPathPrefix(
        string $path,
        ?string $pathPrefix
    ): bool {
        return $this->isPathPrefixAccepted
            && trim((string)$pathPrefix, '/') !== ''
            && mb_stripos(rtrim($path, '/') . '/', rtrim((string)$pathPrefix, '/') . '/') === 0;
    }
}

class_alias(UrlAliasRouter::class, 'eZ\Bundle\EzPublishCoreBundle\Routing\UrlAliasRouter');
