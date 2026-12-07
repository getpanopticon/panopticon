# Task callbacks

In `src/Task/*` callbacks (`__invoke(object $task, Registry $storage)`), `$task` is a **plain `stdClass`**, built by `(object) $pendingTask->toArray()` in `Model\Task::runNextTask()` (`src/Model/Task.php:579`). It is NEVER an `Akeeba\Panopticon\Model\Task` instance.

Consequences (both were real bugs — GitHub #1034, fixed 2026-07):
- `if ($task instanceof \...\Model\Task)` in a callback is **always false** (dead code). To delete a completed one-shot task, set `run_once => 'delete'` in its params so the runner deletes the real model in its `finally` block; don't call `$task->delete()` in the callback.
- To persist a param change from a callback, load a fresh model: `$this->container->mvcFactory->makeTempModel('Task')->findOrFail($task->id)->save([...])`. BUT the runner's bookkeeping `save()` (AWF `DataModel::save` rewrites the whole row) would clobber it with its stale in-memory copy — so `runNextTask()` re-reads the `params` column from the DB right before that save to preserve callback-persisted param changes.

## `$task->last_exit_code` is always `RUNNING`

The runner saves the task as `RUNNING` before it builds `$task`. Read the status before this run from storage:
`task.priorExitCode`, or `task.resumed` (true when it was `WILL_RESUME`).

A run which was cut short shows up as either of two things: `task.resumed` (killed process, restored by
`cleanUpStuckTasks()`), or a prior `TIMEOUT` (PHP time limit trapped on shutdown, e.g. web CRON).

**Why:** `MaxExec` checked `$task->last_exit_code` for a timeout, which could never match (gh-1134).

**How to apply:** never branch on `$task->last_exit_code` in a callback.

Related: `list-view-conventions.md`.
