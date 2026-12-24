<?php

namespace CostaMateus\Mautic\Http;

use CostaMateus\Mautic\Exceptions\FileTransferException;
use CostaMateus\Mautic\Exceptions\UploadReadException;
use CostaMateus\Mautic\Exceptions\UploadSizeExceededException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\MultipartStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/** @internal */
final class MultipartUpload
{
    private array $owned = [];
    private bool $complete = false;

    public function __construct(#[\SensitiveParameter] private readonly array $attachments,
        #[\SensitiveParameter] private readonly array $fields) {}

    public function recordedAttachments(): array
    {
        return array_map(static fn (array $part) => [
            'name' => $part[ 0 ], 'filename' => $part[ 2 ], 'contentType' => $part[ 3 ],
        ], $this->attachments);
    }

    public function recordedFields(): array { return $this->fields; }

    public function requestBody(int $limit): array
    {
        $parts = [];
        try {
            $this->fields($this->fields, $parts);
            foreach ($this->attachments as [ $name, $source, $filename, $type, $file ]) {
                $nativeNonSeekable = is_resource($source) && !stream_get_meta_data($source)[ 'seekable' ];
                if ($file) {
                    $handle = is_file($source) && is_readable($source) ? @fopen($source, 'rb') : false;
                    if ($handle === false) {
                        throw new FileTransferException('Cannot open the multipart source.');
                    }
                    $source = Utils::streamFor($handle);
                    $this->owned[] = $source;
                } elseif (is_string($source)) {
                    $source = Utils::streamFor($source);
                    $this->owned[] = $source;
                } elseif (is_resource($source)) {
                    $source = Utils::streamFor($source);
                    $this->owned[] = FnStream::decorate($source, [ 'close' => static fn () => $source->detach() ]);
                }
                if (!$source instanceof StreamInterface || !$source->isReadable()) {
                    throw new FileTransferException('The multipart source must be readable.');
                }
                $size = $nativeNonSeekable ? null : $source->getSize();
                try {
                    $remaining = $size === null ? null : $size - $source->tell();
                } catch (\RuntimeException) {
                    $remaining = null;
                }
                if ($remaining !== null && $remaining < 0) {
                    throw new FileTransferException('The multipart source cursor is beyond its end.');
                }
                $consumed = 0;
                $contents = FnStream::decorate($source, [
                    'getSize' => static fn () => $remaining,
                    'getMetadata' => static fn ($key = null) => $key === null ? [] : null,
                    'isSeekable' => static fn () => false,
                    'close' => static fn () => null,
                    'rewind' => static fn () => throw new UploadReadException('Multipart sources cannot be replayed.'),
                    'eof' => static function () use ($source, $remaining, &$consumed): bool {
                        $eof = $source->eof();
                        if ($eof && $remaining !== null && $consumed !== $remaining) {
                            throw new UploadReadException('The multipart source ended prematurely.');
                        }
                        return $eof;
                    },
                    'read' => static function (int $length) use ($source, $remaining, &$consumed): string {
                        try {
                            $bytes = $source->read($length);
                            $consumed += strlen($bytes);
                            $eof = $source->eof();
                        } catch (\Throwable) {
                            throw new UploadReadException('Cannot read the multipart source.');
                        }
                        if (($bytes === '' && !$eof) || ($remaining !== null
                            && ($consumed > $remaining || ($eof && $consumed !== $remaining)))) {
                            throw new UploadReadException('The multipart source changed or stopped producing data.');
                        }
                        return $bytes;
                    },
                ]);
                $parts[] = [
                    'name' => $name, 'contents' => $contents, 'filename' => $filename ?? 'blob',
                    'headers' => [ 'Content-Type' => $type ?? 'application/octet-stream' ],
                ];
                unset($consumed);
            }
            $multipart = new MultipartStream($parts);
            $expected = $multipart->getSize();
            $minimum = $expected;
            if ($minimum === null) {
                // Count the framing and every known part, even when another part has no size.
                foreach ($parts as &$part) {
                    if ($part[ 'contents' ] instanceof StreamInterface && $part[ 'contents' ]->getSize() === null) {
                        $part[ 'contents' ] = '';
                    }
                }
                unset($part);
                $minimum = (new MultipartStream($parts, $multipart->getBoundary()))->getSize();
            }
            if ($minimum > $limit) {
                throw new UploadSizeExceededException('Multipart body exceeds the upload limit.');
            }
            $sent = 0;
            $bounded = FnStream::decorate($multipart, [
                // Keep cURL on the streaming read path even for small bodies.
                'getSize' => static fn () => null,
                'isSeekable' => static fn () => false,
                'rewind' => static fn () => throw new UploadReadException('Multipart bodies cannot be replayed.'),
                'seek' => static fn () => throw new UploadReadException('Multipart bodies cannot be replayed.'),
                'getContents' => static fn () => throw new UploadReadException('Multipart bodies must be streamed.'),
                '__toString' => static fn () => throw new UploadReadException('Multipart bodies must be streamed.'),
                'read' => function (int $length) use ($multipart, $limit, $expected, &$sent): string {
                    $chunk = $multipart->read(min($length, $limit - $sent + 1));
                    $sent += strlen($chunk);
                    if ($sent > $limit || ($expected !== null && $sent > $expected)) {
                        throw new UploadSizeExceededException('Multipart body exceeds its allowed size.');
                    }
                    $this->complete = $multipart->eof();
                    if (($chunk === '' && !$this->complete) || ($this->complete && $expected !== null && $sent !== $expected)) {
                        throw new UploadReadException('Multipart source was interrupted.');
                    }
                    return $chunk;
                },
            ]);
            return [ $bounded, 'multipart/form-data; boundary='.$multipart->getBoundary() ];
        } catch (FileTransferException $error) {
            throw $error;
        } catch (\Throwable) {
            throw new FileTransferException('Cannot prepare the multipart body.');
        }
    }

    private function fields(#[\SensitiveParameter] array $fields, #[\SensitiveParameter] array &$parts, string $prefix = '', int $depth = 0): void
    {
        if ($depth > 32) {
            throw new FileTransferException('Multipart fields are recursive or too deeply nested.');
        }
        foreach ($fields as $key => $value) {
            self::validateName((string) $key);
            $name = $prefix === '' ? (string) $key : $prefix.'['.$key.']';
            if (is_array($value)) {
                $this->fields($value, $parts, $name, $depth + 1);
            } elseif (is_scalar($value) || $value === null) {
                $parts[] = [ 'name' => $name, 'contents' => (string) (is_bool($value) ? (int) $value : $value) ];
            } else {
                throw new FileTransferException('Multipart fields must contain scalars, null or arrays.');
            }
        }
    }

    public static function validateName(#[\SensitiveParameter] string $name): void
    {
        if ($name === '' || preg_match('~[\x00-\x1f\x7f"\\\\/]~', $name)) {
            throw new FileTransferException('Invalid multipart name or filename.');
        }
    }

    public function close(): void
    {
        foreach ($this->owned as $stream) {
            $stream->close();
        }
        $this->owned = [];
    }

    public function assertComplete(int $status, string $connection, string $endpoint, string $method): void
    {
        if ($status >= 200 && $status < 300 && !$this->complete) {
            throw UploadReadException::forOperation('The server ended the multipart upload before the body was sent.',
                $connection, $endpoint, $method, $status);
        }
    }
}
