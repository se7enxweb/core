<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\Core\Repository\ExtraLanguages;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\LanguageResolver;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Contracts\Core\Repository\Values\Content\URLAlias;
use Ibexa\Core\Repository\SiteAccessAware\Language\AbstractLanguageResolver;

/**
 * URL aliases on a website where Exponential keeps more than 62 languages, through the services of the repository.
 */
final class UrlAliasesTest extends ExtraLanguagesTestCase
{
    private const int ROOT = 2;
    private const int HELLO = 700001;
    private const int IMPORT = 700002;

    /** The languages of a page in Swiss German */
    private const array LANGUAGES = ['gsw-CH', 'eng-GB'];

    protected function setUp(): void
    {
        parent::setUp();

        $languageResolver = self::getContainer()->get(LanguageResolver::class);
        self::assertInstanceOf(AbstractLanguageResolver::class, $languageResolver);
        $languageResolver->setContextLanguage('gsw-CH');
    }

    public function testAddressesOfALocation(): void
    {
        // The data of a new installation has places, one in another, without anything below them
        do {
            $count = $this->getRepository()->getURLAliasService()->deleteCorruptedUrlAliases();
        } while ($count > 0);
        [$hello, $import] = $this->createLocations();

        $this->assertLeadsTo($hello, ['Hoi', 'Hello']);
        $this->assertLeadsTo($import, ['Hoi/Importiert', 'Hello/Import', 'Hello/Importiert', 'Hoi/Import']);
        self::assertSame('/Hoi/Importiert', $this->getPath($import, self::LANGUAGES));
        self::assertSame('/Hello/Import', $this->getPath($import, ['eng-GB']));
        self::assertSame('/Hello/Import', $this->getPath($import, ['ita-IT', 'eng-GB']));

        // Saved again, nothing changes
        $rows = $this->loadRows();
        $service = $this->getRepository()->getURLAliasService();
        $service->refreshSystemUrlAliasesForLocation($hello);
        $service->refreshSystemUrlAliasesForLocation($import);
        self::assertSame($rows, $this->loadRows());
        self::assertSame(0, $service->deleteCorruptedUrlAliases());
        self::assertSame($rows, $this->loadRows());
    }

    public function testMove(): void
    {
        [$hello, $import] = $this->createLocations();
        $service = $this->getRepository()->getLocationService();

        $service->moveSubtree($import, $service->loadLocation(self::ROOT));
        $import = $service->loadLocation($import->id);
        $this->assertLeadsTo($import, ['Importiert', 'Import']);
        $this->assertLeadsTo($import, ['Hoi/Importiert', 'Hello/Import'], true);
        self::assertSame('/Importiert', $this->getPath($import, self::LANGUAGES));

        // What is below a location goes with it
        $service->moveSubtree($hello, $import);
        $service->moveSubtree($import, $service->loadLocation(5));
        $users = $this->getPath($service->loadLocation(5), ['eng-GB']);
        self::assertSame($users . '/Importiert/Hoi', $this->getPath($service->loadLocation($hello->id), self::LANGUAGES));
        $this->assertLeadsTo($hello, [$users . '/Importiert/Hoi', $users . '/Import/Hello']);
        $this->assertLeadsTo($hello, ['Importiert/Hoi', 'Hoi'], true);
    }

    public function testSwap(): void
    {
        [$hello, $import] = $this->createLocations();
        $service = $this->getRepository()->getLocationService();
        $service->moveSubtree($import, $service->loadLocation(self::ROOT));

        $service->swapLocation($service->loadLocation($hello->id), $service->loadLocation($import->id));
        $this->assertLeadsTo($import, ['Hoi', 'Hello']);
        $this->assertLeadsTo($hello, ['Importiert', 'Import']);
        self::assertSame('/Hoi', $this->getPath($service->loadLocation($import->id), self::LANGUAGES));
        self::assertSame('/Importiert', $this->getPath($service->loadLocation($hello->id), self::LANGUAGES));
    }

    public function testCopy(): void
    {
        [$hello, $import] = $this->createLocations();
        $service = $this->getRepository()->getLocationService();

        $copy = $service->copySubtree($hello, $service->loadLocation(5));
        $users = $this->getPath($service->loadLocation(5), ['eng-GB']);
        $this->assertLeadsTo($copy, [$users . '/Hoi', $users . '/Hello']);
        $children = $service->loadLocationChildren($copy);
        self::assertCount(1, $children);
        foreach ($children as $child) {
            $this->assertLeadsTo($child, [$users . '/Hoi/Importiert', $users . '/Hello/Import']);
        }
        $this->assertLeadsTo($import, ['Hoi/Importiert', 'Hello/Import']);
    }

    public function testCustomAliases(): void
    {
        [$hello, $import] = $this->createLocations();
        $service = $this->getRepository()->getURLAliasService();

        $alias = $service->createUrlAlias($hello, '/gruezi/mitenand', 'gsw-CH', true);
        self::assertSame(['/gruezi/mitenand', ['gsw-CH']], [$alias->path, $alias->languageCodes]);
        $service->createUrlAlias($import, '/gruezi/mitenand/inhalt', 'gsw-CH');
        $service->createGlobalUrlAlias('module:/user/login', '/aamelde', 'gsw-CH');
        self::assertEquals($alias, $service->load($alias->id));
        self::assertTrue($service->lookup('/gruezi/mitenand', 'gsw-CH')->forward);
        self::assertSame($hello->id, $service->lookup('/gruezi/mitenand')->destination);
        self::assertSame(['/aamelde'], $this->getPaths($service->listGlobalAliases('gsw-CH')));
        self::assertSame([], $this->getPaths($service->listGlobalAliases('ita-IT')));
        self::assertSame(
            ['/gruezi/mitenand'],
            $this->getPaths($service->listLocationAliases($hello, true, 'gsw-CH', false, self::LANGUAGES))
        );

        $service->removeAliases([$alias]);
        self::assertSame($import->id, $service->lookup('/gruezi/mitenand/inhalt')->destination);
    }

    public function testDelete(): void
    {
        [$hello, $import] = $this->createLocations();
        $service = $this->getRepository()->getURLAliasService();
        $service->createUrlAlias($hello, '/gruezi', 'gsw-CH');

        $this->getRepository()->getLocationService()->deleteLocation($import);
        $this->assertLeadsTo($hello, ['Hoi', 'gruezi']);
        try {
            $service->lookup('/Hoi/Importiert');
            self::fail('Nothing is there any more');
        } catch (NotFoundException) {
        }

        $this->getRepository()->getLocationService()->deleteLocation($hello);
        self::assertSame([], $this->loadRows());
    }

    protected function assertPostConditions(): void
    {
        self::assertSame([], $this->fetch('SELECT * FROM ibexa_url_alias_ml WHERE lang_mask > 15'));
        self::assertSame([], $this->fetch(
            'SELECT text FROM exp_urlalias WHERE parent <> 0'
            . ' AND parent NOT IN (SELECT id FROM ibexa_url_alias_ml) AND parent NOT IN (SELECT id FROM exp_urlalias)'
        ));
        self::assertSame([], $this->fetch(
            'SELECT text FROM exp_urlalias WHERE is_original = 1 AND is_alias = 0'
            . ' AND id NOT IN (SELECT id FROM ibexa_url_alias_ml)'
        ));
    }

    /**
     * @return array{Location, Location} the second one is below the first one
     */
    private function createLocations(): array
    {
        $service = $this->getRepository()->getLocationService();
        $contentService = $this->getRepository()->getContentService();
        $hello = $service->createLocation(
            $contentService->loadContentInfo(self::HELLO),
            $service->newLocationCreateStruct(self::ROOT)
        );
        $import = $service->createLocation(
            $contentService->loadContentInfo(self::IMPORT),
            $service->newLocationCreateStruct($hello->id)
        );

        return [$hello, $import];
    }

    /**
     * @param list<string> $paths
     */
    private function assertLeadsTo(
        Location $location,
        array $paths,
        bool $isHistory = false
    ): void {
        foreach ($paths as $path) {
            $alias = $this->getRepository()->getURLAliasService()->lookup($path);
            self::assertSame([$location->id, $isHistory], [$alias->destination, $alias->isHistory], $path);
        }
    }

    /**
     * @param list<string> $languages
     */
    private function getPath(
        Location $location,
        array $languages
    ): string {
        return $this->getRepository()->getURLAliasService()->reverseLookup($location, null, false, $languages)->path;
    }

    /**
     * @param iterable<URLAlias> $aliases
     *
     * @return list<string>
     */
    private function getPaths(iterable $aliases): array
    {
        $paths = [];
        foreach ($aliases as $alias) {
            $paths[] = $alias->path;
        }

        return $paths;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadRows(): array
    {
        return $this->fetch('SELECT * FROM exp_urlalias ORDER BY parent, text_md5, language_id');
    }
}
