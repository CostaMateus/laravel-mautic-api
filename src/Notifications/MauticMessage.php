<?php

namespace CostaMateus\Mautic\Notifications;

use CostaMateus\Mautic\Exceptions\ConfigurationException;

final readonly class MauticMessage
{
    /** @param array<string, string> $tokens */
    public function __construct(
        public string $connection,
        public int $emailId,
        public int $contactId,
        #[\SensitiveParameter] public array $tokens = [],
    ) {
        if (trim($connection) === '' || $emailId < 1 || $contactId < 1) {
            throw new ConfigurationException('A Mautic notification requires a named connection and positive email and contact IDs.');
        }

        foreach ($tokens as $name => $value) {
            if (!is_string($name) || preg_match('/^\{[^{}\p{Cc}]+\}$/uD', $name) !== 1 || !is_string($value)) {
                throw new ConfigurationException('Mautic notification tokens require braced names and string values.');
            }
        }
    }
}
