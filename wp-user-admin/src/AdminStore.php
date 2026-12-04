<?php

class AdminStore
{
    public const GUARD = "<?php exit; ?>\n";

    private const INVITE_LIFETIME = 48 * 3600;
    public const INVALID_INVITE = 'This invitation is not valid. Ask an administrator for a new one.';

    private string $folder;
    private string $file;

    public function __construct(string $dataFolder)
    {
        $this->folder = $dataFolder;
        $this->file = $dataFolder . '/admins.php';
    }

    public function isSetUp(): bool
    {
        return is_file($this->file);
    }

    public function admins(): array
    {
        return $this->isSetUp() ? $this->read()['admins'] : [];
    }

    public function find(string $id): ?array
    {
        foreach ($this->admins() as $admin) {
            if ($admin['id'] === $id) {
                return $admin;
            }
        }
        return null;
    }

    public function findByCredentialId(string $credentialId): ?array
    {
        foreach ($this->admins() as $admin) {
            if ($admin['credential_id'] === $credentialId) {
                return $admin;
            }
        }
        return null;
    }

    public function addFirstAdmin(array $admin): void
    {
        $admin['name'] = $this->validName($admin['name']);
        $this->write(function (array $data) use ($admin) {
            if ($this->isSetUp()) {
                throw new PasskeyException('An administrator already exists. Sign in to add more administrators.');
            }
            $data['admins'][] = $admin;
            return $data;
        });
    }

    public function createInvite(string $actorId, string $name, int $now): string
    {
        $name = $this->validName($name);
        $code = bin2hex(random_bytes(16));
        $this->write(function (array $data) use ($actorId, $name, $now, $code) {
            $this->requireAdmin($data, $actorId);
            $this->requireFreeName($data, $name);
            $data['invites'][] = [
                'id' => bin2hex(random_bytes(8)),
                'created_by' => $actorId,
                'hash' => hash('sha256', $code),
                'name' => $name,
                'expires_at' => $now + self::INVITE_LIFETIME,
            ];
            return $data;
        }, $now);
        return $code;
    }

    public function freeName(string $name): string
    {
        $name = $this->validName($name);
        $this->requireFreeName($this->read(), $name);
        return $name;
    }

    public function invites(int $now): array
    {
        if (!$this->isSetUp()) {
            return [];
        }
        $open = array_filter($this->read()['invites'], fn (array $invite) => $invite['expires_at'] >= $now);
        return array_values(array_map(fn (array $invite) => $this->publicInvite($invite), $open));
    }

    public function findInvite(string $code, int $now): ?array
    {
        if (!$this->isSetUp()) {
            return null;
        }
        $data = $this->read();
        $index = $this->inviteIndex($data, $code, $now);
        return $index === null ? null : $this->publicInvite($data['invites'][$index]);
    }

    public function addFromInvite(string $code, array $admin, int $now): string
    {
        $name = '';
        $this->write(function (array $data) use ($code, $admin, $now, &$name) {
            $index = $this->inviteIndex($data, $code, $now);
            if ($index === null) {
                throw new PasskeyException(self::INVALID_INVITE);
            }
            foreach ($data['admins'] as $existing) {
                if ($existing['credential_id'] === $admin['credential_id']) {
                    throw new PasskeyException('This passkey is already registered for an administrator.');
                }
            }
            $name = $data['invites'][$index]['name'];
            $admin['name'] = $name;
            $data['admins'][] = $admin;
            array_splice($data['invites'], $index, 1);
            return $data;
        }, $now);
        return $name;
    }

    public function cancelInvite(string $actorId, string $inviteId): string
    {
        $name = '';
        $this->write(function (array $data) use ($actorId, $inviteId, &$name) {
            $this->requireAdmin($data, $actorId);
            foreach ($data['invites'] as $index => $invite) {
                if ($invite['id'] === $inviteId) {
                    $name = $invite['name'];
                    array_splice($data['invites'], $index, 1);
                    return $data;
                }
            }
            throw new PasskeyException('This invitation no longer exists.');
        });
        return $name;
    }

    public function removeAdmin(string $actorId, string $targetId): string
    {
        $name = '';
        $this->write(function (array $data) use ($actorId, $targetId, &$name) {
            $this->requireAdmin($data, $actorId);
            if ($actorId === $targetId) {
                throw new PasskeyException('You cannot remove yourself.');
            }
            foreach ($data['admins'] as $index => $admin) {
                if ($admin['id'] === $targetId) {
                    $name = $admin['name'];
                    array_splice($data['admins'], $index, 1);
                    $data['invites'] = array_values(array_filter($data['invites'], fn (array $invite) => ($invite['created_by'] ?? null) !== $targetId));
                    return $data;
                }
            }
            throw new PasskeyException('This administrator no longer exists.');
        });
        return $name;
    }

    public function updateCounter(string $id, int $counter): void
    {
        $this->write(function (array $data) use ($id, $counter) {
            $this->requireAdmin($data, $id);
            foreach ($data['admins'] as $index => $admin) {
                if ($admin['id'] === $id) {
                    $data['admins'][$index]['counter'] = $counter;
                }
            }
            return $data;
        });
    }

    private function read(): array
    {
        $contents = file_get_contents($this->file);
        $data = $contents !== false && strpos($contents, self::GUARD) === 0
            ? json_decode(substr($contents, strlen(self::GUARD)), true)
            : null;
        if (!is_array($data) || !is_array($data['admins'] ?? null) || !is_array($data['invites'] ?? null) || $data['admins'] === []) {
            throw new PasskeyException('The administrator file data/admins.php is empty or damaged. Restore it from a backup, or delete it to set up again.');
        }
        return $data;
    }

    private function write(callable $change, ?int $now = null): void
    {
        if (!is_dir($this->folder) && !@mkdir($this->folder, 0700, true) && !is_dir($this->folder)) {
            throw new PasskeyException('The data folder could not be created. Check the folder permissions.');
        }
        $lockPath = $this->folder . '/admins.lock';
        $lock = @fopen($lockPath, 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new PasskeyException('The administrator file is locked and could not be changed. Try again.');
        }
        try {
            chmod($lockPath, 0600);
            $data = $this->isSetUp() ? $this->read() : ['admins' => [], 'invites' => []];
            if ($now !== null) {
                $data['invites'] = array_values(array_filter($data['invites'], fn (array $invite) => $invite['expires_at'] >= $now));
            }
            $data = $change($data);
            $this->save($data);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function save(array $data): void
    {
        $temporaryPath = tempnam($this->folder, 'admins');
        if ($temporaryPath === false) {
            throw new PasskeyException('The administrator file could not be written. Check the folder permissions.');
        }
        chmod($temporaryPath, 0600);
        $json = json_encode($data);
        if (file_put_contents($temporaryPath, self::GUARD . $json) !== strlen(self::GUARD . $json) || !rename($temporaryPath, $this->file)) {
            @unlink($temporaryPath);
            throw new PasskeyException('The administrator file could not be written. Check the folder permissions.');
        }
    }

    private function requireAdmin(array $data, string $id): void
    {
        foreach ($data['admins'] as $admin) {
            if ($admin['id'] === $id) {
                return;
            }
        }
        throw new PasskeyException('Your administrator account no longer exists.');
    }

    private function requireFreeName(array $data, string $name): void
    {
        $taken = array_merge(array_column($data['admins'], 'name'), array_column($data['invites'], 'name'));
        foreach ($taken as $existing) {
            if (strtolower($existing) === strtolower($name)) {
                throw new PasskeyException('An administrator or invitation with this name already exists.');
            }
        }
    }

    public function validName(string $name): string
    {
        $name = trim($name);
        $length = preg_match_all('/./su', $name);
        if ($length === false || preg_match('/\p{Cc}/u', $name) === 1 || $length < 1 || $length > 60) {
            throw new PasskeyException('Enter a name of 1 to 60 characters without control characters.');
        }
        return $name;
    }

    private function inviteIndex(array $data, string $code, int $now): ?int
    {
        $hash = hash('sha256', $code);
        foreach ($data['invites'] as $index => $invite) {
            if ($invite['hash'] === $hash && $invite['expires_at'] >= $now) {
                return $index;
            }
        }
        return null;
    }

    private function publicInvite(array $invite): array
    {
        return ['id' => $invite['id'], 'name' => $invite['name'], 'expires_at' => $invite['expires_at']];
    }
}
