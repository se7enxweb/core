<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Core\Persistence\Legacy;

use Doctrine\DBAL\Exception\InvalidArgumentException as DBALInvalidArgumentException;
use Ibexa\Core\Base\Exceptions\DatabaseException;
use Ibexa\Core\Persistence\Legacy;
use Ibexa\Core\Search\Legacy as Search;
use Ibexa\DoctrineSchema\MongoDb\Exception\DuplicateKeyException;
use Ibexa\DoctrineSchema\MongoDb\Exception\MissingValueException;
use Ibexa\DoctrineSchema\MongoDb\Exception\OperationFailedException;
use Ibexa\DoctrineSchema\MongoDb\Exception\TransactionConflictException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

/**
 * Asks every method of every gateway that converts the errors of the database.
 */
final class ExceptionConversionTest extends TestCase
{
    private const array CONVERSIONS = [
        Legacy\Bookmark\Gateway\ExceptionConversion::class,
        Legacy\Content\Gateway\ExceptionConversion::class,
        Legacy\Content\Language\Gateway\ExceptionConversion::class,
        Legacy\Content\Location\Gateway\ExceptionConversion::class,
        Legacy\Content\ObjectState\Gateway\ExceptionConversion::class,
        Legacy\Content\Section\Gateway\ExceptionConversion::class,
        Legacy\Content\Type\Gateway\ExceptionConversion::class,
        Legacy\Content\UrlAlias\Gateway\ExceptionConversion::class,
        Legacy\Content\UrlWildcard\Gateway\ExceptionConversion::class,
        Legacy\Notification\Gateway\ExceptionConversion::class,
        Legacy\Setting\Gateway\ExceptionConversion::class,
        Legacy\URL\Gateway\ExceptionConversion::class,
        Legacy\User\Gateway\ExceptionConversion::class,
        Legacy\User\Role\Gateway\ExceptionConversion::class,
        Legacy\UserPreference\Gateway\ExceptionConversion::class,
        Search\Content\Gateway\ExceptionConversion::class,
        Search\Content\Location\Gateway\ExceptionConversion::class,
    ];

    /**
     * @param class-string $class
     */
    #[DataProvider('provideMethods')]
    public function testErrorsOfTheDatabaseAreConverted(
        string $class,
        string $method
    ): void {
        foreach ([
            new PDOException('SQL'),
            new DBALInvalidArgumentException('SQL'),
            new DuplicateKeyException('MongoDB'),
            MissingValueException::create('ezsection', 'name'),
            new OperationFailedException('MongoDB'),
        ] as $error) {
            $thrown = $this->call($class, $method, $error);
            self::assertInstanceOf(DatabaseException::class, $thrown, get_class($error));
            self::assertSame($error, $thrown->getPrevious());
        }
    }

    /**
     * Whoever called the gateway tries again, and has to see what happened.
     *
     * @param class-string $class
     */
    #[DataProvider('provideMethods')]
    public function testConflictsOfTransactionsStayWhatTheyAre(
        string $class,
        string $method
    ): void {
        $conflict = new TransactionConflictException('MongoDB');

        self::assertSame($conflict, $this->call($class, $method, $conflict));
    }

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function provideMethods(): iterable
    {
        foreach (self::CONVERSIONS as $class) {
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                if (!$method->isConstructor()) {
                    yield $class . '::' . $method->getName() => [$class, $method->getName()];
                }
            }
        }
    }

    /**
     * @param class-string $class
     */
    private function call(
        string $class,
        string $method,
        Throwable $error
    ): ?Throwable {
        $constructor = (new ReflectionClass($class))->getConstructor();
        self::assertNotNull($constructor);
        $inner = self::createStub($this->getClass($constructor->getParameters()[0]));
        $inner->method($method)->willThrowException($error);

        $arguments = array_map(
            $this->createArgument(...),
            (new ReflectionMethod($class, $method))->getParameters()
        );
        try {
            (new $class($inner))->$method(...$arguments);
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    private function createArgument(ReflectionParameter $parameter): mixed
    {
        if ($parameter->isDefaultValueAvailable()) {
            return $parameter->getDefaultValue();
        }
        $type = $parameter->getType();
        if ($type === null) {
            return 1;
        }
        if ($type->allowsNull()) {
            return null;
        }
        self::assertInstanceOf(ReflectionNamedType::class, $type);

        return match ($type->getName()) {
            'int' => 1,
            'float' => 1.0,
            'string' => 'a',
            'bool' => true,
            'array' => [],
            default => $this->createObject($this->getClass($parameter)),
        };
    }

    /**
     * @param class-string $class
     */
    private function createObject(string $class): object
    {
        $reflection = new ReflectionClass($class);

        return $reflection->isFinal() ? $reflection->newInstanceWithoutConstructor() : self::createStub($class);
    }

    /**
     * @return class-string
     */
    private function getClass(ReflectionParameter $parameter): string
    {
        $type = $parameter->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);
        $class = $type->getName();
        self::assertTrue(class_exists($class) || interface_exists($class), $class);

        return $class;
    }
}
