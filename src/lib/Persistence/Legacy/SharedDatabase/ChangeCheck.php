<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Core\Persistence\Legacy\SharedDatabase;

use Ibexa\Core\Persistence\Cache\Identifier\CacheIdentifierGeneratorInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\TagAwareAdapterInterface;
use Throwable;

/**
 * Finds out what an Exponential kernel changed in the shared database, and clears what the platform has cached of it.
 *
 * Changes of the platform itself look the same: what belongs to them is cleared once more, at most twice.
 *
 * @internal
 */
class ChangeCheck
{
    /** Seconds in which a change may become visible late: long transactions, and clocks that differ. */
    private const int LATE = 120;

    /** Seconds after which a changed location is cleared a second time, for what happened in the same second. */
    private const int SETTLED = 2;

    /** Seconds until the next try after an error. */
    private const int PAUSE_AFTER_ERROR = 10;

    /** The content check takes at most this part of the time. */
    private const int CONTENT_CHECK_SHARE = 100;

    /** Tells for this time that an error was logged. */
    private const string ERROR_KEY = 'ibexa-exponential-change-check-error';
    private const int ERROR_LIFETIME = 3600;

    private const string HTTP_USER_HASH_TAG = 'ez-user-context-hash';

    /** @var ChangeReader */
    private $reader;

    /** @var ServerState */
    private $state;

    /** @var TagAwareAdapterInterface */
    private $cache;

    /** @var CacheIdentifierGeneratorInterface */
    private $identifiers;

    /** @var (callable(string[]): void)|null */
    private $purge;

    /** @var LoggerInterface */
    private $logger;

    /** @var int */
    private $interval;

    /** @var int */
    private $contentInterval;

    /** @var ExtraLanguagesGuard|null */
    private $extraLanguagesGuard;

    /**
     * @param object|null $purgeClient PurgeClientInterface of the package http-cache, which is optional
     */
    public function __construct(
        ChangeReader $reader,
        ServerState $state,
        TagAwareAdapterInterface $cache,
        CacheIdentifierGeneratorInterface $identifiers,
        int $interval,
        int $contentInterval,
        ?object $purgeClient = null,
        ?LoggerInterface $logger = null,
        ?ExtraLanguagesGuard $extraLanguagesGuard = null
    ) {
        $this->reader = $reader;
        $this->state = $state;
        $this->cache = $cache;
        $this->identifiers = $identifiers;
        $this->interval = $interval;
        $this->contentInterval = $contentInterval;
        $purge = [$purgeClient, 'purge'];
        $this->purge = is_callable($purge) ? $purge : null;
        $this->logger = $logger ?? new NullLogger();
        $this->extraLanguagesGuard = $extraLanguagesGuard;
    }

    /**
     * Looks for changed locations, roles, sections, content types and the like. Never throws.
     */
    public function checkChanges(): void
    {
        $this->run('changes', $this->interval, function (?array $state): array {
            return $this->findChanges($state);
        });
    }

    /**
     * Looks for content that got another section, state or main location, which reads whole tables. Never throws.
     */
    public function checkContent(): void
    {
        $this->run('content', $this->contentInterval, function (?array $state): array {
            return $this->compareSums($state);
        });
    }

    /**
     * @param callable(array<string, mixed>|null): array<string, mixed> $check
     */
    private function run(
        string $name,
        int $interval,
        callable $check
    ): void {
        if ($interval <= 0) {
            return;
        }

        try {
            $name .= '-' . substr($this->reader->getDatabaseId(), 0, 12);
            if (!$this->state->isDue($name, $interval) || $this->reader->isInTransaction()) {
                return;
            }
            $this->state->run($name, $interval, function (?array $state) use ($check): array {
                $hadError = !empty($state['error']);
                try {
                    // After an error nobody knows what was missed
                    $newState = $check($hadError ? null : $state);
                } catch (Throwable $e) {
                    if (!$hadError) {
                        $this->logError($e);
                    }

                    return ['error' => true, 'pause' => self::PAUSE_AFTER_ERROR];
                }
                if ($hadError) {
                    $this->logger->notice('The check for changes made in Exponential works again.');
                }

                return $newState;
            });
        } catch (Throwable $e) {
            $this->logErrorOnce($e);
        }
    }

    /**
     * Where the state cannot be kept, for example because its directory is not writable.
     */
    private function logErrorOnce(Throwable $e): void
    {
        try {
            $item = $this->cache->getItem(self::ERROR_KEY);
            if ($item->isHit()) {
                return;
            }
            $this->cache->save($item->set(true)->expiresAfter(self::ERROR_LIFETIME));
        } catch (Throwable $cacheError) {
            // Better twice than not at all
        }
        $this->logError($e);
    }

    private function logError(Throwable $e): void
    {
        $this->logger->error(
            'The check for changes made in Exponential failed. Until it works, they show when the caches expire: ' .
            $e->getMessage(),
            ['exception' => $e]
        );
    }

    /**
     * @param array<string, mixed>|null $state
     *
     * @return array<string, mixed>
     */
    private function findChanges(?array $state): array
    {
        $now = time();
        $hasExtraLanguages = $this->extraLanguagesGuard !== null && $this->extraLanguagesGuard->hasExtraLanguages();
        // With more than 62 languages there are more tables to look at, and more to read of what is in the caches
        $isNew = !isset($state['top'], $state['top_seen'], $state['floor'], $state['small'], $state['alias'], $state['tables'])
            || ($state['extra_languages'] ?? false) !== $hasExtraLanguages;
        if ($isNew) {
            $top = $this->reader->findLatestTime($now + self::LATE);
            $state = [
                'top' => $top, 'top_seen' => $now, 'floor' => $top, 'seen' => [], 'again' => 0,
                'tables' => $this->reader->findOptionalTables($hasExtraLanguages),
                'extra_languages' => $hasExtraLanguages,
            ];
        }

        // Once nothing can become visible late any more, only what is newer is of interest
        $after = $now - $state['top_seen'] > self::LATE ? $state['top'] : $state['top'] - self::LATE;
        $changes = $this->reader->readChanges(max($after, $state['floor']), $state['tables']);

        $isEverything = $isNew;
        if ($state['again'] > 0 && $now >= $state['again']) {
            $isEverything = true;
            $state['again'] = 0;
        }
        if (!$isNew && $changes['small'] !== $state['small']) {
            $isEverything = true;
            // A request that began before may still save what it read
            $state['again'] = $now + self::SETTLED;
        }

        $changed = [];
        if (count($changes['locations']) > ChangeReader::MAX_LOCATIONS) {
            $isEverything = true;
            $state['floor'] = max($state['floor'], min($now + self::LATE, max(array_column($changes['locations'], 'time'))));
            $state['again'] = $now + self::SETTLED;
            $state['seen'] = [];
        } else {
            $seen = [];
            foreach ($changes['locations'] as $id => $location) {
                [$time, $first, $isSettled] = $state['seen'][$id] ?? [null, $now, false];
                if ($time !== $location['time']) {
                    $changed[$id] = $location;
                    $first = $now;
                    $isSettled = false;
                } elseif (!$isSettled && $now - $first >= self::SETTLED) {
                    $changed[$id] = $location;
                    $isSettled = true;
                }
                $seen[$id] = [$location['time'], $first, $isSettled];
            }
            $state['seen'] = $seen;
        }

        if ($isEverything) {
            $this->clearEverything();
        } else {
            $this->clearLocations($changed, $changes['alias'] !== $state['alias']);
        }

        foreach ($changes['locations'] as $location) {
            // A time in the future would hide the changes until then
            if ($location['time'] > $state['top'] && $location['time'] <= $now + self::LATE) {
                $state['top'] = $location['time'];
                $state['top_seen'] = $now;
            }
        }
        $state['small'] = $changes['small'];
        $state['alias'] = $changes['alias'];

        return $state;
    }

    /**
     * @param array<string, mixed>|null $state
     *
     * @return array<string, mixed>
     */
    private function compareSums(?array $state): array
    {
        $last = $state['sums'] ?? null;
        $start = microtime(true);
        $sums = $this->reader->readSums(array_map(
            static function (array $sum): int {
                return $sum['last'];
            },
            $last ?? []
        ));
        $duration = microtime(true) - $start;

        $isChanged = $last === null;
        foreach ($sums as $table => $sum) {
            $isChanged = $isChanged || $sum['known'] !== ($last[$table]['all'] ?? null);
        }
        if ($isChanged) {
            $this->clearEverything();
        }

        return [
            'sums' => $sums,
            'pause' => max(0, (int)ceil($duration * self::CONTENT_CHECK_SHARE) - $this->contentInterval),
        ];
    }

    private function clearEverything(): void
    {
        $this->cache->clear();
        $this->purge(['ez-all', self::HTTP_USER_HASH_TAG]);
    }

    /**
     * @param array<int, array{content: int, path: string, time: int}> $locations
     */
    private function clearLocations(
        array $locations,
        bool $isAliasNew
    ): void {
        $tags = $isAliasNew ? [$this->identifiers->generateTag('url_alias_not_found')] : [];
        $httpTags = [];
        if ($locations !== []) {
            $latestBelow = [];
            foreach ($locations as $location) {
                $path = array_map('intval', explode('/', trim($location['path'], '/')));
                foreach (array_slice($path, 0, -1) as $id) {
                    $latestBelow[$id] = max($latestBelow[$id] ?? 0, $location['time']);
                }
            }
            $contentIds = [];
            foreach ($locations as $id => $location) {
                $contentIds[] = $location['content'];
                $tags[] = $this->identifiers->generateTag('location', [$id]);
                $tags[] = $this->identifiers->generateTag('url_alias_location', [$id]);
                array_push($httpTags, "l$id", "pl$id", "rl$id");
                // Exponential marks the way up to the root. A location without a reason below was moved itself, or
                // something below it was removed, which leaves nothing else behind.
                if (!isset($latestBelow[$id]) || $location['time'] > $latestBelow[$id]) {
                    $tags[] = $this->identifiers->generateTag('location_path', [$id]);
                    $tags[] = $this->identifiers->generateTag('url_alias_location_path', [$id]);
                    $httpTags[] = "p$id";
                }
            }
            $contentIds = array_values(array_unique($contentIds));
            foreach (array_unique(array_merge($contentIds, $this->reader->findRelatedContent($contentIds))) as $id) {
                $tags[] = $this->identifiers->generateTag('content', [$id]);
                $tags[] = $this->identifiers->generateTag('content_relation', [$id]);
                array_push($httpTags, "c$id", "r$id");
            }
            $tags[] = $this->identifiers->generateTag('url_alias_not_found');
            // The groups of a user are locations
            $httpTags[] = self::HTTP_USER_HASH_TAG;
        }

        if ($tags !== []) {
            $this->cache->invalidateTags(array_values(array_unique($tags)));
        }
        $this->purge($httpTags);
    }

    /**
     * @param string[] $tags
     */
    private function purge(array $tags): void
    {
        if ($this->purge !== null && $tags !== []) {
            ($this->purge)(array_values(array_unique($tags)));
        }
    }
}
