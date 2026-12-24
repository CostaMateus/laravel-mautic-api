<?php
namespace CostaMateus\Mautic\Resources;

use CostaMateus\Mautic\Exceptions\EmailSendException;
use CostaMateus\Mautic\Responses\MauticResponse;

final class Emails extends Resource
{
    protected const NAME = 'emails';
    protected const ENTITY = 'email';

    public function sendToContact(int $emailId, int $contactId, #[\SensitiveParameter] array $tokens = []): MauticResponse
    {
        return $this->observe('POST', function () use ($emailId, $contactId, $tokens): MauticResponse {
            $path = 'emails/'.$this->id($emailId).'/contact/'.$this->id($contactId).'/send';
            $operation = 'sendToContact';
            [ $raw, $status ] = $this->exchange($operation, 'POST', $path, $tokens === [] ? null : [ 'tokens' => $tokens ], [ 200 ]);
            $failed = $raw[ 'failed' ] ?? null;
            if (($raw[ 'success' ] ?? null) === false || (is_array($failed) && $failed !== []) || (is_string($failed) && $failed !== '')) {
                throw EmailSendException::forOperation('Mautic reported that the email could not be sent.', $this->connection, static::NAME, $operation, $status);
            }
            if (($raw[ 'success' ] ?? null) !== true || (array_key_exists('failed', $raw) && $raw[ 'failed' ] !== [])) {
                throw $this->invalid($operation, $status);
            }

            return $this->response($raw, $raw, $status, $operation);
        });
    }
}
