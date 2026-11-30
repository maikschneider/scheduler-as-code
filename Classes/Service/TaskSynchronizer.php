<?php

declare(strict_types=1);

namespace MaikSchneider\SchedulerAsCode\Service;

use MaikSchneider\SchedulerAsCode\Configuration\InvalidTaskDefinitionException;
use MaikSchneider\SchedulerAsCode\Configuration\TaskDefinition;
use MaikSchneider\SchedulerAsCode\Persistence\ManagedTaskRepository;
use MaikSchneider\SchedulerAsCode\Persistence\TaskStorageInterface;
use MaikSchneider\SchedulerAsCode\Persistence\UnknownTaskTypeException;

/**
 * Brings tx_scheduler_task in line with the task files. Files are the source of truth: a new
 * file creates a task, or adopts a matching task that has no file yet, a changed file
 * overwrites it, a removed file disables it.
 */
class TaskSynchronizer
{
    public function __construct(
        private readonly ManagedTaskRepository $managedTaskRepository,
        private readonly TaskStorageInterface $taskStorage,
        private readonly TaskSnapshot $taskSnapshot,
    ) {
    }

    /**
     * @param array<string, TaskDefinition> $definitions keyed by identifier
     */
    public function synchronize(array $definitions): SynchronizationResult
    {
        $result = new SynchronizationResult();
        $managed = $this->managedTaskRepository->findManaged();
        $adoptions = $this->findAdoptions(array_diff_key($definitions, $managed));

        foreach ($definitions as $identifier => $definition) {
            $existing = $managed[$identifier] ?? null;
            $hash = $definition->getHash();
            if ($existing !== null && $existing['hash'] === $hash && $existing['deleted'] === 0) {
                // Same content from another file, e.g. a project file overriding a set's task.
                if ($existing['source'] !== $this->managedTaskRepository->relativeToProject($definition->sourceFile)) {
                    $this->managedTaskRepository->updateSource($existing['uid'], $definition->sourceFile);
                }
                continue;
            }
            try {
                $group = $this->managedTaskRepository->findOrCreateGroup((string)($definition->configuration['group'] ?? ''));
                $uid = $this->taskStorage->write($definition, $existing['uid'] ?? $adoptions[$identifier] ?? null, $group);
            } catch (UnknownTaskTypeException|InvalidTaskDefinitionException $e) {
                $result->failed[$identifier] = $e->getMessage();
                continue;
            }
            $record = $this->managedTaskRepository->findTasks([$uid])[0] ?? [];
            $this->managedTaskRepository->markManaged($uid, $identifier, $hash, $definition->sourceFile, $record !== [] ? $this->taskSnapshot->getHash($record) : '');
            if ($existing !== null) {
                $result->updated[] = $identifier;
            } elseif (isset($adoptions[$identifier])) {
                $result->adopted[] = $identifier;
            } else {
                $result->created[] = $identifier;
            }
        }

        foreach ($managed as $identifier => $task) {
            if (!isset($definitions[$identifier]) && $task['hash'] !== '' && $task['deleted'] === 0) {
                $this->managedTaskRepository->markOrphaned($task['uid']);
                $result->disabled[] = $identifier;
            }
        }
        return $result;
    }

    /**
     * Tasks that existed before their file, e.g. on a live instance that introduces this
     * extension, are not linked to a file yet. Instead of creating a second task, a new file
     * adopts an unlinked, not deleted task with the same type and parameters, compared in the
     * form an export of the task would write. Description, group and execution may differ; the
     * file overwrites them.
     *
     * If several tasks match, the one whose export equals the file wins, otherwise the lowest
     * uid. A task is adopted by one file at most.
     *
     * @param array<string, TaskDefinition> $definitions files without a linked task
     * @return array<string, int> uid of the adopted task by identifier
     */
    private function findAdoptions(array $definitions): array
    {
        if ($definitions === []) {
            return [];
        }
        $candidates = [];
        foreach ($this->managedTaskRepository->findUnlinkedTasks() as $row) {
            try {
                $configuration = $this->taskSnapshot->getConfiguration($row);
            } catch (UnknownTaskTypeException) {
                continue;
            }
            $candidates[(int)$row['uid']] = [
                'content' => (new TaskDefinition('', $configuration, ''))->getHash(),
                'typeAndParameters' => $this->hashTypeAndParameters($configuration),
            ];
        }

        $adoptions = [];
        foreach (['content', 'typeAndParameters'] as $match) {
            foreach ($definitions as $identifier => $definition) {
                if (isset($adoptions[$identifier])) {
                    continue;
                }
                $wanted = $match === 'content' ? $definition->getHash() : $this->hashTypeAndParameters($definition->configuration);
                foreach ($candidates as $uid => $candidate) {
                    if ($candidate[$match] === $wanted) {
                        $adoptions[$identifier] = $uid;
                        unset($candidates[$uid]);
                        break;
                    }
                }
            }
        }
        return $adoptions;
    }

    /**
     * @param array<string, mixed> $configuration
     */
    private function hashTypeAndParameters(array $configuration): string
    {
        $relevant = ['type' => $configuration['type'] ?? '', 'parameters' => $configuration['parameters'] ?? []];
        return (new TaskDefinition('', $relevant, ''))->getHash();
    }
}
