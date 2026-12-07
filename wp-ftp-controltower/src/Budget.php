<?php

class Budget
{
    private int $fileCap;
    private $clock;
    private float $deadline;
    private int $filesSpent = 0;

    public function __construct(int $deadlineSeconds = 10, int $fileCap = 20000, ?callable $clock = null)
    {
        $this->fileCap = $fileCap;
        $this->clock = $clock ?? static fn(): float => microtime(true);
        $this->deadline = ($this->clock)() + $deadlineSeconds;
    }

    public function spendFiles(int $count): void
    {
        $this->filesSpent += $count;
    }

    public function isExhausted(): bool
    {
        return $this->filesSpent >= $this->fileCap || ($this->clock)() >= $this->deadline;
    }
}
