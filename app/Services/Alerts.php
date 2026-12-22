<?php

namespace App\Services;

use App\Models\Claim;
use App\Models\ErrorGroup;
use App\Support\Email;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The two things worth interrupting somebody for.
 *
 * Both are immediate, and both were chosen because their value is gone by
 * tomorrow: a backup that stopped running is discovered on the day you need
 * it, and a copyright claim has a clock on it in most of the places this
 * site will be read.
 *
 * Errors arrive in two shapes, and the split is the whole point.
 *
 * A NEW error group goes into a once-a-day summary, never on its own. One
 * email per event is how a person trains themselves to filter the folder
 * these arrive in, and then the one that mattered is filtered along with
 * the rest. December proved the arithmetic: a broken fingerprint made
 * 14,500 new groups in a day, which with per-event mail is 14,500 emails
 * sent by the very incident you needed to hear about.
 *
 * A REGRESSION is immediate. It is rare by construction — only a group
 * somebody closed by hand can come back — and it carries the one fact that
 * staring at the screen cannot give you: the fix did not work.
 *
 * Abuse signals and sounds waiting in the queue are still deliberately NOT
 * here, for the original reason: worth a look once a day, not an
 * interruption.
 *
 * NOTHING IN THIS CLASS THROWS. An alert that can break the operation it is
 * reporting on turns a failed backup into a failed backup command, and a
 * copyright claim into a form the complainant could not submit. The failure
 * goes to the log, where a missing alert can still be traced.
 */
class Alerts
{
    /**
     * Not more than one backup alert a day.
     *
     * The check runs hourly. Without this the same broken backup would send
     * twenty-four identical emails before anybody woke up, and the
     * twenty-fifth would be filtered along with the rest.
     */
    private const BACKUP_COOLDOWN_KEY = 'alerts.backup.sent';

    public function backupFailed(string $reason): void
    {
        if (! Email::flag('alert_backup')) {
            return;
        }

        $this->send(
            'Backup failed',
            "The database backup did not complete.\n\n{$reason}",
            route('admin.backups'),
            'Open Backups',
        );
    }

    /**
     * Nothing has been backed up for too long.
     *
     * Deliberately separate from backupFailed(): a command that crashes and
     * a command that silently never runs look identical from the outside,
     * and the second one is the more common. Only this check catches it.
     */
    public function backupOverdue(int $hours): void
    {
        if (! Email::flag('alert_backup')) {
            return;
        }

        if (Cache::get(self::BACKUP_COOLDOWN_KEY)) {
            return;
        }

        $sent = $this->send(
            'No recent database backup',
            "The newest copy of the database is {$hours} hours old.\n\n"
            .'Either the hourly command is not running, or it has been failing quietly. '
            .'Nothing is lost yet — but nothing new is being protected either.',
            route('admin.backups'),
            'Open Backups',
        );

        if ($sent) {
            Cache::put(self::BACKUP_COOLDOWN_KEY, true, now()->addDay());
        }
    }

    /**
     * Somebody has asked for a sound to be taken down.
     */
    public function claimReceived(Claim $claim): void
    {
        if (! Email::flag('alert_claim')) {
            return;
        }

        $subject = trim((string) ($claim->work_title ?? $claim->subject_label ?? '')) ?: 'a sound';
        $from = trim((string) ($claim->claimant_name ?? $claim->name ?? '')) ?: 'somebody';

        $this->send(
            'New copyright claim',
            "{$from} has asked for {$subject} to be taken down.\n\n"
            .'Claims usually carry a deadline to respond. This one is waiting in the panel.',
            route('admin.claims'),
            'Open Claims',
        );
    }

    /**
     * A group somebody resolved has started happening again.
     *
     * No cooldown and no cap, on purpose. A regression can only occur once
     * per group per decision — the group reopens on the first recurrence,
     * and it cannot regress again until a person closes it a second time.
     * The rate limit is the human in the loop, which is a better one than
     * any number this class could pick.
     */
    public function errorRegressed(ErrorGroup $group): void
    {
        if (! Email::flag('alert_error_regression')) {
            return;
        }

        $where = $group->location() ?? 'somewhere in the application';

        $this->send(
            'An error you resolved has come back',
            "{$group->shortClass()} at {$where}\n\n"
            .$group->shortMessage()."\n\n"
            .'You marked this one resolved. It just happened again, so the fix did not hold. '
            .'It has reopened in the panel with a Came back badge.',
            route('admin.errors'),
            'Open the error log',
        );
    }

    /**
     * What turned up today, in one message.
     *
     * Sends NOTHING on a quiet day. A daily "all clear" is the email people
     * filter first, and once it is filtered the one that says something is
     * filtered with it. Silence here means nothing new — the mail path
     * itself is proven by the test button on the settings screen and by the
     * backup-overdue alert, which fires precisely when nothing is arriving.
     *
     * @param  Collection<int, ErrorGroup>  $groups
     * @return bool whether a message went out
     */
    public function errorDigest(Collection $groups, int $openTotal): bool
    {
        if (! Email::flag('alert_error_digest') || $groups->isEmpty()) {
            return false;
        }

        $lines = $groups->take(10)->map(function (ErrorGroup $g) {
            $where = $g->location() ?? 'unknown location';

            return "• {$g->shortClass()} ({$g->count}×) — {$where}\n  ".$g->shortMessage();
        })->implode("\n\n");

        $more = $groups->count() > 10
            ? "\n\n…and ".($groups->count() - 10).' more.'
            : '';

        $body = $groups->count() === 1
            ? "One problem appeared for the first time today.\n\n"
            : "{$groups->count()} problems appeared for the first time today.\n\n";

        return $this->send(
            'New errors today',
            $body.$lines.$more."\n\n{$openTotal} open in total.",
            route('admin.errors'),
            'Open the error log',
        );
    }

    /* ═══════════════════════════ Sending ═══════════════════════════ */

    /**
     * @return bool whether it actually went out
     */
    private function send(string $subject, string $body, string $url, string $action): bool
    {
        try {
            $to = Email::alertRecipient();

            if (! $to) {
                Log::warning('Alert not sent: no admin email is set', ['subject' => $subject]);

                return false;
            }

            Mail::send('mail.alert', [
                'heading' => $subject,
                'body' => $body,
                'url' => $url,
                'action' => $action,
            ], function ($message) use ($to, $subject) {
                $message->to($to)->subject('['.config('app.name').'] '.$subject);
            });

            return true;
        } catch (Throwable $e) {
            Log::error('Alert could not be sent', [
                'subject' => $subject,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
