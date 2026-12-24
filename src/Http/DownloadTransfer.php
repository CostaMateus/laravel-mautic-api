<?php

namespace CostaMateus\Mautic\Http;

use CostaMateus\Mautic\Exceptions\FileTransferException;
use CostaMateus\Mautic\Exceptions\DownloadPublicationException;
use CostaMateus\Mautic\Exceptions\InvalidArchiveException;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/** @internal */
final class DownloadTransfer
{
    private ?string $temporary = null;
    private ?StreamInterface $sink = null;
    private string $target;

    public function __construct(
        #[\SensitiveParameter] private readonly string $destination,
        private readonly bool $overwrite,
        private readonly bool $allowJson,
        private readonly bool $allowHtml,
        private readonly bool $validateZip,
        public readonly ?int $maxBytes,
    ) {}

    public function open(): StreamInterface
    {
        if ($this->validateZip && !extension_loaded('zip')) {
            throw new FileTransferException('ZIP validation requires ext-zip.');
        }
        if ($this->destination === '' || str_contains($this->destination, '://') || preg_match('/[\x00-\x1f\x7f]|[\/\\\\]$/D', $this->destination)
            || (PHP_OS_FAMILY === 'Windows' && str_starts_with(str_replace('\\', '/', $this->destination), '//'))) {
            throw new FileTransferException('Invalid download destination.');
        }
        $directory = realpath(dirname($this->destination));
        $name = basename($this->destination);
        if ($directory === false || !is_dir($directory) || !is_writable($directory) || in_array($name, [ '', '.', '..' ], true)
            || (PHP_OS_FAMILY === 'Windows' && (preg_match('/[. ]$/D', $name) || strpos($this->destination, ':', 2) !== false
                || preg_match('/^(?:CON|CONIN\$|CONOUT\$|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i', $name)))) {
            throw new FileTransferException('Invalid download directory or filename.');
        }
        $this->target = $directory.DIRECTORY_SEPARATOR.$name;
        $this->checkTarget();
        $temporary = $directory.DIRECTORY_SEPARATOR.'.mautic-'.bin2hex(random_bytes(16)).'.part';
        $file = @fopen($temporary, 'x+b');
        if ($file === false) {
            throw new FileTransferException('Cannot create a temporary download file.');
        }
        $this->temporary = $temporary;
        if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) {
            fclose($file);
            throw new FileTransferException('Cannot secure the temporary download file.');
        }
        return $this->sink = Utils::streamFor($file);
    }

    private function checkTarget(): void
    {
        clearstatcache(true, $this->target);
        if (is_link($this->target) || (file_exists($this->target) && (!$this->overwrite || !is_file($this->target)))) {
            throw new FileTransferException('The download destination is unavailable.');
        }
    }

    public function publish(#[\SensitiveParameter] ResponseInterface $response, string $connection, string $endpoint): MauticDownloadResponse
    {
        $metadata = new MauticHttpResponse($response->getStatusCode(), $connection, 'GET', $endpoint, '', $response->getHeaders());
        $media = strtolower(trim(explode(';', $metadata->contentType() ?? '')[ 0 ]));
        if (count($metadata->headerValues('Content-Type')) > 1 || str_contains($media, ',')
            || (!$this->allowJson && ($media === 'application/json' || str_ends_with($media, '+json')))
            || (!$this->allowHtml && $media === 'text/html') || $response->hasHeader('Content-Range')) {
            throw FileTransferException::forOperation('Unexpected download representation.', $connection, $endpoint, 'GET', 200);
        }
        $bytes = $this->sink->getSize();
        $response->getBody()->close();
        $this->sink->close();
        if ($bytes === null) {
            throw new FileTransferException('Cannot determine the download size.');
        }
        if ($this->validateZip) {
            $archive = new \ZipArchive();
            if (@$archive->open($this->temporary, \ZipArchive::CHECKCONS | \ZipArchive::RDONLY) !== true) {
                throw InvalidArchiveException::forOperation('Invalid ZIP archive.', $connection, $endpoint, 'GET', 200);
            }
            $archive->close();
        }
        $this->checkTarget();
        $published = $this->overwrite ? @rename($this->temporary, $this->target) : @link($this->temporary, $this->target);
        if (!$published) {
            throw DownloadPublicationException::forOperation('Cannot publish the download safely.', $connection, $endpoint, 'GET', 200);
        }
        if ($this->overwrite) {
            $this->temporary = null;
        }
        return new MauticDownloadResponse($metadata, $this->target, $bytes);
    }

    public function close(): void
    {
        $this->sink?->close();
        if ($this->temporary !== null && !@unlink($this->temporary)) {
            error_log('Mautic could not remove its temporary download file.');
        }
    }
}
