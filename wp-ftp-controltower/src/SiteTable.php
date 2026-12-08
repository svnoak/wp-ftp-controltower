<?php

class SiteTable
{
    private const OUT_OF_DATE_SECONDS = 7 * 86400;

    private const RANK = [
        'unreadable' => 0, 'problem' => 0, 'warning' => 1, 'unknown' => 2, 'unchecked' => 3, 'ok' => 4,
    ];

    private const ATTENTION = ['unreadable', 'problem', 'warning'];

    public static function rows(array $sites, ResultStore $store, int $now, string $search = '', string $filter = 'all', ?AcceptedRisks $risks = null): array
    {
        $rows = [];
        foreach ($sites as $site) {
            $row = self::row($site, $store->site($site->name()), $now, $risks);
            if (self::matches($row, $search, $filter)) {
                $rows[] = $row;
            }
        }
        usort($rows, fn ($a, $b) => [self::RANK[$a['status']], $a['name']] <=> [self::RANK[$b['status']], $b['name']]);
        return $rows;
    }

    private static function row(Site $site, ?array $record, int $now, ?AcceptedRisks $risks): array
    {
        $row = [
            'name' => $site->name(), 'url' => null, 'status' => 'unchecked', 'version' => null,
            'pending_updates' => 0, 'findings' => 0, 'users' => null, 'checked_at' => null,
            'out_of_date' => false, 'partial' => false, 'reason' => null,
        ];
        if ($record === null) {
            if ($site->problem() !== null) {
                $row['status'] = 'unreadable';
                $row['reason'] = $site->problem();
            }
            return $row;
        }

        $summary = self::summary($record, $risks, $site->name());
        $values = [];
        foreach ($record['results'] as $result) {
            $values[$result->key()] = $result->value();
        }
        $row['url'] = $values['site_url']['home'] ?? null;
        $row['version'] = $values['wordpress_version'] ?? null;
        $row['status'] = $record['problem'] !== null ? 'unreadable' : $summary->worst();
        $row['pending_updates'] = $summary->pendingUpdates();
        $row['findings'] = $summary->problems() + $summary->warnings();
        $row['users'] = $record['users'];
        $row['checked_at'] = $record['checked_at'];
        $row['out_of_date'] = $now - $record['checked_at'] > self::OUT_OF_DATE_SECONDS;
        $row['partial'] = $summary->isPartial();
        $row['reason'] = $record['problem'];
        return $row;
    }

    public static function summary(array $record, ?AcceptedRisks $risks, string $name): ResultSummary
    {
        return new ResultSummary($record['results'], array_keys($risks?->forSite($name) ?? []));
    }

    private static function matches(array $row, string $search, string $filter): bool
    {
        if ($filter === 'attention' && !in_array($row['status'], self::ATTENTION, true)) {
            return false;
        }
        if ($filter === 'unchecked' && $row['status'] !== 'unchecked') {
            return false;
        }
        return $search === ''
            || stripos($row['name'], $search) !== false
            || stripos((string) $row['url'], $search) !== false;
    }
}
