<?php

return [
    'withSetting reproduces the phpass reference vector' => function () {
        assertSameValue('$P$9IQRaTwmfeRo7ud9Fh4E2PdI0S3r.L0', PortableHash::withSetting('test12345', '$P$9IQRaTwmf'));
    },

    'make returns a portable hash that withSetting reproduces' => function () {
        $hash = PortableHash::make('correct horse');
        assertSameValue(34, strlen($hash));
        assertSameValue(1, preg_match('/^\$P\$B[.\/0-9A-Za-z]{8}[.\/0-9A-Za-z]{22}$/', $hash), 'format');
        assertTrueValue($hash !== PortableHash::make('correct horse'), 'two hashes differ');
        assertSameValue($hash, PortableHash::withSetting('correct horse', substr($hash, 0, 12)));
    },

    'generate returns three words from the wordlist and a number that differ between calls' => function () {
        $first = PasswordGenerator::generate();
        assertSameValue(1, preg_match('/^([A-Z][a-z]+)-([A-Z][a-z]+)-([A-Z][a-z]+)-([1-9][0-9]{3})$/', $first, $parts), 'format');
        $words = require __DIR__ . '/../lib/wordlist/words.php';
        for ($index = 1; $index <= 3; $index++) {
            assertTrueValue(in_array(strtolower($parts[$index]), $words, true), 'word ' . $index . ' is in the wordlist');
        }
        assertTrueValue($first !== PasswordGenerator::generate(), 'two passwords differ');
    },
];
