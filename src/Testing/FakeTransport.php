<?php

namespace CostaMateus\Mautic\Testing;

use Closure;
use CostaMateus\Mautic\Contracts\FileTransferTransportInterface;
use CostaMateus\Mautic\Exceptions\DownloadWriteException;
use CostaMateus\Mautic\Exceptions\ResponseSizeExceededException;
use CostaMateus\Mautic\Exceptions\UploadReadException;
use CostaMateus\Mautic\Http\TransportOptions;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** @internal */
final class FakeTransport implements FileTransferTransportInterface
{
    public function __construct(private readonly Closure $respond, private readonly bool $multipart) {}

    public function send(#[\SensitiveParameter] RequestInterface $request, TransportOptions $options): ResponseInterface
    {
        if ($this->multipart) {
            $stream = $request->getBody();
            while (!$stream->eof()) {
                if ($stream->read(8192) === '' && !$stream->eof()) {
                    throw new UploadReadException('Simulated upload stream made no progress.');
                }
            }
        }
        $response = ($this->respond)($request);
        $stream = $response->getBody();
        $status = $response->getStatusCode();
        $sink = $status === 200 ? $options->downloadSink : null;
        $limit = min($options->maxResponseBytes ?? PHP_INT_MAX,
            $options->downloadSink !== null && $sink === null ? ($options->downloadErrorBytes ?? PHP_INT_MAX) : PHP_INT_MAX);
        if ($sink === null && ($request->getMethod() === 'HEAD' || in_array($status, [ 204, 205 ], true))) {
            return $response;
        }
        if ($sink === null && $stream->getSize() !== null) {
            if ($stream->getSize() > $limit) {
                $stream->close();
                throw ResponseSizeExceededException::forOperation('Simulated response exceeded its size limit.', '', '', '', $status);
            }
            return $response;
        }
        $bytes = 0;
        try {
            while (!$stream->eof()) {
                $chunk = $stream->read(min(8192, $limit - $bytes + 1));
                if ($chunk === '' && !$stream->eof()) {
                    throw DownloadWriteException::forOperation('Simulated download stream made no progress.', '', '', '', $status);
                }
                $bytes += strlen($chunk);
                if ($bytes > $limit) {
                    throw ResponseSizeExceededException::forOperation('Simulated response exceeded its size limit.', '', '', '', $status);
                }
                if ($sink !== null) {
                    try {
                        $written = $sink->write($chunk);
                    } catch (\Throwable) {
                        $written = 0;
                    }
                    if ($written !== strlen($chunk)) {
                        throw DownloadWriteException::forOperation('Cannot write simulated download.', '', '', '', $status);
                    }
                }
            }
        } finally {
            $stream->close();
        }
        return $response->withBody(\GuzzleHttp\Psr7\Utils::streamFor(''));
    }
}
