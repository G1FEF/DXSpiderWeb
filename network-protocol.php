<?php

declare(strict_types=1);

const DX_SOFTWARE_NAMES = ['DXSP' => 'DXSpider', 'CLX' => 'CLX', 'DXNT' => 'DXNet',
    'AR-C' => 'AR-Cluster', 'AK1A' => 'AK1A', 'CCCL' => 'CC Cluster',
    'GOCL' => 'GoCluster', 'PYCL' => 'pyCluster'];
const DX_CALL_PATTERN = '[A-Z0-9]{2,10}(?:-[0-9]{1,2})?';

function dxCallsign(string $value): bool
{
    return preg_match('/\A' . DX_CALL_PATTERN . '\z/', $value) === 1
        && preg_match('/[A-Z]/', $value) === 1
        && preg_match('/[0-9]/', explode('-', $value, 2)[0]) === 1;
}

final class DxEndpointUnreachable extends RuntimeException
{
}

/** A DXSpider user session with bounded reads and basic Telnet option negotiation. */
final class DxSpiderSession
{
    private $socket;
    private string $prompt;
    private string $buffer = '';
    private string $telnetTail = '';

    public function __construct(string $node, array $endpoint, string $defaultLogin)
    {
        $host = $endpoint['host'];
        $port = $endpoint['port'] ?? 7300;
        $login = $endpoint['login'] ?? $defaultLogin;
        $address = str_contains($host, ':') ? "[$host]" : $host;
        $socket = @stream_socket_client("tcp://$address:$port", $error, $message, 3);
        if ($socket === false) {
            // Connection refused, network/host unreachable or timed out on Linux and BSD.
            if (in_array($error, [51, 60, 61, 65, 101, 110, 111, 113], true)) {
                throw new DxEndpointUnreachable($message);
            }
            throw new RuntimeException('Connection could not be checked: ' . $message);
        }

        $this->socket = $socket;
        stream_set_timeout($socket, 6);
        $this->prompt = '/^' . preg_quote($login, '/') . ' de ' . preg_quote($node, '/')
            . ' [^\n]* dxspider >[ \t]*$/mi';
        try {
            $this->readUntil('/(?:^|\n)login:[ \t]*/i', 'the login prompt');
            $this->send($login . "\r\n");
            $this->readUntil(
                $this->prompt,
                "the first DXSpider prompt after sending $login",
                static function (string $response) use ($login, $node): void {
                    if (preg_match('/^[ \t]*password:[ \t]*$/mi', $response)) {
                        throw new RuntimeException("DXSpider requested a Telnet password for $login.");
                    }
                    $callsign = DX_CALL_PATTERN;
                    if (preg_match("/^($callsign) de ($callsign) [^\n]* dxspider >[ \t]*$/mi", $response, $prompt)) {
                        throw new RuntimeException("DXSpider returned the prompt for {$prompt[1]} on {$prompt[2]}, expected $login on $node.");
                    }
                }
            );
        } catch (Throwable $problem) {
            fclose($socket);
            throw $problem;
        }
    }

    public function command(string $command): string
    {
        $this->send($command . "\r\n");
        return $this->readUntil($this->prompt, "the DXSpider prompt after `$command`");
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            @fwrite($this->socket, "bye\r\n");
            fclose($this->socket);
        }
    }

    private function send(string $data): void
    {
        if (@fwrite($this->socket, $data) !== strlen($data)) {
            throw new RuntimeException('Could not write to the cluster session.');
        }
    }

    private function readUntil(string $pattern, string $expected, ?callable $checkResponse = null): string
    {
        $deadline = hrtime(true) + 6_000_000_000;
        while (true) {
            if (preg_match($pattern, $this->buffer, $match, PREG_OFFSET_CAPTURE)) {
                [$marker, $offset] = $match[0];
                $body = substr($this->buffer, 0, $offset);
                $this->buffer = substr($this->buffer, $offset + strlen($marker));
                return $body;
            }
            if ($checkResponse !== null) {
                $checkResponse($this->buffer);
            }
            if (strlen($this->buffer) > 2_000_000 || hrtime(true) >= $deadline) {
                throw new RuntimeException("Cluster response exceeded the size or time limit while waiting for $expected.");
            }
            $chunk = @fread($this->socket, 8192);
            if ($chunk === false || $chunk === '') {
                $reason = match (true) {
                    stream_get_meta_data($this->socket)['timed_out'] => 'Cluster response timed out',
                    feof($this->socket) => 'Cluster closed the connection',
                    default => 'Could not read the cluster response',
                };
                throw new RuntimeException("$reason while waiting for $expected.");
            }
            $this->buffer .= str_replace(["\r", "\0"], '', $this->telnetText($chunk));
        }
    }

    private function telnetText(string $chunk): string
    {
        $wire = $this->telnetTail . $chunk;
        $this->telnetTail = '';
        $text = '';
        $start = 0;
        while (($index = strpos($wire, "\xFF", $start)) !== false) {
            $text .= substr($wire, $start, $index - $start);
            if (!isset($wire[$index + 1])) {
                $this->telnetTail = substr($wire, $index);
                return $text;
            }
            $command = ord($wire[$index + 1]);
            if ($command >= 251 && $command <= 254) {
                if (!isset($wire[$index + 2])) {
                    $this->telnetTail = substr($wire, $index);
                    return $text;
                }
                if ($command === 251 || $command === 253) {
                    $this->send("\xFF" . ($command === 251 ? "\xFE" : "\xFC") . $wire[$index + 2]);
                }
                $start = $index + 3;
            } elseif ($command === 250) {
                $end = strpos($wire, "\xFF\xF0", $index + 2);
                if ($end === false) {
                    $this->telnetTail = substr($wire, $index);
                    if (strlen($this->telnetTail) > 4096) {
                        throw new RuntimeException('Oversized Telnet subnegotiation.');
                    }
                    return $text;
                }
                $start = $end + 2;
            } else {
                if ($command === 255) {
                    $text .= "\xFF";
                }
                $start = $index + 2;
            }
        }
        return $text . substr($wire, $start);
    }
}

/** Return node calls and aggregate user counts. Discard all user callsigns. */
function parseDxRoutes(string $response, string $observer): array
{
    $routes = [];
    $node = null;
    $header = false;
    foreach (explode("\n", $response) as $line) {
        if (preg_match('/^Node\s+Callsigns\s*$/i', trim($line))) {
            $header = true;
            continue;
        }
        if (!$header || trim($line) === '' || preg_match('/^(?:DX de |WWV de |WCY de |To ALL |Announce )/i', $line)) {
            continue;
        }
        $column = trim(substr($line, 0, 12));
        $users = trim(substr($line, 12));
        if ($column !== '') {
            $node = trim($column, '()?');
            if (!dxCallsign($node)) {
                $node = null;
                continue;
            }
            $routes[$node] = null;
        }
        if ($node === null || $users === '') {
            continue;
        }
        if (preg_match('/^\(([0-9]+) users?\)$/i', $users, $count)) {
            $routes[$node] = (int) $count[1];
            continue;
        }
        $calls = preg_split('/\s+/', $users);
        foreach ($calls as $call) {
            if (dxCallsign(trim($call, '()?'))) {
                $routes[$node] = ($routes[$node] ?? 0) + 1;
            }
        }
    }
    if (!$header || !array_key_exists($observer, $routes)) {
        throw new RuntimeException('Unrecognised or incomplete show/configuration all response.');
    }
    return $routes;
}

/** Local link measurements only. Truncate columns before peer addresses. */
function parseDxLinks(string $response): array
{
    $links = [];
    foreach (explode("\n", $response) as $line) {
        $call = trim(substr($line, 0, 10));
        $software = trim(substr($line, 11, 4));
        if (!dxCallsign($call) || !isset(DX_SOFTWARE_NAMES[$software])) {
            continue;
        }
        $uptime = trim(substr($line, 33, 13));
        $rtt = trim(substr($line, 46, 7));
        $links[$call] = [
            'software' => $software,
            'uptime' => preg_match('/^(?:[0-9]+[dhms] ?)+$/', $uptime) ? $uptime : null,
            'rtt_seconds' => is_numeric($rtt) ? (float) $rtt : null,
        ];
    }
    return $links;
}

/** The first user count in show/cluster is local to the queried node. */
function parseDxLocalUsers(string $response): ?int
{
    if (!preg_match('/^Nodes:\s*[0-9]+\s*\/\s*[0-9]+\s+Users\s+\[Loc\/Clr\]:\s*([0-9]+)\s*\/\s*[0-9]+\b/m', $response, $count)) {
        return null;
    }
    return (int) $count[1];
}

function parseDxVersion(string $response): string
{
    if (!preg_match('/^DXSpider v([0-9]+(?:\.[0-9]+)+) \(build ([0-9]+)\b/im', $response, $version)) {
        throw new RuntimeException('The endpoint did not return a DXSpider version.');
    }
    return "v{$version[1]} build {$version[2]}";
}

/** A routing sort of Spider can also identify a PC9X-compatible peer. */
function reportedDxSoftware(string $code, ?string $version, ?string $build): ?array
{
    if ($code === 'DXSP') {
        // AR-Cluster 6.6 advertises its release in PC92K. Its legacy 5499
        // identity appears as 1.99, which does not identify a software family.
        if ($version !== null && preg_match('/\A6\.6(?:\.[0-9]+)*\z/', $version)) {
            $code = 'AR-C';
        } elseif ($version === null && $build !== null) {
            return ['software' => null, 'version' => 'build ' . $build];
        } elseif ($version === null || !preg_match('/\A1\.5[0-7](?:\.[0-9]+)*\z/', $version)) {
            return null;
        }
    }

    if ($version !== null) {
        if ($code === 'DXSP') {
            $version = 'v' . $version;
        }
        if ($build !== null) {
            $version .= ' build ' . $build;
        }
    }
    return ['software' => DX_SOFTWARE_NAMES[$code], 'version' => $version];
}

/** A null response means the optional node-side command is unavailable. */
function parseDxWebNodes(string $response): ?array
{
    if (!preg_match('/^DXSPIDER-NODE-SOFTWARE 1\n(.*?)^END DXSPIDER-NODE-SOFTWARE$/ms', $response, $report)) {
        return null;
    }

    $nodes = [];
    foreach (explode("\n", $report[1]) as $line) {
        if (!preg_match('/^(' . DX_CALL_PATTERN . ') ([A-Z0-9-]+) (-|[0-9]+(?:-[0-9]+)?(?:\.[0-9]+)+) (-|[1-9][0-9]*)$/', $line, $match)
            || !isset(DX_SOFTWARE_NAMES[$match[2]]) || !dxCallsign($match[1])) {
            continue;
        }
        $reported = reportedDxSoftware($match[2], $match[3] === '-' ? null : $match[3], $match[4] === '-' ? null : $match[4]);
        if ($reported !== null) {
            $nodes[$match[1]] = $reported;
        }
    }
    return $nodes;
}

/** Read the optional PC92K counts appended to the software report. */
function parseDxWebNodeUsers(string $response): array
{
    if (!preg_match('/^DXSPIDER-NODE-USERS 1\n(.*?)^END DXSPIDER-NODE-USERS$/ms', $response, $report)) {
        return [];
    }

    $nodes = [];
    foreach (explode("\n", $report[1]) as $line) {
        if (preg_match('/^(' . DX_CALL_PATTERN . ') (0|[1-9][0-9]{0,8}) ([1-9][0-9]{0,10})$/D', $line, $match)
            && dxCallsign($match[1])) {
            $nodes[$match[1]] = ['count' => (int) $match[2], 'seen' => (int) $match[3]];
        }
    }
    return $nodes;
}

/** Read software data advertised to an observer that permits show/node. */
function parseDxNodeSoftware(string $response): array
{
    $nodes = [];
    foreach (explode("\n", $response) as $line) {
        if (preg_match('/^(' . DX_CALL_PATTERN . ')\s+(Spider|Clx|DXNet|ARClus|CCClus|AK1A|GoCluster|pyCluster)(?:\s+(\d[0-9.\-]*)(?:\s+build:\s*(\d+))?)?\s*$/i', $line, $match)
            && dxCallsign(strtoupper($match[1]))) {
            $code = match (strtolower($match[2])) {
                'spider' => 'DXSP',
                'arclus' => 'AR-C',
                'ccclus' => 'CCCL',
                'clx' => 'CLX',
                'dxnet' => 'DXNT',
                'gocluster' => 'GOCL',
                'pycluster' => 'PYCL',
                default => 'AK1A',
            };
            $reported = reportedDxSoftware($code, ($match[3] ?? '') ?: null, $match[4] ?? null);
            if ($reported !== null) {
                $nodes[strtoupper($match[1])] = $reported;
            }
        }
    }
    return $nodes;
}
