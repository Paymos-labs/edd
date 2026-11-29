<?php

declare(strict_types=1);

use PaymosEasyDigitalDownloads\PaymentMapper;

// An underpaid invoice and a reorg rollback share one action but not one meaning:
// only the first is something the customer can resolve by sending more. Reporting
// both as "confirming" hid that from the merchant — see
// .claude/memory/catalog/plugins/live-cms-test-log.md, finding L-7.

function test_edd_payment_mapper_names_the_shortfall_on_an_underpaid_invoice()
{
    paymos_edd_reset_test_state();
    $paymentId = 4242;
    $GLOBALS['paymos_edd_payments'][$paymentId] = array('id'=>$paymentId, 'status'=>'pending', 'gateway'=>'paymos');

    (new PaymentMapper())->apply($paymentId, array(
        'event_type' => 'invoice.underpaid_waiting',
        'data' => array(
            'status' => 'underpaid_waiting',
            'payment' => array('currency' => 'USDT', 'paid' => '4.94', 'remaining' => '7.41'),
        ),
    ));

    $note = implode(' ', $GLOBALS['paymos_edd_payment_notes'][$paymentId] ?? array());
    assertTrueValue(strpos($note, '7.41') !== false, 'The outstanding amount must be named in the payment note.');
    assertTrueValue(strpos($note, 'USDT') !== false, 'The token must be named in the payment note.');
    assertTrueValue(
        stripos($note, 'confirming') === false,
        'An underpaid invoice must not be reported as a payment that is confirming.'
    );
}

function test_edd_payment_mapper_reports_a_rolled_back_payment_without_inventing_a_shortfall()
{
    paymos_edd_reset_test_state();
    $paymentId = 4243;
    $GLOBALS['paymos_edd_payments'][$paymentId] = array('id'=>$paymentId, 'status'=>'pending', 'gateway'=>'paymos');

    (new PaymentMapper())->apply($paymentId, array(
        'event_type' => 'invoice.awaiting_payment',
        'data' => array('status' => 'awaiting_payment', 'payment' => array('currency' => 'USDT', 'remaining' => '0')),
    ));

    $note = implode(' ', $GLOBALS['paymos_edd_payment_notes'][$paymentId] ?? array());
    assertTrueValue(
        stripos($note, 'outstanding') === false,
        'A reorg rollback must not tell the merchant the customer still owes money.'
    );
}

function test_edd_payment_mapper_still_reports_a_confirming_payment_as_confirming()
{
    paymos_edd_reset_test_state();
    $paymentId = 4244;
    $GLOBALS['paymos_edd_payments'][$paymentId] = array('id'=>$paymentId, 'status'=>'pending', 'gateway'=>'paymos');

    (new PaymentMapper())->apply($paymentId, array(
        'event_type' => 'invoice.confirming',
        'data' => array('status' => 'confirming'),
    ));

    $note = implode(' ', $GLOBALS['paymos_edd_payment_notes'][$paymentId] ?? array());
    assertTrueValue(stripos($note, 'confirming') !== false, 'A confirming payment must still say so.');
}

function test_edd_payment_mapper_ignores_a_stale_event_after_a_failed_invoice()
{
    // BUG-135: the invoice already ended underpaid (payment failed). A delayed
    // underpaid_waiting for the same invoice must not reopen it as pending.
    paymos_edd_reset_test_state();
    $paymentId = edd_insert_payment(array('price' => '100.00', 'currency' => 'USD', 'status' => 'failed', 'gateway' => 'paymos'));
    edd_update_payment_meta($paymentId, '_paymos_last_status', 'underpaid');

    (new PaymentMapper())->apply($paymentId, array(
        'event_id' => 'evt_stale',
        'event_type' => 'invoice.underpaid_waiting',
        'data' => array(
            'status' => 'underpaid_waiting',
            'payment' => array('currency' => 'USDT', 'paid' => '60', 'remaining' => '40'),
        ),
    ));

    assertSameValue('failed', edd_get_payment_status($paymentId), 'a stale event after a final status must not move the payment.');
    assertSameValue('underpaid', edd_get_payment_meta($paymentId, '_paymos_last_status', true), 'the final status must stay recorded.');
}

function test_edd_payment_mapper_handles_same_status_noop_on_pending_orders()
{
    // Real EDD 3.7.3 edd_update_order_status() returns false when old_status === new_status.
    foreach (array(
        array('invoice.confirming', 'confirming', array()),
        array('invoice.underpaid_waiting', 'underpaid_waiting', array('currency' => 'USDT', 'paid' => '40', 'remaining' => '60')),
        array('invoice.awaiting_payment', 'awaiting_payment', array('currency' => 'USDT', 'remaining' => '0')),
    ) as $index => $case) {
        paymos_edd_reset_test_state();
        $paymentId = 4300 + $index;
        $GLOBALS['paymos_edd_payments'][$paymentId] = array('id' => $paymentId, 'status' => 'pending', 'gateway' => 'paymos');

        assertSameValue(false, edd_update_order_status($paymentId, 'pending'), 'Fixture must mirror EDD 3.7.3 returning false on same-status transition.');

        (new PaymentMapper())->apply($paymentId, array(
            'event_id' => 'evt_noop_' . $index,
            'event_type' => $case[0],
            'data' => array(
                'status' => $case[1],
                'payment' => $case[2],
            ),
        ));

        assertSameValue('pending', edd_get_payment_status($paymentId), $case[0] . ': payment remains pending without throwing.');
        assertSameValue($case[1], edd_get_payment_meta($paymentId, '_paymos_applied_status', true), $case[0] . ': applied status is recorded.');
        assertSameValue(1, count($GLOBALS['paymos_edd_payment_notes'][$paymentId] ?? array()), $case[0] . ': payment note is recorded.');
    }

    // Already-complete ('publish') payment also short-circuits cleanly on updateStatus('complete').
    paymos_edd_reset_test_state();
    $GLOBALS['paymos_edd_payments'][4310] = array('id' => 4310, 'status' => 'publish', 'gateway' => 'paymos');
    assertSameValue(false, edd_update_order_status(4310, 'complete'), 'Fixture mirrors EDD 3.7.3 false return for complete->complete.');
    PaymosEasyDigitalDownloads\PaymentRepository::updateStatus(4310, 'complete');
    assertSameValue('publish', edd_get_payment_status(4310), 'updateStatus short-circuits when status already matches.');
}
