<?php

declare(strict_types=1);

namespace Irice\QueueLite\Handler;

use Psr\Container\ContainerInterface;
use Irice\QueueLite\Contract\HandlerResolverInterface;
use Irice\QueueLite\Contract\JobHandlerInterface;
use Irice\QueueLite\Exception\HandlerNotFoundException;
use Irice\QueueLite\Exception\QueueException;

/**
 * Resolves handlers from a PSR-11 container.
 *
 * Resolution order:
 *  1. explicit map: jobName => HandlerClass::class (or a JobHandlerInterface instance)
 *  2. jobName is itself a class implementing JobHandlerInterface -> fetched from the container
 */
final class ContainerHandlerResolver implements HandlerResolverInterface
{
    /**
     * @param array<string, class-string<JobHandlerInterface>|JobHandlerInterface> $map
     */
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly array $map = [],
    ) {
    }

    public function resolve(string $jobName): JobHandlerInterface
    {
        if (array_key_exists($jobName, $this->map)) {
            $target = $this->map[$jobName];
            if ($target instanceof JobHandlerInterface) {
                return $target;
            }

            return $this->fromContainer($target, $jobName);
        }

        if (class_exists($jobName) && is_a($jobName, JobHandlerInterface::class, true)) {
            return $this->fromContainer($jobName, $jobName);
        }

        throw HandlerNotFoundException::forJob($jobName);
    }

    private function fromContainer(string $id, string $jobName): JobHandlerInterface
    {
        if (!$this->container->has($id) && !class_exists($id)) {
            throw HandlerNotFoundException::forJob($jobName);
        }

        $handler = $this->container->get($id);
        if (!$handler instanceof JobHandlerInterface) {
            throw new QueueException(sprintf(
                'Handler "%s" for job "%s" must implement %s, got %s.',
                $id,
                $jobName,
                JobHandlerInterface::class,
                get_debug_type($handler),
            ));
        }

        return $handler;
    }
}
