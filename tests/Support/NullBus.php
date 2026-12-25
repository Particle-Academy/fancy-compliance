<?php

declare(strict_types=1);

namespace FancyCompliance\Tests\Support;

use Illuminate\Contracts\Bus\Dispatcher;

/** A queue that keeps its jobs and never runs them. */
final class NullBus implements Dispatcher
{
    /** @var list<object> */
    public array $jobs = [];

    public function dispatch($command)
    {
        $this->jobs[] = $command;
    }

    public function dispatchSync($command, $handler = null)
    {
        $this->jobs[] = $command;
    }

    public function dispatchNow($command, $handler = null)
    {
        $this->jobs[] = $command;
    }

    public function dispatchAfterResponse($command, $handler = null)
    {
        $this->jobs[] = $command;
    }

    public function chain($jobs = null)
    {
        return null;
    }

    public function hasCommandHandler($command)
    {
        return false;
    }

    public function getCommandHandler($command)
    {
        return false;
    }

    public function pipeThrough(array $pipes)
    {
        return $this;
    }

    public function map(array $map)
    {
        return $this;
    }
}
