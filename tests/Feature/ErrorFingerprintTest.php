<?php

namespace Tests\Feature;

use App\Services\ErrorReporter;
use RuntimeException;
use Tests\TestCase;

/**
 * Two reports of the same fault must land in the same group.
 *
 * This is the one property the whole error screen rests on, and it has now
 * been broken twice by the same mistake wearing different clothes: something
 * that changes on every occurrence leaking into the fingerprint.
 *
 *   December, the SQL tail. Laravel appends the failing query to a
 *   QueryException. A server out of connections refuses whichever statement
 *   was in flight, so the query said who was unlucky, not what was wrong.
 *   14,500 new groups in a day, the storm guard disabled — because it holds
 *   events back per fingerprint — and error_groups at 564 MB of a 620 MB
 *   database.
 *
 *   December, the PayPal body. Every PayPal response carries a debug_id that
 *   is unique per request, and the subscription id rides in the path. Same
 *   fault, new group, every single time.
 *
 * The second one had a quieter cost: RESOLVING AN ERROR STOPPED MEANING
 * ANYTHING. A recurrence cannot reopen a group it never joins — it files a
 * new one — so the screen's "came back" counter read zero while the same
 * error came back weekly, and the resolved list filled with duplicates of
 * three PayPal failures.
 */
class ErrorFingerprintTest extends TestCase
{
    private function reporter(): ErrorReporter
    {
        return app(ErrorReporter::class);
    }

    /**
     * Built on ONE line on purpose.
     *
     * The fingerprint includes the frame the exception came from, which is
     * right — the same class thrown from two places is two bugs. So the test
     * has to hold the frame still to say anything about the message.
     */
    private function thrownHere(string $message): RuntimeException
    {
        return new RuntimeException($message);
    }

    private function paypalFailure(string $subscription, string $debugId): RuntimeException
    {
        return $this->thrownHere("PayPal GET /v1/billing/subscriptions/{$subscription}/transactions failed [404] RESOURCE_NOT_FOUND: The specified resource does not exist. → (body) [INVALID_RESOURCE_ID] {\"debug_id\":\"{$debugId}\"}");
    }

    /**
     * Different subscription, different debug_id, same bug, one group.
     *
     * Before the fix this produced two fingerprints for two reasons at once:
     * the id in the path survived every rule — it is not a uuid, not
     * hexadecimal, not a bare number — and the debug_id in the body changed
     * on every call.
     */
    public function test_the_same_paypal_failure_fingerprints_the_same_whatever_the_ids(): void
    {
        $a = $this->paypalFailure('I-TJHUMCCN1U3F', 'a3f91c2e4b7d8');
        $b = $this->paypalFailure('I-47X0ALDBXE2W', 'ff02aa91b3c45');

        $this->assertSame(
            $this->reporter()->fingerprint($a),
            $this->reporter()->fingerprint($b),
            'Two reports of one fault are filing two groups, so resolving either one means nothing.',
        );
    }

    /** And the same one twice, which is what "came back" depends on. */
    public function test_the_very_same_failure_reported_twice_is_one_group(): void
    {
        $this->assertSame(
            $this->reporter()->fingerprint($this->paypalFailure('I-TJHUMCCN1U3F', 'aaaa1111bbbb2')),
            $this->reporter()->fingerprint($this->paypalFailure('I-TJHUMCCN1U3F', 'cccc3333dddd4')),
        );
    }

    /**
     * The mirror image, and the reason this cannot just mask everything.
     *
     * Grouping is only useful while it still separates. A normalisation
     * aggressive enough to merge two genuinely different faults would make
     * the screen quiet and useless, which is worse than noisy and useless.
     */
    public function test_genuinely_different_faults_stay_apart(): void
    {
        $paypal = $this->paypalFailure('I-TJHUMCCN1U3F', 'a3f91c2e4b7d8');
        $other = $this->thrownHere('Storage disk “r2” has no usable credentials, so downloads/x.mp3 cannot be served.');

        $this->assertNotSame(
            $this->reporter()->fingerprint($paypal),
            $this->reporter()->fingerprint($other),
        );
    }

    /**
     * The December fault, kept under test.
     *
     * A database out of connections refuses whichever query was in flight.
     * One problem, one group — not one per statement.
     */
    public function test_a_connection_failure_groups_by_the_fault_not_by_the_query(): void
    {
        $a = $this->thrownHere("SQLSTATE[HY000] [1203] User oxrhbvwz_dbelo already has more than 'max_user_connections' active connections (Connection: mysql, SQL: select * from `sounds` where `slug` = 'thunder')");
        $b = $this->thrownHere("SQLSTATE[HY000] [1203] User oxrhbvwz_dbelo already has more than 'max_user_connections' active connections (Connection: mysql, SQL: select count(*) as aggregate from `downloads`)");

        $this->assertSame(
            $this->reporter()->fingerprint($a),
            $this->reporter()->fingerprint($b),
        );
    }
}
