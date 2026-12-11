<?php

class SiteScan
{
    /** @var callable */
    private $clock;
    private ResultStore $store;
    private HealthReport $report;

    public function __construct(callable $clock, ResultStore $store, HealthReport $report)
    {
        $this->clock = $clock;
        $this->store = $store;
        $this->report = $report;
    }

    public function scanSite(Site $site, array $allSites, string $accountRoot): void
    {
        $results = $this->report->run($site, $allSites, $accountRoot);
        $summary = new ResultSummary($results);
        $this->store->saveSite(
            $site->name(),
            ($this->clock)(),
            $this->userCount($site),
            $site->problem(),
            [
                'problems' => $summary->problems(),
                'warnings' => $summary->warnings(),
                'passed' => $summary->passed(),
                'unknown' => $summary->unknown(),
                'worst' => $summary->worst(),
                'updates' => $summary->pendingUpdates(),
                'partial' => $summary->isPartial(),
                'line' => $summary->line(),
            ],
            $results
        );
    }

    public function scanAccount(string $accountRoot, array $sites, string $toolFolder): void
    {
        $this->store->saveAccount(($this->clock)(), $this->report->accountResults($accountRoot, $sites, $toolFolder));
    }

    private function userCount(Site $site): ?int
    {
        try {
            return UserDirectories::forSite($site)?->count();
        } catch (Throwable $error) {
            return null;
        }
    }
}
