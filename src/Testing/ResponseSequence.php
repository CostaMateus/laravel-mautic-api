<?php

namespace CostaMateus\Mautic\Testing;

final class ResponseSequence
{
    /** @internal */
    public function __construct(#[\SensitiveParameter] public readonly array $responses)
    {
        foreach ($responses as $response) {
            if (!$response instanceof FakeResponse && !is_callable($response)) {
                throw new \InvalidArgumentException('Invalid Mautic fake sequence response.');
            }
        }
    }

    public function __debugInfo(): array { return [ 'count' => count($this->responses) ]; }
}
