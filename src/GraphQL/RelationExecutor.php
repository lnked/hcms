<?php

declare(strict_types=1);

namespace Cms\GraphQL;

use ArrayObject;
use GraphQL\Error\Error;
use GraphQL\Executor\ExecutionResult;
use GraphQL\Executor\Executor;
use GraphQL\Executor\Promise\Promise;
use GraphQL\Executor\ReferenceExecutor;
use GraphQL\GraphQL;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Schema;
use stdClass;

final class RelationExecutor extends ReferenceExecutor
{
    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed>|null $variables
     */
    public static function execute(
        Schema $schema,
        string $query,
        array $context,
        ?array $variables,
        ?string $operationName,
    ): ExecutionResult {
        $factory = Executor::getImplementationFactory();
        $loader = new RelationLoader();
        if (!$loader->canDefer || $factory !== [ReferenceExecutor::class, 'create']) {
            return GraphQL::executeQuery($schema, $query, null, $context, $variables, $operationName);
        }

        $context['relations'] = $loader;
        Executor::setImplementationFactory([self::class, 'create']);
        try {
            return GraphQL::executeQuery($schema, $query, null, $context, $variables, $operationName);
        } finally {
            Executor::setImplementationFactory($factory);
            $loader->cancelPending();
        }
    }

    protected function executeFields(
        ObjectType $parentType,
        mixed $rootValue,
        array $path,
        array $unaliasedPath,
        ArrayObject $fields,
        mixed $contextValue,
    ): array|Promise|stdClass {
        try {
            return parent::executeFields($parentType, $rootValue, $path, $unaliasedPath, $fields, $contextValue);
        } catch (Error $error) {
            // A non-null failure discards sibling promises. Finish their reads before
            // webonyx records this error and snapshots the operation's error list.
            $loader = \is_array($contextValue) ? ($contextValue['relations'] ?? null) : null;
            if ($loader instanceof RelationLoader) {
                $loader->finishPending();
            }

            throw $error;
        }
    }
}
