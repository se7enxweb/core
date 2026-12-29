<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */

namespace Ibexa\Bundle\Core\Routing;

use Ibexa\Contracts\Core\Repository\Exceptions\InvalidArgumentException;
use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\Values\Content\URLAlias;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Core\MVC\Symfony\Routing\UrlAliasRouter as BaseUrlAliasRouter;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;

class UrlAliasRouter extends BaseUrlAliasRouter
{
    protected ConfigResolverInterface $configResolver;

    private bool $isPathPrefixAccepted = false;

    public function setConfigResolver(ConfigResolverInterface $configResolver): void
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

    /**
     * @return array<string, mixed> an array of parameters
     *
     * @throws InvalidArgumentException
     */
    public function matchRequest(Request $request): array
    {
        // UrlAliasRouter might be disabled from configuration.
        // An example is for running the admin interface: it needs to be entirely run through the legacy kernel.
        if ($this->configResolver->getParameter('url_alias_router') === false) {
            throw new ResourceNotFoundException('Config requires bypassing UrlAliasRouter');
        }

        return parent::matchRequest($request);
    }

    /**
     * Will return the right UrlAlias with respect to configured root location.
     *
     * @throws NotFoundException
     * @throws InvalidArgumentException
     */
    protected function getUrlAlias(string $pathInfo): URLAlias
    {
        $pathPrefix = $this->rootLocationId !== null
            ? $this->generator->getPathPrefixByRootLocationId($this->rootLocationId)
            : '/';

        if (
            $this->rootLocationId === null ||
            $pathPrefix === '/' ||
            $this->generator->isUriPrefixExcluded($pathInfo) ||
            $this->hasAcceptedPathPrefix($pathInfo, $pathPrefix)
        ) {
            return parent::getUrlAlias($pathInfo);
        }

        return $this->urlAliasService->lookup($pathPrefix . $pathInfo);
    }

    protected function needsCaseRedirect(
        URLAlias $loadedUrlAlias,
        string $requestedPath,
        string $pathPrefix
    ): bool {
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
        string $pathPrefix
    ): bool {
        return $this->isPathPrefixAccepted
            && trim($pathPrefix, '/') !== ''
            && mb_stripos(rtrim($path, '/') . '/', rtrim($pathPrefix, '/') . '/') === 0;
    }
}
