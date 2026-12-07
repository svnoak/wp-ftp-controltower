<?php

return [
    'file count cap marks exhausted' => function () {
        $budget = new Budget(10, 3, function () {
            return 100;
        });
        $budget->spendFiles(2);
        assertSameValue(false, $budget->isExhausted(), 'after 2 of 3 files');
        $budget->spendFiles(1);
        assertSameValue(true, $budget->isExhausted(), 'after 3 of 3 files');
    },

    'deadline marks exhausted' => function () {
        $now = 100;
        $budget = new Budget(10, 20000, function () use (&$now) {
            return $now;
        });
        assertSameValue(false, $budget->isExhausted(), 'at the start');
        $now = 111;
        assertSameValue(true, $budget->isExhausted(), 'after the 10 second deadline');
    },

    'result with partial flag keeps its fields' => function () {
        $result = new CheckResult('file_permissions', 'warning', ['checked' => 500], 'Some folders are writable by everyone.', true);
        assertSameValue('file_permissions', $result->key());
        assertSameValue('warning', $result->status());
        assertSameValue(['checked' => 500], $result->value());
        assertSameValue('Some folders are writable by everyone.', $result->message());
        assertSameValue(true, $result->isPartial());
    },
];
