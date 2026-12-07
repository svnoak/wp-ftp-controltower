<?php

class SettingsCheck
{
    private const MAXIMUM_ADMINISTRATORS = 3;
    private const NEW_ADMINISTRATOR_SECONDS = 30 * 86400;
    private const OVERDUE_SECONDS = 3600;

    public function run(UserStore $users, SiteDatabase $database, int $now): array
    {
        $administrators = $users->administrators();
        return [
            $this->adminUsername($users->hasLogin('admin')),
            $this->administratorCount($administrators),
            $this->newAdministrators($administrators, $now),
            $this->searchEngines($database),
            $this->openRegistration($database),
            $this->overdueCron($database, $now),
            new CheckResult('admin_email', 'ok', $database->option('admin_email'), 'The site sends its notices to this address.'),
        ];
    }

    private function adminUsername(bool $exists): CheckResult
    {
        if ($exists) {
            return new CheckResult('admin_username', 'warning', 'admin', 'A user is named "admin". Attackers try this name first. Create a user with another name and delete this one.');
        }
        return new CheckResult('admin_username', 'ok', null, 'No user is named "admin".');
    }

    private function administratorCount(array $administrators): CheckResult
    {
        $count = count($administrators);
        if ($count > self::MAXIMUM_ADMINISTRATORS) {
            return new CheckResult('administrator_count', 'warning', $count, 'The site has ' . $count . ' administrators. Change the role of the users who do not need full access.');
        }
        return new CheckResult('administrator_count', 'ok', $count, 'The site has ' . $count . ' administrators.');
    }

    private function newAdministrators(array $administrators, int $now): CheckResult
    {
        $logins = [];
        foreach ($administrators as $user) {
            $registered = strtotime($user['registered'] . ' UTC');
            if ($registered !== false && $now - $registered <= self::NEW_ADMINISTRATOR_SECONDS) {
                $logins[] = $user['login'];
            }
        }
        if ($logins === []) {
            return new CheckResult('new_administrators', 'ok', [], 'No administrator joined in the last 30 days.');
        }
        return new CheckResult('new_administrators', 'warning', $logins, 'These administrators joined in the last 30 days: ' . implode(', ', $logins) . '. Check that you know them.');
    }

    private function searchEngines(SiteDatabase $database): CheckResult
    {
        if ($database->option('blog_public') === '0') {
            return new CheckResult('search_engines', 'problem', false, 'The site asks search engines not to list it. Clear this setting under Settings, Reading.');
        }
        return new CheckResult('search_engines', 'ok', true, 'Search engines may list the site.');
    }

    private function openRegistration(SiteDatabase $database): CheckResult
    {
        if ($database->option('users_can_register') !== '1') {
            return new CheckResult('open_registration', 'ok', false, 'Visitors cannot register.');
        }
        $role = $database->option('default_role');
        if ($role === 'administrator') {
            return new CheckResult('open_registration', 'problem', $role, 'Any visitor can register as an administrator. Turn off registration or change the default role under Settings, General.');
        }
        return new CheckResult('open_registration', 'warning', $role, 'Any visitor can register. Turn off registration under Settings, General if you do not need it.');
    }

    private function overdueCron(SiteDatabase $database, int $now): CheckResult
    {
        $raw = $database->option('cron');
        $decoded = $raw === null ? ['status' => 'ok', 'value' => []] : SiteDatabase::decode($raw);
        if ($decoded['status'] !== 'ok' || !is_array($decoded['value'])) {
            return new CheckResult('overdue_cron', 'unknown', null, 'The scheduled task list could not be read.');
        }
        $count = 0;
        $oldestTime = null;
        $oldestHook = '';
        foreach ($decoded['value'] as $timestamp => $hooks) {
            if (!is_int($timestamp) || !is_array($hooks) || $now - $timestamp <= self::OVERDUE_SECONDS) {
                continue;
            }
            $count += count($hooks);
            if ($oldestTime === null || $timestamp < $oldestTime) {
                $oldestTime = $timestamp;
                $oldestHook = (string) array_key_first($hooks);
            }
        }
        if ($count === 0) {
            return new CheckResult('overdue_cron', 'ok', ['count' => 0, 'oldestHook' => ''], 'Scheduled tasks run on time.');
        }
        return new CheckResult('overdue_cron', 'warning', ['count' => $count, 'oldestHook' => $oldestHook], $count . ' scheduled tasks are more than 1 hour late. Visit the site to start them, or ask your host to run its task scheduler.');
    }
}
