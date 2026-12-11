<?php

function summaryResult(string $key, string $status = 'ok', $value = null, bool $partial = false): CheckResult
{
    return new CheckResult($key, $status, $value, '', $partial);
}

function summaryUpdates(int $count): array
{
    return ['last_checked' => 1700000000, 'updates' => array_fill(0, $count, ['offered' => '2.0'])];
}

function summaryOf(array $statuses): ResultSummary
{
    $results = [];
    foreach ($statuses as $index => $status) {
        $results[] = summaryResult('check_' . $index, $status);
    }
    return new ResultSummary($results);
}

return [
    'counts problems, warnings, passed and unknown' => function () {
        $summary = summaryOf(['problem', 'problem', 'warning', 'ok', 'ok', 'ok', 'unknown']);
        assertSameValue(2, $summary->problems(), 'problems');
        assertSameValue(1, $summary->warnings(), 'warnings');
        assertSameValue(3, $summary->passed(), 'passed');
        assertSameValue(1, $summary->unknown(), 'unknown');
    },
    'worst order is problem, warning, ok' => function () {
        assertSameValue('problem', summaryOf(['ok', 'unknown', 'warning', 'problem'])->worst());
        assertSameValue('warning', summaryOf(['ok', 'unknown', 'warning'])->worst());
        assertSameValue('ok', summaryOf(['ok', 'unknown'])->worst());
        assertSameValue('ok', summaryOf(['ok', 'ok'])->worst());
    },
    'unknown results do not make the worst status unknown' => function () {
        assertSameValue('ok', summaryOf(['ok', 'unknown'])->worst(), 'ok and unknown');
        assertSameValue('warning', summaryOf(['warning', 'unknown'])->worst(), 'warning and unknown');
    },
    'pending updates sum' => function () {
        $summary = new ResultSummary([
            summaryResult('core_update', 'warning', summaryUpdates(1)),
            summaryResult('plugin_updates', 'warning', summaryUpdates(3)),
            summaryResult('theme_updates', 'warning', summaryUpdates(2)),
            summaryResult('maintenance', 'ok', summaryUpdates(5)),
        ]);
        assertSameValue(6, $summary->pendingUpdates());
    },
    'partial flag' => function () {
        assertSameValue(false, (new ResultSummary([summaryResult('salts')]))->isPartial());
        assertSameValue(true, (new ResultSummary([summaryResult('salts'), summaryResult('walk', 'ok', null, true)]))->isPartial());
    },
    'every check title key has a category or is a detail' => function () {
        $titles = (new ReflectionClassConstant(Pages::class, 'CHECK_TITLES'))->getValue();
        foreach (array_keys($titles) as $key) {
            assertTrueValue(ResultSummary::categoryOf($key) !== null, $key . ' has no category');
        }
    },
    'joomla version has a title and is a security check' => function () {
        $titles = (new ReflectionClassConstant(Pages::class, 'CHECK_TITLES'))->getValue();
        assertSameValue('Joomla version', $titles['joomla_version'] ?? null, 'title');
        assertSameValue('Security', ResultSummary::categoryOf('joomla_version'), 'category');
    },
    'htaccess prefix is security' => function () {
        assertSameValue('Security', ResultSummary::categoryOf('htaccess_site_root_1'));
        assertSameValue('Security', ResultSummary::categoryOf('htaccess_uploads_2'));
    },
    'detail keys are excluded from groups' => function () {
        $summary = new ResultSummary([
            summaryResult('salts', 'problem'),
            summaryResult('core_update', 'ok'),
            summaryResult('wp_debug', 'ok'),
            summaryResult('autoload_size', 'ok'),
            summaryResult('site_url', 'ok'),
            summaryResult('disk_use', 'ok'),
        ]);
        $groups = $summary->groups();
        $keys = [];
        foreach ($groups as $results) {
            foreach ($results as $result) {
                $keys[] = $result->key();
            }
        }
        sort($keys);
        assertSameValue(['autoload_size', 'core_update', 'salts', 'wp_debug'], $keys);
        assertSameValue('salts', $groups['Security'][0]->key());
        assertSameValue('core_update', $groups['Updates'][0]->key());
        assertSameValue('wp_debug', $groups['Configuration'][0]->key());
        assertSameValue('autoload_size', $groups['Performance'][0]->key());
    },
    'summary line omits not checked when zero' => function () {
        $statuses = array_merge(['problem', 'problem', 'warning'], array_fill(0, 22, 'ok'));
        assertSameValue('2 problems · 1 warning · 22 passed', summaryOf($statuses)->line());
        assertSameValue('1 problem · 2 warnings · 1 passed', summaryOf(['problem', 'warning', 'warning', 'ok'])->line());
    },
    'summary line shows not checked when above zero' => function () {
        $statuses = array_merge(['problem', 'problem', 'warning'], array_fill(0, 22, 'ok'), ['unknown', 'unknown', 'unknown']);
        assertSameValue('2 problems · 1 warning · 22 passed · 3 not checked', summaryOf($statuses)->line());
    },
    'an accepted warning is not counted' => function () {
        $summary = new ResultSummary([
            summaryResult('wp_debug', 'warning'),
            summaryResult('salts', 'problem'),
        ], ['wp_debug']);
        assertSameValue(0, $summary->warnings(), 'warnings');
        assertSameValue(1, $summary->problems(), 'problems');
        assertSameValue('problem', $summary->worst());
        assertSameValue('1 problem · 0 warnings · 0 passed', $summary->line());
    },
    'accepted returns the accepted results' => function () {
        $summary = new ResultSummary([
            summaryResult('wp_debug', 'warning'),
            summaryResult('salts', 'problem'),
            summaryResult('revisions', 'warning'),
            summaryResult('autoload_size', 'warning'),
        ], ['revisions', 'wp_debug']);
        $keys = [];
        foreach ($summary->accepted() as $result) {
            $keys[] = $result->key();
        }
        assertSameValue(['wp_debug', 'revisions'], $keys);
    },
    'groups omit accepted results' => function () {
        $summary = new ResultSummary([
            summaryResult('wp_debug', 'warning'),
            summaryResult('salts', 'problem'),
        ], ['wp_debug']);
        $groups = $summary->groups();
        assertSameValue(0, count($groups['Configuration']), 'configuration');
        assertSameValue(1, count($groups['Security']), 'security');
    },
    'an accepted ok or unknown result stays counted' => function () {
        $summary = new ResultSummary([
            summaryResult('wp_debug', 'ok'),
            summaryResult('revisions', 'unknown'),
        ], ['wp_debug', 'revisions']);
        assertSameValue(1, $summary->passed(), 'passed');
        assertSameValue(1, $summary->unknown(), 'unknown');
        assertSameValue(0, count($summary->accepted()), 'accepted');
        assertSameValue(2, count($summary->groups()['Configuration']) + count($summary->groups()['Performance']), 'grouped');
    },
    'other findings still count' => function () {
        $summary = new ResultSummary([
            summaryResult('wp_debug', 'warning'),
            summaryResult('revisions', 'warning'),
            summaryResult('salts', 'problem'),
        ], ['wp_debug']);
        assertSameValue(1, $summary->warnings(), 'warnings');
        assertSameValue(1, $summary->problems(), 'problems');
        assertSameValue('1 problem · 1 warning · 0 passed', $summary->line());
    },
    'worst is ok when every finding is accepted' => function () {
        $summary = new ResultSummary([
            summaryResult('wp_debug', 'warning'),
            summaryResult('salts', 'problem'),
        ], ['wp_debug', 'salts']);
        assertSameValue('ok', $summary->worst());
        assertSameValue('0 problems · 0 warnings · 0 passed', $summary->line());
    },
];
