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

function test_edd_payment_mapper_blocks_cross_environment_settlement_and_is_idempotent()
{
    // Sandbox payment while active mode is live -> never complete, record _paymos_env_mismatch + 1 note.
    paymos_edd_reset_test_state();
    $GLOBALS['paymos_edd_options']['edd_settings']['paymos_mode'] = 'live';
    $paymentId = 4320;
    $GLOBALS['paymos_edd_payments'][$paymentId] = array(
        'id' => $paymentId,
        'price' => '100.00',
        'currency' => 'USD',
        'status' => 'pending',
        'gateway' => 'paymos',
    );
    $GLOBALS['paymos_edd_payment_meta'][$paymentId] = array(
        '_paymos_environment' => 'sandbox',
        '_paymos_invoice_amount' => '100.00',
        '_paymos_invoice_currency' => 'USD',
    );

    $paidEvent = array(
        'event_id' => 'evt_pm_sbx_live_1',
        'event_type' => 'invoice.paid',
        'data' => array(
            'invoice_id' => 'inv_pm_4320',
            'status' => 'paid',
            'is_test' => true,
            'order' => array('amount' => '100.00', 'currency' => 'USD'),
        ),
    );

    $mapper = new PaymentMapper();
    $mapper->apply($paymentId, $paidEvent);
    $mapper->apply($paymentId, $paidEvent);

    assertSameValue('pending', edd_get_payment_status($paymentId), 'PaymentMapper must NEVER complete sandbox payment when active mode is live.');
    assertSameValue(0, $GLOBALS['paymos_edd_completion_count'], 'Completion count must stay 0 on environment mismatch.');
    assertSameValue('yes', edd_get_payment_meta($paymentId, '_paymos_env_mismatch', true), 'Meta must flag _paymos_env_mismatch=yes.');
    $notes = $GLOBALS['paymos_edd_payment_notes'][$paymentId] ?? array();
    assertSameValue(1, count($notes), 'Repeated mismatch delivery must keep a single note.');
    assertContainsValue('sandbox', $notes[0], 'Mismatch note must identify sandbox.');
    assertContainsValue('live', $notes[0], 'Mismatch note must identify live.');

    // Missing _paymos_environment in live mode also fails closed.
    $unboundId = 4321;
    $GLOBALS['paymos_edd_payments'][$unboundId] = array(
        'id' => $unboundId,
        'price' => '100.00',
        'currency' => 'USD',
        'status' => 'pending',
        'gateway' => 'paymos',
    );
    $GLOBALS['paymos_edd_payment_meta'][$unboundId] = array(
        '_paymos_invoice_amount' => '100.00',
        '_paymos_invoice_currency' => 'USD',
    );
    $mapper->apply($unboundId, array(
        'event_id' => 'evt_pm_unbound',
        'event_type' => 'invoice.paid',
        'data' => array(
            'invoice_id' => 'inv_pm_4321',
            'status' => 'paid',
            'order' => array('amount' => '100.00', 'currency' => 'USD'),
        ),
    ));
    assertSameValue('pending', edd_get_payment_status($unboundId), 'Missing environment in live mode must fail closed.');
    assertSameValue(0, $GLOBALS['paymos_edd_completion_count'], 'Missing environment in live mode must never complete.');

    // Cross-env non-paid event must not mutate status or add notes.
    $npId = 4322;
    $GLOBALS['paymos_edd_payments'][$npId] = array(
        'id' => $npId,
        'price' => '100.00',
        'currency' => 'USD',
        'status' => 'pending',
        'gateway' => 'paymos',
    );
    $GLOBALS['paymos_edd_payment_meta'][$npId] = array('_paymos_environment' => 'sandbox');
    $mapper->apply($npId, array(
        'event_id' => 'evt_pm_np',
        'event_type' => 'invoice.cancelled',
        'data' => array('invoice_id' => 'inv_pm_4322', 'status' => 'cancelled', 'is_test' => true),
    ));
    assertSameValue('pending', edd_get_payment_status($npId), 'Cross-env cancelled event must not mark payment abandoned.');
    assertSameValue(array(), $GLOBALS['paymos_edd_payment_notes'][$npId] ?? array(), 'Cross-env non-paid event must not add notes.');

    // Live payment while active mode is sandbox -> held pending with mismatch note.
    paymos_edd_reset_test_state();
    $GLOBALS['paymos_edd_options']['edd_settings']['paymos_mode'] = 'sandbox';
    $liveId = 4323;
    $GLOBALS['paymos_edd_payments'][$liveId] = array(
        'id' => $liveId,
        'price' => '100.00',
        'currency' => 'USD',
        'status' => 'pending',
        'gateway' => 'paymos',
    );
    $GLOBALS['paymos_edd_payment_meta'][$liveId] = array(
        '_paymos_environment' => 'live',
        '_paymos_invoice_amount' => '100.00',
        '_paymos_invoice_currency' => 'USD',
    );
    $mapper->apply($liveId, array(
        'event_id' => 'evt_pm_live_sbx',
        'event_type' => 'invoice.paid',
        'data' => array(
            'invoice_id' => 'inv_pm_4323',
            'status' => 'paid',
            'is_test' => false,
            'order' => array('amount' => '100.00', 'currency' => 'USD'),
        ),
    ));
    assertSameValue('pending', edd_get_payment_status($liveId), 'Live payment must not auto-complete while active mode is sandbox.');
    assertSameValue(0, $GLOBALS['paymos_edd_completion_count'], 'Completion count must stay 0 for live-in-sandbox.');
    assertSameValue('yes', edd_get_payment_meta($liveId, '_paymos_env_mismatch', true), 'Live-in-sandbox must set _paymos_env_mismatch=yes.');
    assertSameValue(1, count($GLOBALS['paymos_edd_payment_notes'][$liveId] ?? array()), 'Live-in-sandbox must add one review note.');
}
