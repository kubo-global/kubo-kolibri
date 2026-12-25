<?php

namespace KuboKolibri\Console;

use App\Models\User;
use Illuminate\Console\Command;
use KuboKolibri\Client\DelegatedSessionUnavailable;
use KuboKolibri\Client\KolibriClient;

/**
 * Tries the kolibri-delegated-session plugin for real: opens a session for one
 * pupil, asks Kolibri whose session it is, and signs it out again.
 */
class CheckSessionCommand extends Command
{
    /** No Kolibri user has this id, so NOT_FOUND means the plugin answered. */
    private const NOBODY = '00000000000000000000000000000000';

    protected $signature = 'kolibri:check-session';

    protected $description = 'Check that the delegated-session plugin is installed in Kolibri and working.';

    public function handle(KolibriClient $client): int
    {
        $pupilId = User::whereNotNull('kolibri_user_id')->value('kolibri_user_id');

        try {
            $session = $client->openDelegatedSession($pupilId ?? self::NOBODY);
        } catch (DelegatedSessionUnavailable $e) {
            if (!$pupilId && $e->reason === 'NOT_FOUND') {
                $this->info('The plugin is installed and accepts KUBO. No pupil has a Kolibri account yet, so no session was opened.');

                return $this->reportSwitch();
            }
            $this->error($this->explain($e->reason));

            return self::FAILURE;
        }

        $owner = $client->sessionUserId($session);
        $client->endSession($session);

        if ($owner !== $pupilId) {
            $this->error('Kolibri opened a session, but it does not belong to the pupil KUBO asked for. Do not use the plugin until this is solved.');

            return self::FAILURE;
        }
        $this->info('The plugin works: KUBO opened a session for one pupil and signed it out again.');

        return $this->reportSwitch();
    }

    private function reportSwitch(): int
    {
        if (config('kubo-kolibri.delegated_session')) {
            $this->line('KUBO uses it (KOLIBRI_DELEGATED_SESSION=true).');
        } else {
            $this->warn('KUBO does not use it yet: set KOLIBRI_DELEGATED_SESSION=true in .env.');
        }

        return self::SUCCESS;
    }

    private function explain(string $reason): string
    {
        return match ($reason) {
            DelegatedSessionUnavailable::NOT_INSTALLED => 'The plugin is not enabled in Kolibri, or Kolibri was not restarted after enabling it. See kolibri-plugin/README.md.',
            DelegatedSessionUnavailable::UNREACHABLE => 'Kolibri does not answer. Check that it is running and that KOLIBRI_URL is right.',
            'NOT_AUTHENTICATED' => 'KUBO is not signed in to Kolibri. Check KOLIBRI_USERNAME and KOLIBRI_PASSWORD, or run kolibri:reconcile.',
            'PERMISSION_DENIED' => 'The Kolibri account KUBO uses is not an admin of the facility. Run kolibri:reconcile.',
            'NOT_FOUND' => 'The plugin works, but Kolibri does not know the pupil KUBO asked for. KUBO and Kolibri may come from different backups.',
            DelegatedSessionUnavailable::NOT_A_LEARNER => 'The plugin works, but the account it was tried on has more rights in Kolibri than a learner, so it was refused.',
            default => "Kolibri gave an unexpected answer ({$reason}). See Kolibri's log.",
        };
    }
}
