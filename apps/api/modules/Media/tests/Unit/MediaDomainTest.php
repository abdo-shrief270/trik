<?php

declare(strict_types=1);

use Modules\Media\Application\Exceptions\ScannerUnavailable;
use Modules\Media\Domain\ContentTypes;
use Modules\Media\Domain\FileName;
use Modules\Media\Domain\MediaKind;
use Modules\Media\Infrastructure\Scanners\ClamAvScanner;

it('cleans file names and forces the extension of what the bytes are', function (string $given, string $ext, string $expected): void {
    expect(FileName::sanitise($given, $ext))->toBe($expected);
})->with([
    'path traversal' => ['../../etc/passwd', 'txt', 'passwd.txt'],
    'windows path' => ['C:\\Users\\a\\invoice.pdf', 'pdf', 'invoice.pdf'],
    'right-to-left override' => ["photo\u{202E}gpj.exe", 'png', 'photogpj.png'],
    'double extension' => ['invoice.pdf.exe', 'pdf', 'invoice.pdf.pdf'],
    'reserved characters' => ['a<b>:c|d?.png', 'png', 'a_b__c_d_.png'],
    'empty' => ['', 'jpg', 'file.jpg'],
    'only dots' => ['...', 'jpg', 'file.jpg'],
    'arabic' => ['فاتورة الطلب.pdf', 'pdf', 'فاتورة الطلب.pdf'],
    'invalid utf-8' => ["bad\xC3\x28name.png", 'png', 'bad_(name.png'],
]);

it('keeps names short', function (): void {
    expect(mb_strlen(FileName::sanitise(str_repeat('ب', 400).'.pdf', 'pdf')))->toBe(FileName::MAX_BASE + 4);
});

it('maps sniffed types to WhatsApp kinds', function (): void {
    expect(ContentTypes::kindFor('image/png'))->toBe(MediaKind::Image)
        ->and(ContentTypes::kindFor('image/webp'))->toBe(MediaKind::Sticker) // WhatsApp images are JPEG or PNG
        ->and(ContentTypes::kindFor('image/webp', MediaKind::Image))->toBeNull()
        ->and(ContentTypes::kindFor('application/pdf'))->toBe(MediaKind::Document)
        ->and(ContentTypes::kindFor('application/pdf', MediaKind::Image))->toBeNull()
        ->and(ContentTypes::kindFor('video/mp4', MediaKind::Document))->toBe(MediaKind::Document)
        ->and(ContentTypes::kindFor('text/html', MediaKind::Document))->toBeNull()
        ->and(ContentTypes::kindFor('image/svg+xml'))->toBeNull()
        ->and(ContentTypes::kindFor('application/x-dosexec', MediaKind::Document))->toBeNull()
        ->and(ContentTypes::normalise('video/webm', 'v.webm', MediaKind::Audio))->toBe('audio/webm')
        ->and(ContentTypes::normalise('application/zip', 'sheet.xlsx'))->toBe('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')
        ->and(ContentTypes::normalise('application/zip', 'archive.zip'))->toBe('application/zip')
        ->and(ContentTypes::kindFor('application/zip'))->toBeNull()
        ->and(ContentTypes::normalise('audio/x-m4a; charset=binary'))->toBe('audio/mp4');
});

it('caps each kind at WhatsApp\'s limit', function (): void {
    expect(MediaKind::Image->whatsAppMaxBytes())->toBe(5 * 1024 * 1024)
        ->and(MediaKind::Video->whatsAppMaxBytes())->toBe(16 * 1024 * 1024)
        ->and(MediaKind::Audio->whatsAppMaxBytes())->toBe(16 * 1024 * 1024)
        ->and(MediaKind::Document->whatsAppMaxBytes())->toBe(100 * 1024 * 1024)
        ->and(MediaKind::Sticker->whatsAppMaxBytes())->toBe(500 * 1024);
});

/** A fake clamd on the other end of a socket pair: reads the INSTREAM, answers $reply. */
function clamd(string $reply, ?string &$received = null): ClamAvScanner
{
    return new ClamAvScanner(['timeout' => 2, 'chunk_bytes' => 1024], function () use ($reply, &$received) {
        [$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        fwrite($server, $reply); // buffered: read by the client after it has sent the stream
        stream_set_blocking($server, false);
        register_shutdown_function(function () use ($server, &$received): void {
            $received = (string) stream_get_contents($server);
        });
        $GLOBALS['clamd_server'] = $server;

        return $client;
    });
}

it('speaks clamd INSTREAM and reads its verdict', function (): void {
    $path = (string) tempnam(sys_get_temp_dir(), 'scan');
    file_put_contents($path, str_repeat('a', 2500));

    expect(clamd("stream: OK\0")->scan($path)->infected)->toBeFalse();
    $sent = (string) stream_get_contents($GLOBALS['clamd_server']);
    expect($sent)->toStartWith("zINSTREAM\0".pack('N', 1024))
        ->toEndWith(pack('N', 452).str_repeat('a', 452).pack('N', 0))
        ->and(strlen($sent))->toBe(10 + 3 * 4 + 2500 + 4);

    $infected = clamd("stream: Eicar-Test-Signature FOUND\0")->scan($path);
    expect($infected->infected)->toBeTrue()->and($infected->signature)->toBe('Eicar-Test-Signature');

    expect(fn () => clamd("INSTREAM size limit exceeded. ERROR\0")->scan($path))->toThrow(ScannerUnavailable::class);
    @unlink($path);
});

it('reports an unreachable clamd as unavailable (retried), never as clean', function (): void {
    $scanner = new ClamAvScanner(['socket' => '/nonexistent/clamd.sock', 'timeout' => 1]);
    $path = (string) tempnam(sys_get_temp_dir(), 'scan');
    file_put_contents($path, 'x');
    expect(fn () => $scanner->scan($path))->toThrow(ScannerUnavailable::class);
    @unlink($path);
});
