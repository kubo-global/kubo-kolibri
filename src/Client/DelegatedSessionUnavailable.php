<?php

namespace KuboKolibri\Client;

/**
 * Kolibri gave no session for the learner. The reason is the plugin's own error
 * id (see kolibri-plugin/README.md), or one of the constants below when the
 * plugin itself did not answer.
 */
class DelegatedSessionUnavailable extends \RuntimeException
{
    public const NOT_INSTALLED = 'NOT_INSTALLED';
    public const UNREACHABLE = 'UNREACHABLE';
    public const UNEXPECTED_ANSWER = 'UNEXPECTED_ANSWER';
    public const NOT_A_LEARNER = 'TARGET_IS_NOT_A_LEARNER';

    public function __construct(public readonly string $reason, ?\Throwable $previous = null)
    {
        parent::__construct("No delegated Kolibri session: {$reason}", 0, $previous);
    }
}
