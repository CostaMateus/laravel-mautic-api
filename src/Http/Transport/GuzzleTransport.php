<?php

namespace CostaMateus\Mautic\Http\Transport;

use CostaMateus\Mautic\Contracts\FileTransferTransportInterface;
use CostaMateus\Mautic\Exceptions\ResponseSizeExceededException;
use CostaMateus\Mautic\Exceptions\FileTransferException;
use CostaMateus\Mautic\Exceptions\DownloadWriteException;
use CostaMateus\Mautic\Http\TransportOptions;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

class GuzzleTransport implements FileTransferTransportInterface
{
    public function __construct(private readonly ?ClientInterface $client = null) {}

    /** @internal */
    public function supportsBoundedResponses(): bool
    {
        return $this->client === null && extension_loaded('curl') && function_exists('curl_init');
    }

    public function send(#[\SensitiveParameter] RequestInterface $request, #[\SensitiveParameter] TransportOptions $options): ResponseInterface
    {
        $arguments = array_filter([
            'connect_timeout' => $options->connectTimeout,
            'timeout' => $options->timeout,
            'allow_redirects' => $options->allowRedirects,
            'http_errors' => $options->httpErrors,
            'verify' => $options->verifyTls,
            'proxy' => $options->disableProxy ? '' : null,
        ], static fn (mixed $value): bool => $value !== null);
        if ($options->maxResponseBytes === null) {
            return ($this->client ?? new Client())->send($request, $arguments);
        }
        if (!$this->supportsBoundedResponses()) {
            throw new \InvalidArgumentException('Bounded Guzzle responses require the default cURL client.');
        }

        $limit = $options->maxResponseBytes;
        $body = $options->downloadSink ?? Utils::streamFor();
        $written = 0;
        $exceeded = false;
        $status = null;
        $arguments[ 'sink' ] = FnStream::decorate($body, [
            'write' => static function (string $chunk) use ($body, $limit, &$written, &$exceeded, &$status, $options): int {
                $ceiling = $status === 200 ? $limit : min($limit, $options->downloadErrorBytes ?? $limit);
                if (strlen($chunk) > $ceiling - $written) {
                    $exceeded = true;
                    return 0;
                }
                try {
                    $count = $body->write($chunk);
                } catch (\Throwable) {
                    throw new DownloadWriteException('Cannot write the response stream.');
                }
                if ($count !== strlen($chunk)) {
                    throw new DownloadWriteException('Cannot write the response stream.');
                }
                $written += $count;
                return $count;
            },
        ]);
        $arguments[ 'decode_content' ] = true;
        $arguments[ 'expect' ] = false;
        // Guzzle's cURL handler can otherwise replay failed rewinds internally.
        $arguments[ '_err_message' ] = 'Automatic rewind attempts are disabled for bounded requests.';
        $arguments[ 'on_headers' ] = static function (ResponseInterface $response) use ($request, $options, $limit, &$status, &$exceeded): void {
            $status = $response->getStatusCode();
            $length = $response->getHeaderLine('Content-Length');
            $ceiling = $status === 200 ? $limit : min($limit, $options->downloadErrorBytes ?? $limit);
            if ($request->getMethod() !== 'HEAD' && !in_array($status, [ 204, 205, 304 ], true)
                && !$response->hasHeader('Content-Encoding') && ctype_digit($length) && (float) $length > $ceiling) {
                $exceeded = true;
                throw new ResponseSizeExceededException('Mautic response exceeded its size limit.', $status);
            }
        };
        try {
            // cURL writes decoded chunks to the sink during transfer.
            return (new Client([ 'handler' => HandlerStack::create(new CurlHandler()) ]))->send($request, $arguments);
        } catch (\Throwable $error) {
            $body->close();
            if ($exceeded) {
                throw new ResponseSizeExceededException('Mautic response exceeded its size limit.', $status ?? 0);
            }
            if ($error instanceof FileTransferException || $error->getPrevious() instanceof FileTransferException) {
                $failure = $error instanceof FileTransferException ? $error : $error->getPrevious();
                throw $failure::forOperation($failure->getMessage(), '', '', $request->getMethod(), $status);
            }
            throw $error;
        }
    }
}
