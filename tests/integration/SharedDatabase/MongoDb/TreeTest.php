<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase\MongoDb;

use Ibexa\Contracts\Core\Repository\Exceptions\NotFoundException;
use Ibexa\Contracts\Core\Repository\LocationService;
use Ibexa\Contracts\Core\Repository\TrashService;
use Ibexa\Contracts\Core\Repository\URLAliasService;
use Ibexa\Contracts\Core\Repository\URLWildcardService;
use Ibexa\Contracts\Core\Repository\Values\Content\Location;
use Ibexa\Contracts\Core\Repository\Values\Content\Query;
use Ibexa\Contracts\Core\Repository\Values\Content\URLAlias;

/**
 * Locations: moved, hidden, in the trash and restored, and their addresses.
 */
final class TreeTest extends BaseSharedDatabaseTestCase
{
    public function testMoveOfExponential(): void
    {
        [$from, $to, $child] = $this->createTreeInExponential();
        self::getExponential()->runStep('Location', ['mode' => 'move', 'node' => $from['node_id'], 'parent' => $to['node_id']]);

        $moved = $this->loadLocation($from['node_id']);
        $below = $this->loadLocation($child['node_id']);
        self::assertSame($to['node_id'], $moved->parentLocationId);
        self::assertSame($this->loadLocation($to['node_id'])->pathString . $from['node_id'] . '/', $moved->pathString);
        self::assertSame($moved->pathString . $child['node_id'] . '/', $below->pathString);
        self::assertSame($moved->depth + 1, $below->depth);
        $this->assertSameAddress($below);
    }

    public function testMoveOfThePlatform(): void
    {
        [$from, $to, $child] = $this->createTreeOnPlatform();
        $service = $this->getService(LocationService::class);
        $service->moveSubtree($from, $to);

        $moved = $this->readNode($from->id);
        $below = $this->readNode($child->id);
        self::assertSame($to->id, $moved['parent']);
        self::assertSame($to->pathString . $from->id . '/', $moved['path']);
        self::assertSame($moved['path'] . $child->id . '/', $below['path']);
        self::assertSame($moved['depth'] + 1, $below['depth']);
        $this->assertSameAddress($this->loadLocation($child->id));
    }

    public function testHideOfExponential(): void
    {
        [$parent, , $child] = $this->createTreeInExponential();
        self::getExponential()->runStep('Location', ['mode' => 'hide', 'node' => $parent['node_id']]);
        self::assertSame([true, true], $this->getVisibility($this->loadLocation($parent['node_id'])));
        self::assertSame([false, true], $this->getVisibility($this->loadLocation($child['node_id'])));

        $service = $this->getService(LocationService::class);
        $service->unhideLocation($this->loadLocation($parent['node_id']));
        foreach ([$parent, $child] as $node) {
            $read = $this->readNode($node['node_id']);
            self::assertSame([false, false], [$read['hidden'], $read['invisible']]);
        }
    }

    public function testHideOfThePlatform(): void
    {
        [$parent, , $child] = $this->createTreeOnPlatform();
        $this->getService(LocationService::class)->hideLocation($parent);
        $read = $this->readNode($parent->id);
        self::assertSame([true, true], [$read['hidden'], $read['invisible']]);
        $read = $this->readNode($child->id);
        self::assertSame([false, true], [$read['hidden'], $read['invisible']]);

        self::getExponential()->runStep('Location', ['mode' => 'unhide', 'node' => $parent->id]);
        self::assertSame([false, false], $this->getVisibility($this->loadLocation($parent->id)));
        self::assertSame([false, false], $this->getVisibility($this->loadLocation($child->id)));
    }

    public function testTrashOfExponentialIsRestoredOnThePlatform(): void
    {
        $item = $this->publishInExponential(['title' => 'To the trash ' . uniqid()]);
        self::getExponential()->runStep('Trash', ['mode' => 'move', 'object' => $item['object_id']]);

        $service = $this->getService(TrashService::class);
        $found = null;
        foreach ($service->findTrashItems(new Query(['limit' => 100])) as $trashItem) {
            if ($trashItem->contentId === $item['object_id']) {
                $found = $trashItem;
            }
        }
        self::assertNotNull($found);
        try {
            $this->getService(LocationService::class)->loadLocation($item['node_id']);
            self::fail('The location is still there');
        } catch (NotFoundException) {
        }

        $location = $service->recover($found);
        $read = $this->readInExponential($item['object_id']);
        self::assertSame(1, $read['status']);
        self::assertSame([$location->id], array_column($read['nodes'], 'id'));
        self::assertSame([self::getRootLocationId()], array_column($read['nodes'], 'parent'));
        self::assertNotContains($item['object_id'], self::getExponential()->run('trash'));
    }

    public function testTrashOfThePlatformIsRestoredInExponential(): void
    {
        $content = $this->publishOnPlatform(['title' => 'To the trash ' . uniqid()]);
        $this->getService(TrashService::class)->trash($this->loadLocation((int)$content->contentInfo->mainLocationId));
        self::assertContains($content->id, self::getExponential()->run('trash'));
        self::assertSame(2, $this->readInExponential($content->id)['status']);

        $values = self::getExponential()->runStep('Trash', ['mode' => 'restore', 'object' => $content->id]);
        $contentInfo = $this->loadContent($content->id)->contentInfo;
        self::assertTrue($contentInfo->isPublished());
        self::assertSame((int)$values['node_id'], $contentInfo->mainLocationId);
        self::assertSame(self::getRootLocationId(), $this->loadLocation((int)$contentInfo->mainLocationId)->parentLocationId);
    }

    public function testASecondLocationOfEach(): void
    {
        [$item, $to] = $this->createTreeInExponential();
        $service = $this->getService(LocationService::class);
        $second = $service->createLocation(
            $this->loadContent($item['object_id'])->contentInfo,
            $service->newLocationCreateStruct($to['node_id'])
        );
        $nodes = array_column($this->readInExponential($item['object_id'])['nodes'], 'main', 'id');
        ksort($nodes);
        self::assertSame([$item['node_id'] => true, $second->id => false], $nodes);

        [$location, $target] = $this->createTreeOnPlatform();
        $added = (int)self::getExponential()->runStep('Location', ['mode' => 'create', 'object' => $location->contentId, 'parent' => $target->id])['node_id'];
        $ids = array_map(static fn (Location $l): int => $l->id, [...$service->loadLocations($this->loadContent($location->contentId)->contentInfo)]);
        sort($ids);
        self::assertSame([$location->id, $added], $ids);
        self::assertSame($location->id, $this->loadContent($location->contentId)->contentInfo->mainLocationId);
    }

    public function testAddresses(): void
    {
        [$node] = $this->createTreeInExponential();
        [$location] = $this->createTreeOnPlatform();
        $this->assertSameAddress($this->loadLocation($node['node_id']));
        $this->assertSameAddress($location);

        $name = 'custom-' . uniqid();
        self::getExponential()->runStep('UrlAlias', [
            'mode' => 'create', 'language' => 'eng-US', 'path' => $name . '-e', 'node' => $location->id, 'redirect' => false,
        ]);
        $service = $this->getService(URLAliasService::class);
        $alias = $service->lookup('/' . $name . '-e');
        self::assertSame([URLAlias::LOCATION, true, $location->id], [$alias->type, $alias->isCustom, (int)$alias->destination]);

        $service->createUrlAlias($this->loadLocation($node['node_id']), '/' . $name . '-p', 'eng-US');
        self::assertSame('content/view/full/' . $node['node_id'], self::getExponential()->run('translate_url', [$name . '-p']));
    }

    public function testWildcards(): void
    {
        $name = 'wild-' . uniqid();
        self::getExponential()->runStep('UrlAlias', [
            'mode' => 'create', 'wildcard' => $name . '-e/*', 'destination' => 'content/{1}', 'redirect' => false,
        ]);
        $service = $this->getService(URLWildcardService::class);
        self::assertSame('/content/search', $service->translate('/' . $name . '-e/search')->uri);

        $service->create('/' . $name . '-p/*', '/content/{1}', true);
        self::assertSame('content/search', trim(self::getExponential()->run('translate_url', [$name . '-p/search']), '/'));
    }

    /**
     * @return array{array{object_id: int, node_id: int}, array{object_id: int, node_id: int}, array{object_id: int, node_id: int}}
     */
    private function createTreeInExponential(): array
    {
        $name = uniqid();
        $from = $this->publishInExponential(['title' => "From $name"]);

        return [$from, $this->publishInExponential(['title' => "To $name"]), $this->publishInExponential(['title' => "Below $name"], $from['node_id'])];
    }

    /**
     * @return array{Location, Location, Location}
     */
    private function createTreeOnPlatform(): array
    {
        $name = uniqid();
        $publish = fn (string $title, ?int $parent = null): Location => $this->loadLocation(
            (int)$this->publishOnPlatform(['title' => "$title $name"], $parent)->contentInfo->mainLocationId
        );
        $from = $publish('From');

        return [$from, $publish('To'), $publish('Below', $from->id)];
    }

    private function loadLocation(int $id): Location
    {
        return $this->getService(LocationService::class)->loadLocation($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function readNode(int $id): array
    {
        $node = self::getExponential()->run('read_node', [$id]);
        self::assertIsArray($node);

        return $node;
    }

    /**
     * @return array{bool, bool}
     */
    private function getVisibility(Location $location): array
    {
        return [$location->hidden, $location->invisible];
    }

    /**
     * Both give a location the same address, and each finds the location by it.
     */
    private function assertSameAddress(Location $location): void
    {
        $service = $this->getService(URLAliasService::class);
        $address = $service->reverseLookup($location, 'eng-US')->path;
        self::assertSame($address, '/' . $this->readNode($location->id)['url']);
        self::assertSame($location->id, (int)$service->lookup($address)->destination);
        self::assertSame('content/view/full/' . $location->id, self::getExponential()->run('translate_url', [ltrim($address, '/')]));
    }
}
