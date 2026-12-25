<?php

declare(strict_types=1);

namespace App\Services\ServerConsole;

use App\Models\Server;
use phpseclib4\Crypt\PublicKeyLoader;
use phpseclib4\Net\SSH2;
use RuntimeException;
use Throwable;

class ServerSshConnection
{
    public function connect(Server $server, int $timeout = 15): SSH2
    {
        $ssh = new SSH2((string) $server->ip, (int) ($server->ssh_port ?: 22), $timeout);
        $this->authenticate($ssh, $server);

        return $ssh;
    }

    public function authenticate(SSH2 $ssh, Server $server): void
    {
        $username = (string) ($server->ssh_username ?: 'root');
        $privateKey = trim((string) $server->ssh_private_key);
        $password = (string) $server->ssh_password;
        $authenticated = false;

        if ($privateKey !== '') {
            try {
                $authenticated = $ssh->login($username, PublicKeyLoader::load($privateKey));
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if (! $authenticated && $password !== '') {
            $authenticated = $ssh->login($username, $password);
        }

        if (! $authenticated) {
            throw new RuntimeException('Не удалось войти по SSH. Проверьте учётные данные сервера.');
        }
    }
}
