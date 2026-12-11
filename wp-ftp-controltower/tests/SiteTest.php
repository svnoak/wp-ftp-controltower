<?php

return [
    'hasUsers is true for wordpress and joomla and false for static' => function () {
        assertTrueValue((new Site('/a', 'a', null, null, 'wordpress'))->hasUsers(), 'wordpress');
        assertTrueValue((new Site('/a', 'a', null, null, 'joomla'))->hasUsers(), 'joomla');
        assertSameValue(false, (new Site('/a', 'a', null, null, 'static'))->hasUsers());
    },

    'databaseSettings returns the Joomla config for a Joomla site' => function () {
        $joomla = JoomlaConfig::parse("<?php\nclass JConfig {\n public \$db = 'joomladb';\n}\n");
        $site = new Site('/a', 'a', null, null, 'joomla');
        assertSameValue('joomla', $site->type());
        assertSameValue(null, $site->config());
        $site = new Site('/a', 'a', null, null, 'joomla', $joomla);
        assertSameValue($joomla, $site->databaseSettings());
    },
];
