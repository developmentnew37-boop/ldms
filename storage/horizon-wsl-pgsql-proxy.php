<?php

/**
 * Forward WSL Postgres traffic to the local Windows Postgres listener.
 *
 * Horizon workers in WSL cannot use 127.0.0.1 to reach Windows Postgres, and
 * inbound port 5432 is blocked. This proxy listens only on the WSL adapter and
 * connects to Postgres over localhost so existing pg_hba localhost rules apply.
 *
 * Non-blocking writes may accept only part of the data, so unsent bytes stay
 * buffered until the destination socket can take them.
 */
$listenHost = $argv[1] ?? '172.19.224.1';
$listenPort = (int) ($argv[2] ?? 15432);
$targetHost = $argv[3] ?? '127.0.0.1';
$targetPort = (int) ($argv[4] ?? 5432);

const PROXY_READ_BYTES = 65536;
const PROXY_MAX_BUFFER_BYTES = 1048576;

// Windows lets a second process bind the same port, so hold a lock per port.
$instanceLock = fopen(sys_get_temp_dir().DIRECTORY_SEPARATOR."horizon-wsl-pgsql-proxy-{$listenPort}.lock", 'c');

if ($instanceLock === false || ! flock($instanceLock, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "Another proxy is already running on port {$listenPort}.\n");
    exit(1);
}

$server = stream_socket_server("tcp://{$listenHost}:{$listenPort}", $errno, $error);

if ($server === false) {
    fwrite(STDERR, "Unable to listen on {$listenHost}:{$listenPort}: {$error}\n");
    exit(1);
}

stream_set_blocking($server, false);

/**
 * Each socket maps to its peer and the bytes still waiting to be written to it.
 *
 * @var array<int, array{stream: resource, peer: int, pending: string, closed: bool}> $sockets
 */
$sockets = [];

/**
 * @param  array<int, array{stream: resource, peer: int, pending: string, closed: bool}>  $sockets
 */
function proxyClosePair(array &$sockets, int $id): void
{
    if (! isset($sockets[$id])) {
        return;
    }

    foreach ([$id, $sockets[$id]['peer']] as $side) {
        if (isset($sockets[$side])) {
            fclose($sockets[$side]['stream']);
            unset($sockets[$side]);
        }
    }
}

/**
 * @param  array<int, array{stream: resource, peer: int, pending: string, closed: bool}>  $sockets
 */
function proxyFlush(array &$sockets, int $id): void
{
    $pending = $sockets[$id]['pending'];

    if ($pending === '') {
        return;
    }

    $written = @fwrite($sockets[$id]['stream'], $pending);

    if ($written === false) {
        proxyClosePair($sockets, $id);

        return;
    }

    $sockets[$id]['pending'] = $written >= strlen($pending) ? '' : (string) substr($pending, $written);
}

fwrite(STDOUT, "Proxying {$listenHost}:{$listenPort} -> {$targetHost}:{$targetPort}\n");

while (true) {
    $read = [$server];
    $write = [];

    foreach ($sockets as $id => $socket) {
        if (! $socket['closed'] && strlen($sockets[$socket['peer']]['pending']) < PROXY_MAX_BUFFER_BYTES) {
            $read[] = $socket['stream'];
        }

        if ($socket['pending'] !== '') {
            $write[] = $socket['stream'];
        }
    }

    if ($write === []) {
        $write = null;
    }

    $except = null;

    if (@stream_select($read, $write, $except, 5) === false) {
        usleep(10000);

        continue;
    }

    foreach ($write ?? [] as $stream) {
        $id = get_resource_id($stream);

        if (isset($sockets[$id])) {
            proxyFlush($sockets, $id);
        }
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $client = @stream_socket_accept($server, 0);

            if (! is_resource($client)) {
                continue;
            }

            $upstream = @stream_socket_client("tcp://{$targetHost}:{$targetPort}", $connectErrno, $connectError, 5);

            if ($upstream === false) {
                fclose($client);

                continue;
            }

            $clientId = get_resource_id($client);
            $upstreamId = get_resource_id($upstream);

            foreach ([[$clientId, $client, $upstreamId], [$upstreamId, $upstream, $clientId]] as [$id, $side, $peer]) {
                stream_set_blocking($side, false);
                stream_set_read_buffer($side, 0);
                stream_set_write_buffer($side, 0);
                $sockets[$id] = ['stream' => $side, 'peer' => $peer, 'pending' => '', 'closed' => false];
            }

            continue;
        }

        $id = get_resource_id($stream);

        if (! isset($sockets[$id])) {
            continue;
        }

        $peer = $sockets[$id]['peer'];
        $data = @fread($stream, PROXY_READ_BYTES);

        if ($data === false) {
            proxyClosePair($sockets, $id);

            continue;
        }

        if ($data !== '') {
            $sockets[$peer]['pending'] .= $data;
            proxyFlush($sockets, $peer);
        }

        if (isset($sockets[$id]) && feof($stream)) {
            $sockets[$id]['closed'] = true;
        }
    }

    foreach ($sockets as $id => $socket) {
        if (isset($sockets[$id]) && $socket['closed'] && $sockets[$socket['peer']]['pending'] === '') {
            proxyClosePair($sockets, $id);
        }
    }
}
