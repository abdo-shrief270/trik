<?php

declare(strict_types=1);

namespace Modules\Media\Infrastructure\Scanners;

use Closure;
use Modules\Media\Application\Contracts\VirusScanner;
use Modules\Media\Application\Exceptions\ScannerUnavailable;
use Modules\Media\Domain\ScanResult;

/**
 * ClamAV's daemon (clamd) over a unix socket or TCP: INSTREAM, the file sent in length-prefixed chunks (the file never
 * needs to be readable by clamd). `stream: OK` is clean, `stream: <name> FOUND` infected; anything else (clamd down, a
 * timeout, the file over clamd's StreamMaxLength) is no verdict and the scan is retried.
 */
final class ClamAvScanner implements VirusScanner
{
    /**
     * @param  array{socket?: string|null, host?: string, port?: int, timeout?: int, chunk_bytes?: int}  $config
     * @param  (Closure(): resource)|null  $connect  for tests: returns the connected stream
     */
    public function __construct(private readonly array $config, private readonly ?Closure $connect = null) {}

    public function name(): string
    {
        return 'clamav';
    }

    public function scan(string $path): ScanResult
    {
        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new ScannerUnavailable('The file to scan can\'t be read.');
        }
        $socket = $this->connect();
        $timeout = max(1, (int) ($this->config['timeout'] ?? 30));
        stream_set_timeout($socket, $timeout);
        $chunk = max(1024, (int) ($this->config['chunk_bytes'] ?? 65536));

        try {
            $this->write($socket, "zINSTREAM\0");
            while (! feof($file)) {
                $data = fread($file, $chunk);
                if ($data === false || $data === '') {
                    break;
                }
                $this->write($socket, pack('N', strlen($data)).$data);
            }
            $this->write($socket, pack('N', 0));

            $reply = '';
            while (! feof($socket) && ! str_contains($reply, "\0")) {
                $part = fread($socket, 4096);
                if ($part === false || ($part === '' && stream_get_meta_data($socket)['timed_out'])) {
                    throw new ScannerUnavailable('ClamAV did not answer in time.');
                }
                $reply .= $part;
            }
        } finally {
            fclose($file);
            fclose($socket);
        }

        return self::parse(trim(explode("\0", $reply)[0]));
    }

    public static function parse(string $reply): ScanResult
    {
        if (preg_match('/^stream: OK$/', $reply) === 1) {
            return ScanResult::clean();
        }
        if (preg_match('/^stream: (.+) FOUND$/', $reply, $m) === 1) {
            return ScanResult::infected($m[1]);
        }

        throw new ScannerUnavailable('ClamAV gave no verdict: '.mb_substr($reply, 0, 200));
    }

    /** @return resource */
    private function connect()
    {
        if ($this->connect !== null) {
            return ($this->connect)();
        }
        $socket = $this->config['socket'] ?? null;
        $target = is_string($socket) && $socket !== ''
            ? 'unix://'.$socket
            : 'tcp://'.($this->config['host'] ?? '127.0.0.1').':'.(int) ($this->config['port'] ?? 3310);
        $stream = @stream_socket_client($target, $code, $message, max(1, (int) ($this->config['timeout'] ?? 30)));
        if ($stream === false) {
            throw new ScannerUnavailable("ClamAV is not reachable ({$code}).");
        }

        return $stream;
    }

    /** @param resource $socket */
    private function write($socket, string $data): void
    {
        $left = $data;
        while ($left !== '') {
            $written = @fwrite($socket, $left);
            if ($written === false || $written === 0) {
                throw new ScannerUnavailable('ClamAV closed the connection (the file may be over its StreamMaxLength).');
            }
            $left = substr($left, $written);
        }
    }
}
