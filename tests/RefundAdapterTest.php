<?php

declare(strict_types=1);

require_once __DIR__ . '/fixtures/refund-service.php';

function test_edd_refund_preview_without_server_summary_never_invents_remaining_cash()
{
    list($adapter) = edd_refund_harness();
    $method = new ReflectionMethod($adapter, 'invoiceSummary');
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    foreach (array('paid', 'paid_over') as $status) {
        $invoice = array('status' => $status, 'order' => array('amount' => '100'),
            'payment' => array('paid' => '120', 'currency' => 'USDT', 'network' => 'TRON'));
        $summary = $method->invoke($adapter, $invoice);
        assertSameValue(null, $summary['full_refund_amount'], 'Gross does not prove the remaining full refund after completed refunds.');
        assertSameValue(null, $summary['overpayment_refund_amount'], 'Gross must never be displayed as remaining overpayment.');
    }
    $server = array('full_refund_amount' => '100', 'overpayment_refund_amount' => '0', 'can_refund_overpayment' => false);
    assertSameValue($server, $method->invoke($adapter, array('refund_summary' => $server)), 'Fresh server summary remains authoritative after an earlier overpayment refund.');
}

function test_edd_refund_preview_without_summary_disables_an_already_completed_overpayment()
{
    foreach (array('local', 'external') as $origin) {
        list($adapter, $store, $transport) = edd_refund_harness();
        $transport->omitSummary = true;
        assertSameValue(true, $adapter->summary('100')['can_refund_overpayment'], 'A paid-over invoice initially offers an overpayment request.');
        if ($origin === 'local') {
            $intent = $adapter->request('100', 'overpayment', 'summary_over_token1');
            $transport->refunds[$intent->withdrawalId()]['status'] = 'completed';
            $adapter->reconcile($intent->operationId());
            assertSameValue('20', $store->getIntent($intent->operationId())->observation()->principalDecimal(), 'Verified completed overpayment is twenty of gross120 and expected100.');
        } else {
            $wire = edd_refund_wire('wdl_summary_external', 'overpayment', 'dashboard_refund', 'completed');
            $transport->refunds[$wire['withdrawal_id']] = $wire;
            $adapter->callback($wire, 'sandbox');
        }
        $summary = $adapter->summary('100');
        assertSameValue(false, $summary['can_refund_overpayment'], 'Known completed ' . $origin . ' overpayment cannot be offered a second time without a fresh server remainder.');
        assertSameValue(true, $summary['can_refund_full'], 'A completed overpayment does not prevent refunding the original paid order.');
        assertSameValue(null, $summary['full_refund_amount'], 'The remaining full cash amount is still calculated by Paymos.');
        assertSameValue(null, $summary['overpayment_refund_amount'], 'No unsupported remaining amount is invented.');
    }
}

function edd_refund_expect_failure(callable $action, $reason)
{
    try { $action(); } catch (Throwable $error) { assertContainsValue($reason, $error->getMessage(), 'The action must fail for its actual guard.'); return; }
    throw new RuntimeException('Expected failure: ' . $reason);
}

function edd_refund_posts($transport)
{
    return array_values(array_filter($transport->requests, static function ($request) { return $request[0] === 'POST'; }));
}

function test_edd_refund_overpayment_durable_intent_only_creates_cash_note_on_verified_completion()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $intent = $adapter->request('100', 'overpayment', 'overpayment_token_01');
    assertSameValue('created', $intent->cashState(), 'A successful create remains pending.');
    assertSameValue(0, count(edd_get_order_refunds(100)), 'Pending creates no native refund.');
    assertSameValue(array(), $GLOBALS['paymos_edd_payment_notes'], 'Pending creates no completion note.');
    assertSameValue(array('invoice_id', 'mode', 'external_order_id'), array_keys(json_decode(edd_refund_posts($transport)[0][2], true)), 'The API has no native amount/address input.');
    $transport->refunds[$intent->withdrawalId()]['status'] = 'completed';
    $adapter->callback($transport->refunds[$intent->withdrawalId()], 'sandbox');
    $adapter->reconcile($intent->operationId());
    assertSameValue('publish', edd_get_payment_status(100), 'Overpayment keeps the paid order status.');
    assertSameValue(100.0, edd_get_order_total(100), 'Overpayment leaves native total intact.');
    assertSameValue(0, count(edd_get_order_refunds(100)), 'Overpayment creates no EDD refund.');
    assertSameValue(1, count($GLOBALS['paymos_edd_payment_notes'][100]), 'A real native cash note is created once.');
    assertSameValue(array(), EDD\Emails\Registry::$mail, 'Overpayment sends no full-refund mail.');
    assertSameValue('applied', $store->getIntent($intent->operationId())->projectionState(), 'The once note is a completed cash-only projection.');
}

function test_edd_refund_full_waits_for_cash_then_atomically_marks_one_native_document_and_two_mail_attempts()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $intent = $adapter->request('100', 'full', 'full_refund_token_01');
    assertSameValue(0, count(edd_get_order_refunds(100)), 'Created is not cash completion.');
    $transport->refunds[$intent->withdrawalId()]['status'] = 'completed';
    $adapter->callback($transport->refunds[$intent->withdrawalId()], 'sandbox');
    $adapter->reconcile($intent->operationId());
    $native = edd_get_order_refunds(100);
    assertSameValue(1, count($native), 'Exactly one native full refund.');
    assertSameValue('-100', $native[0]->total, 'Native full uses original order total, not crypto gross.');
    assertSameValue($intent->operationId(), edd_get_order_meta($native[0]->id, '_paymos_refund_operation_id', true), 'Native marker is saved before email and commit.');
    assertSameValue('refunded', edd_get_payment_status(100), 'The native state changes only after cash completion.');
    assertSameValue(2, count(EDD\Emails\Registry::$mail), 'Native inline email was suppressed; separate customer and admin effects sent once.');
    assertSameValue('delivered', $store->getIntent($intent->operationId())->toArray()['effects']['email_order_refund:1'], 'Customer outcome recorded.');
    assertSameValue(false, PaymosEasyDigitalDownloads\RefundAdapter::isFinalizing(100), 'The scoped bypass is cleared.');
}

function test_edd_refund_cached_disabled_connect_does_not_override_fresh_summary_and_disable_blocks_new_actions()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    assertSameValue(true, $adapter->summary('100')['can_refund_full'], 'Fresh enabled beats the old Connect enabled=false snapshot.');
    $transport->summaryEnabled = false;
    assertSameValue(false, $adapter->summary('100')['can_refund_full'], 'Fresh disabled is respected.');
    edd_refund_expect_failure(static function () use ($adapter) { $adapter->request('100', 'full', 'disabled_token_01'); }, 'refund_server_not_eligible');
    assertSameValue(0, count(edd_refund_posts($transport)), 'Disabled sends no new POST.');
    assertSameValue(0, count($store->intents), 'Disabled does not create a new intent.');
}

function test_edd_refund_partial_manual_or_nontransactional_native_input_is_refused_before_post()
{
    foreach (array('partial', 'manual_refund', 'changed_total', 'nontransactional', 'missing_mail') as $case) {
        list($adapter, $store, $transport) = edd_refund_harness();
        $input = array(); $reason = 'refund_original_full_paid_required';
        if ($case === 'partial') { $input = array('amount' => '25'); $reason = 'refund_partial_draft_rejected'; }
        if ($case === 'manual_refund') { $GLOBALS['paymos_edd_payments'][999] = array('type' => 'refund', 'parent' => 100, 'price' => -25, 'status' => 'complete', 'gateway' => 'paymos'); }
        if ($case === 'changed_total') { $GLOBALS['paymos_edd_payments'][100]['price'] = '90'; }
        if ($case === 'nontransactional') { $store->transactional = false; $reason = 'refund_transactional_tables_required'; }
        if ($case === 'missing_mail') { EDD\Emails\Registry::$available = false; $reason = 'refund_edd_33_native_email_required'; }
        edd_refund_expect_failure(static function () use ($adapter, $input) { $adapter->request('100', 'full', 'rejected_token_01', $input); }, $reason);
        assertSameValue(0, count(edd_refund_posts($transport)), 'Unsafe local prerequisites never create cash.');
    }
}

function test_edd_refund_lost_response_reuses_one_cash_key_and_stable_native_intent()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $transport->loseReply = true;
    $intent = $adapter->request('100', 'overpayment', 'lost_response_token1');
    $again = $adapter->request('100', 'overpayment', 'lost_response_token1');
    assertSameValue($intent->operationId(), $again->operationId(), 'The same native token recovers the same intent.');
    assertSameValue(1, count($store->intents), 'One durable intent.');
    assertSameValue(1, count($transport->refunds), 'One server cash operation despite HTTP replay.');
    $posts = edd_refund_posts($transport);
    assertSameValue(2, count($posts), 'Only the lost acknowledgement requires a replay.');
    assertSameValue($posts[0][2], $posts[1][2], 'Byte-identical mode/key replay.');
    edd_refund_expect_failure(static function () use ($adapter) { $adapter->request('100', 'full', 'lost_response_token1'); }, 'refund_request_conflict');
}

function test_edd_refund_external_dashboard_refunds_are_observations_without_fake_local_intents_or_post()
{
    foreach (array('overpayment', 'full') as $mode) {
        list($adapter, $store, $transport) = edd_refund_harness();
        $wire = edd_refund_wire('wdl_external', $mode, 'dashboard_refund', 'completed');
        $transport->refunds['wdl_external'] = $wire;
        $adapter->callback($wire, 'sandbox'); $adapter->callback($wire, 'sandbox');
        assertSameValue(1, count($store->externals), 'A durable observation is deduped by cash ID.');
        assertSameValue(0, count($store->intents), 'No fake cash-create intent or invented native full draft.');
        assertSameValue(0, count(edd_refund_posts($transport)), 'Callbacks only read.');
        assertSameValue(0, count(edd_get_order_refunds(100)), 'An external full without native draft is review only.');
        assertSameValue('publish', edd_get_payment_status(100), 'The order remains paid.');
        if ($mode === 'overpayment') { assertSameValue(1, count($GLOBALS['paymos_edd_payment_notes'][100]), 'External overpayment has one real note.'); }
        else { assertSameValue('refund_external_full_without_draft', $store->externals['wdl_external']['review_reason'], 'External full cannot guess native accounting.'); }
    }
}

function test_edd_refund_external_lost_callback_is_discovered_by_cron_without_post()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $transport->refunds['wdl_external'] = edd_refund_wire('wdl_external', 'overpayment', 'api_refund');
    $adapter->sweep(); $adapter->sweep();
    assertSameValue(1, count($store->externals), 'Scoped list discovery recovers a refund with no callback or local intent.');
    assertSameValue(1, count($GLOBALS['paymos_edd_payment_notes'][100]), 'Discovery is idempotent at the real note boundary.');
    assertSameValue(0, count(edd_refund_posts($transport)), 'The discovery worker has no cash create.');
}

function test_edd_refund_foreign_evidence_and_lost_lock_cannot_create_native_effects()
{
    foreach (array('project', 'lock') as $case) {
        list($adapter, $store, $transport) = edd_refund_harness();
        $wire = edd_refund_wire('wdl_external', 'overpayment', 'dashboard_refund'); $transport->refunds['wdl_external'] = $wire;
        if ($case === 'project') { $transport->tamperProject = true; }
        else { $transport->beforeGet = static function () use ($store) { $store->lockLost = true; }; }
        try { $adapter->callback($wire, 'sandbox'); throw new RuntimeException('Expected rejection.'); }
        catch (Throwable $error) { assertSameValue(0, count($store->externals), 'No observation is accepted without scoped owned evidence.'); }
        assertSameValue(array(), $GLOBALS['paymos_edd_payment_notes'], 'No foreign or unlocked native note.');
    }
}

function test_edd_refund_reorg_recomplete_keeps_one_full_document_and_never_resends_after_lost_smtp_ack()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $intent = $adapter->request('100', 'full', 'full_reorg_token01');
    EDD\Emails\Registry::$throwAfterSend = true;
    $transport->refunds[$intent->withdrawalId()]['status'] = 'completed'; $adapter->reconcile($intent->operationId());
    assertSameValue('unknown', $store->getIntent($intent->operationId())->toArray()['effects']['email_order_refund:1'], 'Lost acknowledgement is unknown.');
    $transport->refunds[$intent->withdrawalId()]['status'] = 'signed'; $adapter->reconcile($intent->operationId());
    assertSameValue('native_review', $store->getIntent($intent->operationId())->projectionState(), 'A cash reorg does not erase historical accounting.');
    $transport->refunds[$intent->withdrawalId()]['status'] = 'completed'; $adapter->reconcile($intent->operationId());
    assertSameValue(1, count(edd_get_order_refunds(100)), 'Recompletion reuses the marker.');
    assertSameValue(2, count(EDD\Emails\Registry::$mail), 'Each configured customer/admin send is attempted at most once.');
}

function test_edd_refund_overpayment_then_full_uses_original_native_total_and_no_second_over_note()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $over = $adapter->request('100', 'overpayment', 'sequence_over_token1');
    $transport->refunds[$over->withdrawalId()]['status'] = 'completed'; $adapter->reconcile($over->operationId());
    assertSameValue('20', $store->getIntent($over->operationId())->observation()->principalDecimal(), 'Verified overpayment cash is twenty.');
    assertSameValue('100', $adapter->summary('100')['full_refund_amount'], 'Fresh summary exposes the remaining full crypto amount.');
    assertSameValue('publish', edd_get_payment_status(100), 'Overpayment preserves paid native status.');
    assertSameValue(100.0, edd_get_order_total(100), 'Overpayment leaves native refunded at zero.');
    $full = $adapter->request('100', 'full', 'sequence_full_token1');
    $transport->refunds[$full->withdrawalId()]['status'] = 'completed'; $adapter->reconcile($full->operationId());
    assertSameValue('100', $store->getIntent($full->operationId())->observation()->principalDecimal(), 'Full after overpayment independently verifies the remaining crypto hundred.');
    assertSameValue(1, count(edd_get_order_refunds(100)), 'Full accounting is once, independent of overpayment cash.');
    assertSameValue(1, count($GLOBALS['paymos_edd_payment_notes'][100]), 'Only the overpayment note is written.');
    assertSameValue(2, count(edd_refund_posts($transport)), 'Exactly two explicit cash intentions.');
    $transport->refunds[$over->withdrawalId()]['status'] = 'signed'; $adapter->reconcile($over->operationId());
    assertSameValue('completed', $store->getIntent($full->operationId())->cashState(), 'An old overpayment reorg cannot overwrite a completed full intent.');
    $transport->refunds[$over->withdrawalId()]['status'] = 'completed'; $adapter->reconcile($over->operationId());
    assertSameValue(1, count($GLOBALS['paymos_edd_payment_notes'][100]), 'Overpayment recompletion reuses its cash note after full.');
    edd_refund_expect_failure(static function () use ($adapter) { $adapter->request('100', 'overpayment', 'after_full_token_01'); }, 'refund_original_full_paid_required');
}

function test_edd_refund_signed_http_callback_dispatches_to_adapter_and_rejects_bad_signature_without_reads()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $wire = edd_refund_wire('wdl_http_external', 'overpayment', 'dashboard_refund');
    $transport->refunds['wdl_http_external'] = $wire;
    $body = json_encode(array('event_id' => 'evt_edd_external_full_http', 'event_type' => 'withdrawal.completed',
        'version' => 1, 'occurred_at' => time(), 'data' => $wire));
    $response = PaymosEasyDigitalDownloads\WebhookController::handle(new WP_REST_Request($body,
        array('x-webhook-signature' => 'invalid')), $adapter);
    assertSameValue(401, $response->get_status(), 'Signature is verified before the refund callback dispatcher.');
    assertSameValue(0, count($transport->requests), 'Bad signatures cause no reverse reads or effects.');
    $response = PaymosEasyDigitalDownloads\WebhookController::handle(new WP_REST_Request($body,
        array('x-webhook-signature' => paymos_edd_signed_header('whsec_sandbox', $body))), $adapter);
    assertSameValue(200, $response->get_status(), 'Actual HTTP callback handler routes the verified refund to the adapter.');
    assertSameValue(1, count($store->externals), 'Signed HTTP callback persists the external observation.');
    assertSameValue(1, count($GLOBALS['paymos_edd_payment_notes'][100]), 'One native cash note from the production dispatch seam.');
    assertSameValue(0, count(edd_refund_posts($transport)), 'HTTP callback does not create cash.');
}

function test_edd_refund_production_registration_has_real_native_admin_cron_and_mail_hooks_and_existing_asset()
{
    $expected = array('wp_ajax_paymos_edd_refund' => 'managedAjax', 'wp_ajax_edd_process_refund_form' => 'nativeAjax',
        'edd_view_order_details_payment_meta_after' => 'panel', 'edd_refund_order' => 'markNativeRefund',
        'paymos_edd_refunds_reconcile' => 'run', 'edd_should_send_email_order_refund' => 'emailEnabled',
        'edd_should_send_email_admin_order_refund' => 'emailEnabled');
    foreach ($expected as $hook => $method) {
        $found = false;
        foreach ($GLOBALS['paymos_edd_hooks'][$hook] ?? array() as $callbacks) {
            foreach ($callbacks as $callback) {
                if ($callback[0] === array(PaymosEasyDigitalDownloads\RefundAdapter::class, $method)) { $found = true; }
            }
        }
        assertSameValue(true, $found, 'The plugin entry must register the actual ' . $hook . ' native hook.');
    }
    assertSameValue(true, is_file(dirname(__DIR__) . '/assets/js/refunds.js'), 'The enqueued administrative script exists.');
}

function test_edd_refund_protected_native_form_checks_nonce_permission_full_input_and_native_validator_before_http()
{
    $original = $_POST;
    try {
        foreach (array('full', 'partial', 'nonce', 'permission', 'validator', 'missing_items') as $case) {
            list($adapter, $store, $transport) = edd_refund_harness();
            $_POST = paymos_edd_refund_form_post($case === 'partial' ? '25' : '100');
            $_POST['paymos_refund_token'] = 'protected_form_token1';
            if ($case === 'nonce') { $_POST['data'] = str_replace('test-nonce', 'invalid', $_POST['data']); }
            if ($case === 'permission') { $GLOBALS['paymos_edd_refund_permission'] = false; }
            if ($case === 'validator') { EDD\Orders\Refunds\Validator::$reject = true; }
            if ($case === 'missing_items') { $_POST['data'] = 'edd_process_refund=test-nonce'; }
            PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapter);
            assertSameValue($case === 'full' ? 1 : 0, count(edd_refund_posts($transport)), 'Only a protected full native draft may create cash: ' . $case);
            if ($case !== 'full') { assertSameValue(0, count($transport->requests), 'Rejected native input fails before all provider HTTP.'); }
            assertSameValue(0, count(edd_get_order_refunds(100)), 'Submit Refund never prematurely books native accounting.');
            if ($case === 'full') {
                assertSameValue('created', $GLOBALS['paymos_edd_refund_json']['data']['paymos_refund']['cash_state'], 'Native entry returns the module pending state.');
                assertSameValue(false, $GLOBALS['paymos_edd_refund_json']['success'], 'Native form cannot report financial success while pending.');
            }
        }
    } finally { $_POST = $original; }
}

function test_edd_refund_managed_overpayment_action_rejects_amount_input_and_requires_its_own_nonce()
{
    $original = $_POST;
    try {
        foreach (array('eligible', 'amount', 'nonce', 'permission') as $case) {
            list($adapter, $store, $transport) = edd_refund_harness();
            $_POST = array('order_id' => 100, 'mode' => 'overpayment', 'security' => 'test-nonce', 'paymos_refund_token' => 'managed_over_token1');
            if ($case === 'amount') { $_POST['amount'] = '20'; }
            if ($case === 'nonce') { $_POST['security'] = 'invalid'; }
            if ($case === 'permission') { $GLOBALS['paymos_edd_refund_permission'] = false; }
            PaymosEasyDigitalDownloads\RefundAdapter::managedAjax($adapter);
            assertSameValue($case === 'eligible' ? 1 : 0, count(edd_refund_posts($transport)), 'Managed action guards must run before POST: ' . $case);
            assertSameValue('publish', edd_get_payment_status(100), 'Managed overpayment keeps the native order paid.');
        }
    } finally { $_POST = $original; }
}

function test_edd_refund_accepted_unknown_replays_after_disable_with_the_original_mode_key_and_binding()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $transport->loseAllReplies = true;
    $intent = $adapter->request('100', 'overpayment', 'unknown_restart_token1');
    assertSameValue('unknown', $intent->cashState(), 'Both acknowledgements were lost.');
    assertSameValue(null, $intent->withdrawalId(), 'Callback data did not invent a cash binding.');
    $transport->summaryEnabled = false;
    $transport->loseAllReplies = false;
    $recovered = $adapter->request('100', 'overpayment', 'unknown_restart_token1');
    $posts = edd_refund_posts($transport);
    foreach ($posts as $post) { assertSameValue($posts[0][2], $post[2], 'Disabled accepted replay uses the original payload/key.'); }
    assertSameValue(1, count($transport->refunds), 'Exactly one Withdrawal across unknown recovery.');
    $transport->refunds[$recovered->withdrawalId()]['status'] = 'completed';
    $adapter->reconcile($recovered->operationId());
    assertSameValue('applied', $store->getIntent($intent->operationId())->projectionState(), 'Disable does not block read/projection of accepted cash.');
}

function test_edd_refund_crash_after_intent_commit_before_post_is_recovered_by_the_reconciler()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $intent = $adapter->request('100', 'overpayment', 'committed_intent_token');
    $store->intents[$intent->operationId()]['cash_state'] = 'not_submitted';
    $store->intents[$intent->operationId()]['withdrawal_id'] = null;
    $store->intents[$intent->operationId()]['observation'] = null;
    $transport->requests = array(); $transport->refunds = array();
    $adapter->sweep();
    assertSameValue(1, count(edd_refund_posts($transport)), 'A persisted unsubmitted action is resumed once.');
    assertSameValue($intent->externalOrderId(), json_decode(edd_refund_posts($transport)[0][2], true)['external_order_id'], 'Recovery preserves the committed identity.');
}

function test_edd_refund_native_transaction_failure_rolls_back_document_marker_and_financial_transaction()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $intent = $adapter->request('100', 'full', 'transaction_fail_token');
    $GLOBALS['paymos_edd_refund_transaction_fail'] = true;
    $transport->refunds[$intent->withdrawalId()]['status'] = 'completed';
    assertSameValue('show_review', $adapter->reconcile($intent->operationId()), 'A partial native write is review, never success.');
    assertSameValue(0, count(edd_get_order_refunds(100)), 'Native document rolled back.');
    assertSameValue(array(), $GLOBALS['paymos_edd_refund_transactions'], 'The negative transaction rolled back.');
    assertSameValue('publish', edd_get_payment_status(100), 'Native order remains paid.');
    assertSameValue(array(), EDD\Emails\Registry::$mail, 'Uncommitted native writes never send mail.');
    assertSameValue(false, PaymosEasyDigitalDownloads\RefundAdapter::isFinalizing(100), 'A failed finalization closes its internal bypass.');
    $GLOBALS['paymos_edd_refund_transaction_fail'] = false;
    $adapter->reconcile($intent->operationId());
    assertSameValue(1, count(edd_get_order_refunds(100)), 'Known rollback permits one exact recovery document.');
    assertSameValue(1, count($GLOBALS['paymos_edd_refund_transactions']), 'Exactly one negative financial transaction.');
    $transaction = reset($GLOBALS['paymos_edd_refund_transactions']);
    assertSameValue('-100', $transaction->total, 'Native cash record uses original paid total.');
    assertSameValue($intent->withdrawalId(), $transaction->transaction_id, 'Financial record references the verified Withdrawal.');
}

function test_edd_refund_native_commit_lost_ack_recovers_its_exact_marker_without_a_second_document()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $intent = $adapter->request('100', 'full', 'native_commit_ack_token');
    $store->loseCommitAck = true;
    $transport->refunds[$intent->withdrawalId()]['status'] = 'completed';
    $adapter->reconcile($intent->operationId());
    assertSameValue(1, count(edd_get_order_refunds(100)), 'Native commit survived loss of acknowledgement.');
    $adapter->reconcile($intent->operationId());
    assertSameValue(1, count(edd_get_order_refunds(100)), 'Recovery binds the existing native document.');
    assertSameValue(1, count($GLOBALS['paymos_edd_refund_transactions']), 'Recovery does not repeat negative transactions.');
    assertSameValue(2, count(EDD\Emails\Registry::$mail), 'Mail is attempted only after committed projection recovery.');
}

function test_edd_refund_overpayment_cash_note_cannot_mutate_native_financial_or_stock_state()
{
    foreach (array('total', 'status', 'stock', 'refunded') as $case) {
        list($adapter, $store, $transport) = edd_refund_harness();
        update_post_meta(10, '_stock', '3');
        $intent = $adapter->request('100', 'overpayment', 'cash_only_mutation_token');
        $transport->refunds[$intent->withdrawalId()]['status'] = 'completed';
        $store->afterNote = static function () use ($case) {
            if ($case === 'total') { $GLOBALS['paymos_edd_payments'][100]['price'] = '80'; }
            if ($case === 'status') { $GLOBALS['paymos_edd_payments'][100]['status'] = 'refunded'; }
            if ($case === 'stock') { update_post_meta(10, '_stock', '4'); }
            if ($case === 'refunded') { $GLOBALS['paymos_edd_payments'][999] = array('type' => 'refund', 'parent' => 100, 'price' => -20, 'status' => 'complete', 'gateway' => 'paymos'); }
        };
        assertSameValue('show_review', $adapter->reconcile($intent->operationId()), 'Cash-only state mutation is rejected: ' . $case);
        assertSameValue(0, count(edd_get_order_refunds(100)), 'Cash-only projection cannot alter native refunded.');
        assertSameValue('3', get_post_meta(10, '_stock', true), 'Cash-only projection cannot change stock.');
        assertSameValue('publish', edd_get_payment_status(100), 'Cash-only projection cannot change paid status.');
        assertSameValue(array(), $GLOBALS['paymos_edd_payment_notes'], 'The unsafe note and its marker roll back together.');
    }
}

function test_edd_refund_callback_conflicting_mode_key_or_withdrawal_never_selects_another_operation()
{
    foreach (array('mode', 'external_order_id', 'withdrawal_id') as $field) {
        list($adapter, $store, $transport) = edd_refund_harness();
        $intent = $adapter->request('100', 'full', 'callback_conflict_token');
        $wire = $transport->refunds[$intent->withdrawalId()];
        $wire[$field] = $field === 'mode' ? 'overpayment' : 'foreign';
        $transport->requests = array();
        edd_refund_expect_failure(static function () use ($adapter, $wire) { $adapter->callback($wire, 'sandbox'); }, 'refund_callback_scope_conflict');
        assertSameValue(array(), $transport->requests, 'An inconsistent callback is rejected before selecting provider evidence.');
        assertSameValue(0, count(edd_get_order_refunds(100)), 'Inconsistent callback has no native effect.');
    }
}

function test_edd_refund_native_mail_suppression_is_scoped_and_saved_disabled_defaults_stay_disabled()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $GLOBALS['paymos_edd_refund_mail_enabled']['admin_order_refund'] = false;
    $intent = $adapter->request('100', 'full', 'mail_defaults_token1');
    $GLOBALS['paymos_edd_refund_mail_enabled']['admin_order_refund'] = true;
    $probe = static function ($orderId, $refundId) {
        $foreign = (object) array('refund' => (object) array('id' => 999, 'parent' => 200));
        assertSameValue(true, PaymosEasyDigitalDownloads\RefundAdapter::emailEnabled(true, $foreign), 'Another refund mail is not suppressed.');
        assertSameValue(false, PaymosEasyDigitalDownloads\RefundAdapter::emailEnabled(false, $foreign), 'Earlier mail vetoes remain intact.');
        assertSameValue(true, PaymosEasyDigitalDownloads\RefundAdapter::refundWindow(false, $orderId), 'The exact accepted operation can finalize from cron.');
        assertSameValue(false, PaymosEasyDigitalDownloads\RefundAdapter::refundWindow(false, 200), 'Another order gets no refund-window bypass.');
    };
    add_action('edd_refund_order', $probe, 6, 2);
    try {
        $transport->refunds[$intent->withdrawalId()]['status'] = 'completed'; $adapter->reconcile($intent->operationId());
    } finally { array_pop($GLOBALS['paymos_edd_hooks']['edd_refund_order'][6]); }
    assertSameValue(1, count(EDD\Emails\Registry::$mail), 'Only the customer choice saved at submission is dispatched.');
    assertSameValue(false, PaymosEasyDigitalDownloads\RefundAdapter::refundWindow(false, 100), 'The refund-window exception is cleared.');
}

function test_edd_refund_production_store_commits_intent_before_return_and_preserves_token_and_withdrawal_cas()
{
    list($adapter, $memory) = edd_refund_harness();
    $template = $adapter->request('100', 'full', 'production_store_token')->toArray();
    $template = array_replace($template, array('cash_state' => 'not_submitted', 'withdrawal_id' => null,
        'observation' => null, 'projection_state' => 'none', 'projection' => null, 'effects' => array()));
    $originalDb = $GLOBALS['wpdb']; $db = new EddRefundDatabase(); $GLOBALS['wpdb'] = $db;
    try {
        $store = new PaymosEasyDigitalDownloads\RefundIntentStore();
        $store->withPaymentLock('100', static function () use ($store, $db, $template) {
            $intent = $store->createIntent(new Paymos\Plugin\RefundIntent($template));
            assertSameValue(1, $db->commits, 'Production createIntent commits before returning to the HTTP coordinator.');
            $same = $store->createIntent(new Paymos\Plugin\RefundIntent($template));
            assertSameValue($intent->operationId(), $same->operationId(), 'Identical request token is durable and stable.');
            $changed = $template; $changed['mode'] = 'overpayment'; $changed['full_draft'] = null; unset($changed['payload_hash']);
            edd_refund_expect_failure(static function () use ($store, $changed) { $store->createIntent(new Paymos\Plugin\RefundIntent($changed)); }, 'refund_request_conflict');
            assertSameValue('bound', $store->bindWithdrawal($intent->operationId(), 'wdl_committed'), 'Production binding succeeds once.');
            assertSameValue('same', $store->bindWithdrawal($intent->operationId(), 'wdl_committed'), 'The same binding is idempotent.');
            assertSameValue('conflict', $store->bindWithdrawal($intent->operationId(), 'wdl_other'), 'A second Withdrawal cannot overwrite the first.');
            assertSameValue('wdl_committed', $store->getIntent($intent->operationId())->withdrawalId(), 'Conflict retains historical provider identity.');
            assertSameValue('native_review', $store->getIntent($intent->operationId())->projectionState(), 'Binding conflict requires review.');
            $claim = $store->claimEffect($intent->operationId(), 'email_order_refund', 1);
            assertSameValue('claimed', $claim->kind(), 'The production effect claim is committed.');
            assertSameValue('already_started', $store->claimEffect($intent->operationId(), 'email_order_refund', 1)->kind(), 'Started cannot be automatically reclaimed.');
            $db->rejectUpdate = true;
            edd_refund_expect_failure(static function () use ($store, $intent) {
                $store->recordState($intent->operationId(), 'failed', 'none', null);
            }, 'refund_store_write_conflict');
            assertSameValue('review', $store->getIntent($intent->operationId())->cashState(), 'A stale CAS never reports a successful state change.');
        });
        assertSameValue(array(), $db->locks, 'The production named mutex is released.');
    } finally { $GLOBALS['wpdb'] = $originalDb; }
}

/**
 * BUG-1347 (feature-audit 3.11): the server accepted the refund POST, but the
 * reverse read right after it answered a temporary 401/403/404. The next
 * reconcile reads again and the completed refund is projected.
 */
function test_edd_refund_accepted_refund_survives_a_temporary_reverse_read_failure()
{
    foreach (array(401, 403, 404) as $status) {
        list($adapter, $store, $transport) = edd_refund_harness();
        $transport->refundReadFailures = array($status);
        $intent = $adapter->request('100', 'overpayment', 'read_retry_token_' . $status);
        assertSameValue(1, count(edd_refund_posts($transport)), $status . ': the refund was accepted once.');

        $id = array_keys($transport->refunds)[0];
        $transport->refunds[$id]['status'] = 'completed';
        $adapter->reconcile($intent->operationId());

        $after = $store->getIntent($intent->operationId());
        assertSameValue($id, $after->withdrawalId(), $status . ': the accepted refund is bound after the read recovers.');
        assertSameValue('completed', $after->cashState(), $status . ': the cash refund is completed.');
        assertSameValue('applied', $after->projectionState(), $status . ': the refund is projected into EDD.');
        assertSameValue(1, count($GLOBALS['paymos_edd_payment_notes'][100]), $status . ': one cash note on the order.');
        assertSameValue(1, count(edd_refund_posts($transport)), $status . ': no second refund is sent.');
    }
}

function test_edd_refund_production_store_keeps_and_clears_the_read_candidate()
{
    list($adapter) = edd_refund_harness();
    $template = $adapter->request('100', 'full', 'candidate_store_token')->toArray();
    $template = array_replace($template, array('cash_state' => 'not_submitted', 'withdrawal_id' => null,
        'observation' => null, 'projection_state' => 'none', 'projection' => null, 'effects' => array()));
    $originalDb = $GLOBALS['wpdb']; $db = new EddRefundDatabase(); $GLOBALS['wpdb'] = $db;
    try {
        $store = new PaymosEasyDigitalDownloads\RefundIntentStore();
        assertTrueValue($store instanceof Paymos\Plugin\RefundCandidateStoreInterface, 'The store keeps read candidates for the coordinator.');
        $store->withPaymentLock('100', static function () use ($store, $template) {
            $intent = $store->createIntent(new Paymos\Plugin\RefundIntent($template));
            $store->recordReadCandidate($intent->operationId(), 'wdl_candidate', 1);
            assertSameValue('wdl_candidate', $store->getIntent($intent->operationId())->candidateWithdrawalId(), 'The candidate survives a reload.');
            assertSameValue(1, $store->getIntent($intent->operationId())->readRetryCount(), 'The retry count survives a reload.');
            assertSameValue(null, $store->getIntent($intent->operationId())->withdrawalId(), 'A candidate is never a binding.');
            $store->recordReadCandidate($intent->operationId(), null, 0);
            assertSameValue(null, $store->getIntent($intent->operationId())->candidateWithdrawalId(), 'The candidate is cleared.');
        });
    } finally { $GLOBALS['wpdb'] = $originalDb; }
}

function test_edd_ton_raw_pin_accepts_friendly_same_account_and_rejects_another()
{
    require_once __DIR__ . '/CmsTonPinContract.php';
    $originalDb = $GLOBALS['wpdb'];
    $GLOBALS['wpdb'] = new EddRefundDatabase();
    try {
        paymos_cms_ton_pin_contract(new PaymosEasyDigitalDownloads\RefundIntentStore(), 'edd', 'fixture-installation', '100');
    } finally { $GLOBALS['wpdb'] = $originalDb; }
}

function test_edd_refund_production_schema_upgrade_retries_without_marking_a_partial_install_as_ready()
{
    edd_refund_harness();
    $originalDb = $GLOBALS['wpdb']; $db = new EddRefundDatabase(); $GLOBALS['wpdb'] = $db;
    try {
        $db->failObservations = true;
        PaymosEasyDigitalDownloads\RefundIntentStore::maybeUpgrade();
        assertSameValue('', get_option(PaymosEasyDigitalDownloads\RefundIntentStore::SCHEMA_OPTION, ''), 'Partial schema installation is not ready.');
        $db->failObservations = false;
        PaymosEasyDigitalDownloads\RefundIntentStore::maybeUpgrade();
        assertSameValue('1', get_option(PaymosEasyDigitalDownloads\RefundIntentStore::SCHEMA_OPTION, ''), 'A subsequent upgrade can recover both tables.');
        $queries = count($db->queries);
        PaymosEasyDigitalDownloads\RefundIntentStore::maybeUpgrade();
        assertSameValue($queries, count($db->queries), 'A current schema is reused without DDL.');
    } finally { $GLOBALS['wpdb'] = $originalDb; }
}

function test_edd_refund_duplicate_native_mapping_or_changed_environment_is_rejected_before_http()
{
    foreach (array('duplicate', 'environment') as $case) {
        list($adapter, $store, $transport) = edd_refund_harness();
        if ($case === 'duplicate') {
            $GLOBALS['paymos_edd_payments'][200] = $GLOBALS['paymos_edd_payments'][100];
            $GLOBALS['paymos_edd_payment_meta'][200] = $GLOBALS['paymos_edd_payment_meta'][100];
        } else { $GLOBALS['paymos_edd_payments'][100]['mode'] = 'live'; }
        edd_refund_expect_failure(static function () use ($adapter) {
            $adapter->request('100', 'full', 'mapping_failure_token');
        }, $case === 'duplicate' ? 'refund_payment_mapping_ambiguous' : 'refund_payment_scope_conflict');
        assertSameValue(array(), $transport->requests, 'Ambiguous or foreign environment mapping fails before all HTTP.');
        assertSameValue(array(), $store->intents, 'No durable cash intent can target an ambiguous native payment.');
    }
}

function test_edd_refund_control_normalization_cannot_launder_invalid_mode_or_token()
{
    $original = $_POST;
    try {
        foreach (array(array('mode' => 'FULL'), array('mode' => 'full<script>'), array('mode' => array('full')),
            array('paymos_refund_token' => 'valid_token_123456<script>'), array('paymos_refund_token' => array('valid_token_123456'))) as $change) {
            list($adapter, $store, $transport) = edd_refund_harness();
            $_POST = array_replace(array('order_id' => 100, 'mode' => 'overpayment', 'security' => 'test-nonce',
                'paymos_refund_token' => 'control_valid_token1'), $change);
            PaymosEasyDigitalDownloads\RefundAdapter::managedAjax($adapter);
            assertSameValue(array(), $transport->requests, 'Malformed controls cannot become a valid new cash request after sanitization.');
            assertSameValue(array(), $store->intents, 'Malformed controls do not create a durable intent.');
            assertSameValue(false, $GLOBALS['paymos_edd_refund_json']['success'], 'Invalid controls are rejected explicitly.');
        }
    } finally { $_POST = $original; }
}

function test_edd_refund_native_encoded_form_preserves_the_wire_and_native_full_draft()
{
    $original = $_POST;
    try {
        list($adapter, $store, $transport) = edd_refund_harness();
        $_POST = paymos_edd_refund_form_post('100');
        $_POST['paymos_refund_token'] = 'encoded_form_token_01';
        $before = $_POST;
        assertContainsValue('%5B', $_POST['data'], 'The test uses real encoded nested form keys.');
        PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapter);
        assertSameValue($before, $_POST, 'Transport decoding cannot rewrite the core native form or durable token.');
        assertSameValue(1, count(edd_refund_posts($transport)), 'The exact valid full native form is still accepted once.');
        $intent = reset($store->intents);
        assertSameValue('100', $intent['full_draft']['amount_decimal'], 'The server-owned native total is not rounded or sanitized into another amount.');
        assertSameValue(0, count(edd_get_order_refunds(100)), 'Pending crypto cash never becomes a premature native refund.');
    } finally { $_POST = $original; }
}

final class EddRefundFaultTransport implements \Paymos\Http\TransportInterface
{
    public $inner;
    public $invoiceFailure = null;
    public $requests = array();

    public function __construct($inner) { $this->inner = $inner; }

    public function request($method, $url, array $headers, $body, $timeoutSeconds)
    {
        $this->requests[] = array($method, $url, $body);
        $path = (string) parse_url($url, PHP_URL_PATH);
        if ($method === 'GET' && strpos($path, '/v1/invoices/') === 0 && $this->invoiceFailure !== null) {
            $failure = $this->invoiceFailure;
            $this->invoiceFailure = null;
            if ($failure instanceof \Throwable) { throw $failure; }
            $status = (int) $failure;
            return new \Paymos\Http\HttpResponse($status, json_encode(array(
                'type' => 'https://api.paymos.io/errors/' . ($status === 404 ? 'not-found' : 'validation'),
                'title' => $status === 404 ? 'Not Found' : 'Bad Request',
                'status' => $status,
                'detail' => 'Simulated API detail',
                'code' => $status === 404 ? 'invoice_not_found' : 'validation_error',
            )), array('content-type' => 'application/problem+json'));
        }
        return $this->inner->request($method, $url, $headers, $body, $timeoutSeconds);
    }
}

function edd_refund_fault_harness()
{
    list(, $store, $inner) = edd_refund_harness();
    $fault = new EddRefundFaultTransport($inner);
    $client = new \Paymos\Client(new \Paymos\ClientConfig('pk_test', 'sk_test', 'https://api.paymos.test', 30), $fault);
    $config = array('api_key' => 'pk_test', 'api_secret' => 'sk_test', 'project_id' => 'prj_123', 'capabilities' => array('invoice_refunds_v1'), 'refund_contract_version' => 1, 'refunds_enabled' => false);
    $adapter = new \PaymosEasyDigitalDownloads\RefundAdapter(
        $store,
        static function () use ($client) { return $client; },
        static function ($environment) use ($config) { return $environment === 'sandbox' ? $config : array(); }
    );
    return array($adapter, $store, $inner, $fault);
}

function test_edd_refund_preflight_transient_failures_return_retry_and_reject_before_intent()
{
    foreach (array(429, 502, new \RuntimeException('read timeout')) as $idx => $failure) {
        list($adapter, $store, $inner, $fault) = edd_refund_fault_harness();
        $draftMethod = new \ReflectionMethod($adapter, 'draft');
        if (\PHP_VERSION_ID < 80100) {
            if (PHP_VERSION_ID < 80100) {
                $draftMethod->setAccessible(true);
            }
        }
        $draft = $store->withPaymentLock('100', static function () use ($adapter, $store, $draftMethod) {
            return $draftMethod->invoke($adapter, $store->loadOrder());
        });
        $intent = new \Paymos\Plugin\RefundIntent(array(
            'operation_id' => wp_generate_uuid4(),
            'request_token' => 'edd_direct_pf_tok_' . $idx,
            'installation_id' => '00000000-0000-4000-8000-000000000001',
            'platform' => 'edd',
            'native_payment_key' => '100',
            'invoice_id' => 'inv_123',
            'project_id' => 'prj_123',
            'environment' => 'sandbox',
            'mode' => \Paymos\Plugin\RefundStates::FULL,
            'full_draft' => $draft,
        ));
        $fault->invoiceFailure = $failure;
        $reason = $store->withPaymentLock('100', static function () use ($adapter, $intent) {
            return $adapter->preflight($intent);
        });
        assertSameValue(\Paymos\Plugin\NativeRefundProjectorInterface::PREFLIGHT_RETRY, $reason, 'Transient invoice failure returns PREFLIGHT_RETRY.');

        $saved = $store->withPaymentLock('100', static function () use ($store, $intent) {
            return $store->createIntent($intent);
        });
        $fault->invoiceFailure = $failure;
        $adapter->reconcile($saved->operationId());
        assertSameValue(\Paymos\Plugin\RefundStates::NOT_SUBMITTED, $store->getIntent($saved->operationId())->cashState(), 'Coordinator keeps NOT_SUBMITTED on PREFLIGHT_RETRY.');
        assertSameValue(array(), edd_refund_posts($inner), 'No refund POST before successful preflight.');

        $adapter->reconcile($saved->operationId());
        assertSameValue(\Paymos\Plugin\RefundStates::CREATED, $store->getIntent($saved->operationId())->cashState(), 'Retry succeeds once invoice API recovers.');

        list($reqAdapter, $reqStore, $reqInner, $reqFault) = edd_refund_fault_harness();
        $reqFault->invoiceFailure = $failure;
        edd_refund_expect_failure(static function () use ($reqAdapter, $idx) {
            $reqAdapter->request('100', 'full', 'edd_retry_tok_' . str_pad((string) $idx, 4, '0', STR_PAD_LEFT));
        }, 'refund_preflight_unavailable');
        assertSameValue(array(), $reqStore->intents, 'request() maps PREFLIGHT_RETRY to refund_preflight_unavailable without creating an intent.');
        assertSameValue(array(), edd_refund_posts($reqInner), 'No refund POST on unavailable preflight.');

        $created = $reqAdapter->request('100', 'full', 'edd_retry_tok_' . str_pad((string) $idx, 4, '0', STR_PAD_LEFT));
        assertSameValue(\Paymos\Plugin\RefundStates::CREATED, $created->cashState(), 'Request succeeds once preflight read recovers.');
    }
}

function test_edd_refund_preflight_deterministic_api_errors_and_completed_overpayment_without_summary()
{
    foreach (array(404 => 'invoice_not_found', 400 => 'validation_error') as $status => $expectedCode) {
        list($adapter, $store, $inner, $fault) = edd_refund_fault_harness();
        $draftMethod = new \ReflectionMethod($adapter, 'draft');
        if (\PHP_VERSION_ID < 80100) {
            if (PHP_VERSION_ID < 80100) {
                $draftMethod->setAccessible(true);
            }
        }
        $draft = $store->withPaymentLock('100', static function () use ($adapter, $store, $draftMethod) {
            return $draftMethod->invoke($adapter, $store->loadOrder());
        });
        $fault->invoiceFailure = $status;
        edd_refund_expect_failure(static function () use ($adapter, $status) {
            $adapter->request('100', 'full', 'edd_err_tok_' . str_pad((string) $status, 6, '0', STR_PAD_LEFT));
        }, $expectedCode);
        assertSameValue(array(), $store->intents, 'Deterministic API refusal does not create an intent from request().');
        assertSameValue(array(), edd_refund_posts($inner), 'Deterministic refusal sends no POST.');

        $saved = $store->withPaymentLock('100', static function () use ($store, $status, $draft) {
            return $store->createIntent(new \Paymos\Plugin\RefundIntent(array(
                'operation_id' => wp_generate_uuid4(),
                'request_token' => 'edd_coord_err_' . $status,
                'installation_id' => '00000000-0000-4000-8000-000000000001',
                'platform' => 'edd',
                'native_payment_key' => '100',
                'invoice_id' => 'inv_123',
                'project_id' => 'prj_123',
                'environment' => 'sandbox',
                'mode' => \Paymos\Plugin\RefundStates::FULL,
                'full_draft' => $draft,
            )));
        });
        $fault->invoiceFailure = $status;
        $adapter->reconcile($saved->operationId());
        $after = $store->getIntent($saved->operationId());
        assertSameValue(\Paymos\Plugin\RefundStates::REVIEW, $after->cashState(), 'Deterministic API refusal moves saved intent to review.');
        assertSameValue($expectedCode, $after->toArray()['review_reason'], 'Review preserves API errorCode rather than generic detail.');
    }

    list($adapter, $store, $transport) = edd_refund_harness();
    $transport->omitSummary = true;
    $first = $adapter->request('100', 'overpayment', 'edd_over_first_001');
    $transport->refunds[$first->withdrawalId()]['status'] = 'completed';
    $adapter->reconcile($first->operationId());
    $postsBefore = count(edd_refund_posts($transport));
    edd_refund_expect_failure(static function () use ($adapter) {
        $adapter->request('100', 'overpayment', 'edd_over_second_02');
    }, 'refund_server_not_eligible');
    assertSameValue($postsBefore, count(edd_refund_posts($transport)), 'Repeat overpayment request is blocked before POST when refund_summary is omitted.');
}

function test_edd_refund_native_ajax_accepts_token_from_form_data_fallback()
{
    $original = $_POST;
    try {
        list($adapter, $store, $transport) = edd_refund_harness();
        $_POST = array(
            'order_id' => '100',
            'data' => http_build_query(array(
                'edd_process_refund' => 'test-nonce',
                'paymos_refund_token' => 'fallback_form_token_1',
                'refund_order_item' => array(1 => array('quantity' => '1', 'subtotal' => '100.00')),
            )),
        );
        PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapter);
        assertSameValue(1, count(edd_refund_posts($transport)), 'Fallback paymos_refund_token inside serialized form data must be accepted.');
        assertSameValue('created', $GLOBALS['paymos_edd_refund_json']['data']['paymos_refund']['cash_state'], 'Native AJAX returns pending Paymos refund state.');

        // Malformed array token in $_POST must be rejected without falling through to core.
        list($adapter2, $store2, $transport2) = edd_refund_harness();
        $_POST = paymos_edd_refund_form_post('100');
        $_POST['paymos_refund_token'] = array('evil_array_token');
        PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapter2);
        assertSameValue(0, count(edd_refund_posts($transport2)), 'Malformed array token must never create cash.');
        assertSameValue(false, $GLOBALS['paymos_edd_refund_json']['success'], 'Malformed array token must return JSON error.');
    } finally {
        $_POST = $original;
    }
}

function test_edd_refund_native_form_accepts_untaxed_orders_and_formatted_amounts_while_rejecting_partials()
{
    $original = $_POST;
    try {
        // 1. Untaxed order: EDD 3.7.3 omits refund_order_item[id][tax] completely.
        list($adapter, $store, $transport) = edd_refund_harness();
        $_POST = array(
            'order_id' => '100',
            'paymos_refund_token' => 'untaxed_form_token_01',
            'data' => http_build_query(array(
                'edd_process_refund' => 'test-nonce',
                'refund_order_item' => array(1 => array('quantity' => '1', 'subtotal' => '100.00')),
            )),
        );
        PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapter);
        assertSameValue(1, count(edd_refund_posts($transport)), 'Untaxed order without tax input field must succeed.');

        // 2. Formatted US thousands amount "1,000.00" (untaxed) succeeds; partial "999.00" rejected.
        list($adapterUs, $storeUs, $transportUs) = edd_refund_harness();
        $itemUs = new EddRefundItem();
        $itemUs->subtotal = '1000.00';
        $itemUs->total = '1000.00';
        $GLOBALS['paymos_edd_payments'][100]['price'] = '1000.00';
        $GLOBALS['paymos_edd_payments'][100]['items'] = array($itemUs);
        $GLOBALS['paymos_edd_payment_meta'][100]['_paymos_invoice_amount'] = '1000.00';
        $transportUsClient = new \Paymos\Client(new \Paymos\ClientConfig('pk_test', 'sk_test', 'https://api.paymos.test', 30), new class($transportUs) implements \Paymos\Http\TransportInterface {
            public $inner;
            public function __construct($inner) { $this->inner = $inner; }
            public function request($method, $url, array $headers, $body, $timeoutSeconds)
            {
                $res = $this->inner->request($method, $url, $headers, $body, $timeoutSeconds);
                $data = json_decode($res->body(), true);
                if (isset($data['order']['amount'])) { $data['order']['amount'] = '1000.00'; }
                return new \Paymos\Http\HttpResponse($res->statusCode(), json_encode($data), array('content-type' => 'application/json'));
            }
        });
        $usConfig = array('api_key' => 'pk_test', 'api_secret' => 'sk_test', 'project_id' => 'prj_123', 'capabilities' => array('invoice_refunds_v1'), 'refund_contract_version' => 1);
        $adapterUs = new \PaymosEasyDigitalDownloads\RefundAdapter($storeUs, static function () use ($transportUsClient) { return $transportUsClient; }, static function () use ($usConfig) { return $usConfig; });
        $_POST = array(
            'order_id' => '100',
            'paymos_refund_token' => 'formatted_us_partial_1',
            'data' => http_build_query(array(
                'edd_process_refund' => 'test-nonce',
                'refund_order_item' => array(1 => array('quantity' => '1', 'subtotal' => '999.00')),
            )),
        );
        PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapterUs);
        assertSameValue(0, count(edd_refund_posts($transportUs)), 'Partial US formatted amount must be rejected before HTTP.');

        $_POST = array(
            'order_id' => '100',
            'paymos_refund_token' => 'formatted_us_full_001',
            'data' => http_build_query(array(
                'edd_process_refund' => 'test-nonce',
                'refund_order_item' => array(1 => array('quantity' => '1', 'subtotal' => '1,000.00')),
            )),
        );
        PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapterUs);
        assertSameValue(1, count(edd_refund_posts($transportUs)), 'Full US formatted amount 1,000.00 must be accepted.');

        // 3. Formatted European comma-decimal amount "19,99" succeeds; partial "19,00" rejected.
        list(, $storeEu, $transportEu) = edd_refund_harness();
        $GLOBALS['paymos_edd_options']['edd_settings']['decimal_separator'] = ',';
        $GLOBALS['paymos_edd_options']['edd_settings']['thousands_separator'] = '.';
        $itemEu = new EddRefundItem();
        $itemEu->subtotal = '19.99';
        $itemEu->total = '19.99';
        $GLOBALS['paymos_edd_payments'][100]['price'] = '19.99';
        $GLOBALS['paymos_edd_payments'][100]['items'] = array($itemEu);
        $GLOBALS['paymos_edd_payment_meta'][100]['_paymos_invoice_amount'] = '19.99';
        $transportEuClient = new \Paymos\Client(new \Paymos\ClientConfig('pk_test', 'sk_test', 'https://api.paymos.test', 30), new class($transportEu) implements \Paymos\Http\TransportInterface {
            public $inner;
            public function __construct($inner) { $this->inner = $inner; }
            public function request($method, $url, array $headers, $body, $timeoutSeconds)
            {
                $res = $this->inner->request($method, $url, $headers, $body, $timeoutSeconds);
                $data = json_decode($res->body(), true);
                if (isset($data['order']['amount'])) { $data['order']['amount'] = '19.99'; }
                return new \Paymos\Http\HttpResponse($res->statusCode(), json_encode($data), array('content-type' => 'application/json'));
            }
        });
        $adapterEu = new \PaymosEasyDigitalDownloads\RefundAdapter($storeEu, static function () use ($transportEuClient) { return $transportEuClient; }, static function () use ($usConfig) { return $usConfig; });
        $_POST = array(
            'order_id' => '100',
            'paymos_refund_token' => 'formatted_eu_partial_1',
            'data' => http_build_query(array(
                'edd_process_refund' => 'test-nonce',
                'refund_order_item' => array(1 => array('quantity' => '1', 'subtotal' => '19,00')),
            )),
        );
        PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapterEu);
        assertSameValue(0, count(edd_refund_posts($transportEu)), 'Partial EU formatted amount 19,00 must be rejected.');

        $_POST = array(
            'order_id' => '100',
            'paymos_refund_token' => 'formatted_eu_full_001',
            'data' => http_build_query(array(
                'edd_process_refund' => 'test-nonce',
                'refund_order_item' => array(1 => array('quantity' => '1', 'subtotal' => '19,99')),
            )),
        );
        PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapterEu);
        assertSameValue(1, count(edd_refund_posts($transportEu)), 'Full EU formatted amount 19,99 must be accepted.');

        // 4. Taxed order: omitting tax must be rejected; exact subtotal + tax accepted.
        list(, $storeTax, $transportTax) = edd_refund_harness();
        $itemTax = new EddRefundItem();
        $itemTax->subtotal = '100.00';
        $itemTax->tax = '8.00';
        $itemTax->total = '108.00';
        $GLOBALS['paymos_edd_payments'][100]['price'] = '108.00';
        $GLOBALS['paymos_edd_payments'][100]['items'] = array($itemTax);
        $GLOBALS['paymos_edd_payment_meta'][100]['_paymos_invoice_amount'] = '108.00';
        $transportTaxClient = new \Paymos\Client(new \Paymos\ClientConfig('pk_test', 'sk_test', 'https://api.paymos.test', 30), new class($transportTax) implements \Paymos\Http\TransportInterface {
            public $inner;
            public function __construct($inner) { $this->inner = $inner; }
            public function request($method, $url, array $headers, $body, $timeoutSeconds)
            {
                $res = $this->inner->request($method, $url, $headers, $body, $timeoutSeconds);
                $data = json_decode($res->body(), true);
                if (isset($data['order']['amount'])) { $data['order']['amount'] = '108.00'; }
                return new \Paymos\Http\HttpResponse($res->statusCode(), json_encode($data), array('content-type' => 'application/json'));
            }
        });
        $adapterTax = new \PaymosEasyDigitalDownloads\RefundAdapter($storeTax, static function () use ($transportTaxClient) { return $transportTaxClient; }, static function () use ($usConfig) { return $usConfig; });
        $_POST = array(
            'order_id' => '100',
            'paymos_refund_token' => 'taxed_missing_tax_01',
            'data' => http_build_query(array(
                'edd_process_refund' => 'test-nonce',
                'refund_order_item' => array(1 => array('quantity' => '1', 'subtotal' => '100.00')),
            )),
        );
        PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapterTax);
        assertSameValue(0, count(edd_refund_posts($transportTax)), 'Taxed order omitting tax field must be rejected as partial.');

        $_POST = array(
            'order_id' => '100',
            'paymos_refund_token' => 'taxed_full_token_001',
            'data' => http_build_query(array(
                'edd_process_refund' => 'test-nonce',
                'refund_order_item' => array(1 => array('quantity' => '1', 'subtotal' => '100.00', 'tax' => '8.00')),
            )),
        );
        PaymosEasyDigitalDownloads\RefundAdapter::nativeAjax($adapterTax);
        assertSameValue(1, count(edd_refund_posts($transportTax)), 'Taxed order with exact subtotal and tax must succeed.');

        // 5. EDD 3.3.0-3.6.8 compatibility (no FormParser class) and EDD 3.7.0 (FormParser without verify_nonce).
        foreach (array('no_form_parser', 'no_verify_nonce') as $mode) {
            $parserDef = $mode === 'no_verify_nonce'
                ? 'namespace EDD\\Orders\\Refunds { final class FormParser { public static function parse_order_items($i) { $o = array(); foreach ($i["refund_order_item"] ?? array() as $id => $r) { if (!empty($r["quantity"])) { $o[] = array_merge(array("order_item_id" => (int) $id), $r); } } return $o; } public static function parse_adjustments($i) { return array(); } } }'
                : '';
            $script = $parserDef . sprintf(
                'namespace EDD\\Orders\\Refunds { final class Validator { public $total = 0; public function __construct($o, $items, $adjs) { foreach ($items as $it) { $this->total += (float) $it["subtotal"] + (float) $it["tax"]; } } public function validate_and_calculate_totals() {} } }'
                . ' namespace {'
                . ' define("ABSPATH", %s); define("PAYMOS_EDD_PLUGIN_DIR", %s); define("PAYMOS_EDD_PLUGIN_FILE", %s);'
                . ' require %s . "includes/Autoloader.php"; PaymosEasyDigitalDownloads\Autoloader::register();'
                . ' spl_autoload_register(static function ($c) { if (strncmp($c, "Paymos\\\\", 7) === 0) { $f = %s . "/php-sdk/src/" . str_replace("\\\\", "/", substr($c, 7)) . ".php"; if (is_file($f)) { require $f; } } });'
                . ' function wp_verify_nonce($n, $a) { return $n === "good-nonce" && $a === "edd_process_refund"; }'
                . ' function sanitize_text_field($v) { return trim((string) $v); }'
                . ' function edd_get_payment_status($id) { return "publish"; }'
                . ' function edd_get_order_refunds($id) { return array(); }'
                . ' function edd_sanitize_amount($v) { return str_replace(",", "", $v); }'
                . ' function edd_get_order($id) { return new class { public $id = 100; public $gateway = "paymos"; public $type = "sale"; public $total = "1000.00"; public $tax = "0"; public function get_items() { return array(new class { public $id = 1; public $tax = "0"; public function get_refundable_amounts() { return array("subtotal" => "1000.00", "tax" => "0"); } }); } public function get_fees() { return array(); } public function get_adjustments() { return array(); } }; }'
                . ' $ok = PaymosEasyDigitalDownloads\Gateway::refund_input(100, array("edd_process_refund" => "good-nonce", "refund_order_item" => array(1 => array("quantity" => "1", "subtotal" => "1,000.00"))));'
                . ' $badNonce = ""; try { PaymosEasyDigitalDownloads\Gateway::refund_input(100, array("edd_process_refund" => "bad", "refund_order_item" => array(1 => array("quantity" => "1", "subtotal" => "1,000.00")))); } catch (RuntimeException $e) { $badNonce = $e->getMessage(); }'
                . ' $partial = ""; try { PaymosEasyDigitalDownloads\Gateway::refund_input(100, array("edd_process_refund" => "good-nonce", "refund_order_item" => array(1 => array("quantity" => "1", "subtotal" => "500.00")))); } catch (RuntimeException $e) { $partial = $e->getMessage(); }'
                . ' echo json_encode(array("item" => $ok["refund_order_item"]["1"], "bad_nonce" => $badNonce, "partial" => $partial)); }',
                var_export(__DIR__, true),
                var_export(PAYMOS_EDD_PLUGIN_DIR, true),
                var_export(PAYMOS_EDD_PLUGIN_FILE, true),
                var_export(PAYMOS_EDD_PLUGIN_DIR, true),
                var_export(dirname(dirname(__DIR__)), true)
            );
            $output = paymos_edd_run_php_subprocess($script);
            $decoded = json_decode($output, true);
            assertSameValue(array('quantity' => '1', 'subtotal' => '1000.00', 'tax' => '0'), $decoded['item'] ?? null, $mode . ': normalized untaxed formatted item must be returned.');
            assertSameValue('refund_native_form_invalid', $decoded['bad_nonce'] ?? null, $mode . ': invalid nonce must be rejected.');
            assertSameValue('refund_partial_draft_rejected', $decoded['partial'] ?? null, $mode . ': partial draft must be rejected.');
        }
    } finally {
        $_POST = $original;
    }
}

function test_edd_refund_production_store_defer_uses_short_backoff_for_recoverable_read_unavailable()
{
    list($adapter) = edd_refund_harness();
    $template = $adapter->request('100', 'full', 'defer_backoff_token_1')->toArray();
    $template = array_replace($template, array('cash_state' => 'not_submitted', 'withdrawal_id' => null,
        'observation' => null, 'projection_state' => 'none', 'projection' => null, 'effects' => array()));
    $originalDb = $GLOBALS['wpdb'];
    $db = new EddRefundDatabase();
    $GLOBALS['wpdb'] = $db;
    try {
        $store = new PaymosEasyDigitalDownloads\RefundIntentStore();
        $store->withPaymentLock('100', static function () use ($store, $db, $template) {
            $intent = $store->createIntent(new Paymos\Plugin\RefundIntent($template));
            $store->recordReadCandidate($intent->operationId(), 'wdl_candidate_backoff', 1);
            $store->recordState($intent->operationId(), \Paymos\Plugin\RefundStates::REVIEW, \Paymos\Plugin\RefundStates::PROJECTION_NONE, 'refund_read_unavailable');

            $table = \PaymosEasyDigitalDownloads\RefundIntentStore::tableName();
            foreach (array(60, 120, 300) as $expectedDelay) {
                $before = time();
                $store->defer($intent->operationId());
                $after = time();
                $nextCheck = (int) $db->rows[$table][$intent->operationId()]['next_check'];
                assertTrueValue($nextCheck >= $before + $expectedDelay && $nextCheck <= $after + $expectedDelay + 1,
                    'Recoverable refund_read_unavailable must use ' . $expectedDelay . 's backoff instead of 24h deferral (got ' . ($nextCheck - $before) . 's).');
            }

            // Exhaust MAX_READ_RETRIES -> switches to 86400s historical deferral.
            $store->recordReadCandidate($intent->operationId(), 'wdl_candidate_backoff', \Paymos\Plugin\RefundCoordinator::MAX_READ_RETRIES);
            $beforeExhausted = time();
            $store->defer($intent->operationId());
            $nextExhausted = (int) $db->rows[$table][$intent->operationId()]['next_check'];
            assertTrueValue($nextExhausted >= $beforeExhausted + 86400, 'Exhausted read retries must defer for 24 hours.');

            // Non-recoverable review reason defers for 24 hours immediately.
            $store->recordReadCandidate($intent->operationId(), 'wdl_candidate_backoff', 1);
            $store->recordState($intent->operationId(), \Paymos\Plugin\RefundStates::REVIEW, \Paymos\Plugin\RefundStates::NATIVE_REVIEW, 'refund_binding_conflict');
            $beforeReview = time();
            $store->defer($intent->operationId());
            $nextReview = (int) $db->rows[$table][$intent->operationId()]['next_check'];
            assertTrueValue($nextReview >= $beforeReview + 86400, 'Non-recoverable review state must defer for 24 hours.');
        });
    } finally {
        $GLOBALS['wpdb'] = $originalDb;
    }
}

function test_edd_refund_production_store_transaction_rollback_evicts_order_cache()
{
    edd_refund_harness();
    $originalDb = $GLOBALS['wpdb'];
    $db = new EddRefundDatabase();
    $GLOBALS['wpdb'] = $db;
    try {
        $store = new PaymosEasyDigitalDownloads\RefundIntentStore();
        $store->withPaymentLock('100', static function () use ($store) {
            $GLOBALS['paymos_edd_cache_deletes'] = array();
            $caught = false;
            try {
                $store->transaction(static function () {
                    throw new RuntimeException('simulated_rollback_failure');
                });
            } catch (RuntimeException $e) {
                $caught = $e->getMessage() === 'simulated_rollback_failure';
            }
            assertTrueValue($caught, 'Rolled-back transaction must rethrow the original failure.');
            assertSameValue(
                array(array(100, 'edd-orders'), array(100, 'edd_order_meta'), array(100, 'legacy-post')),
                $GLOBALS['paymos_edd_cache_deletes'],
                'ROLLBACK must evict order/meta caches via PaymentRepository::refresh() to prevent Redis/Memcached cache poisoning.'
            );
        });
    } finally {
        $GLOBALS['wpdb'] = $originalDb;
    }
}

function test_edd_refund_sweep_isolates_environment_failures_and_skips_missing_api_secret()
{
    list(, $store, $liveTransport) = edd_refund_harness();
    // Seed a live order alongside sandbox so live discovery can observe it.
    $GLOBALS['paymos_edd_payments'][200] = array('id' => 200, 'price' => '100.00', 'currency' => 'USD', 'status' => 'publish', 'gateway' => 'paymos', 'mode' => 'live');
    $GLOBALS['paymos_edd_payment_meta'][200] = array(
        '_paymos_invoice_id' => 'inv_live_1',
        '_paymos_external_order_id' => 'edd_200_live',
        '_paymos_environment' => 'live',
        '_paymos_project_id' => 'prj_live',
        '_paymos_invoice_amount' => '100.00',
        '_paymos_invoice_currency' => 'USD',
        '_paymos_applied_status' => 'paid_over',
    );
    $liveWire = array(
        'withdrawal_id' => 'wdl_live_ext', 'type' => 'refund', 'invoice_id' => 'inv_live_1', 'project_id' => 'prj_live',
        'mode' => 'overpayment', 'external_order_id' => 'dashboard_live', 'status' => 'completed', 'is_test' => false,
        'amount' => '20', 'currency' => 'USDT', 'network' => 'tron', 'first_sender' => 'Tlive', 'destination_address' => 'Tlive',
    );
    $liveInvoice = array(
        'invoice_id' => 'inv_live_1', 'project_id' => 'prj_live', 'is_test' => false, 'status' => 'paid_over',
        'order' => array('external_id' => 'edd_200_live', 'amount' => '100', 'currency' => 'USD'),
    );
    $liveClient = new \Paymos\Client(new \Paymos\ClientConfig('pk_live', 'sk_live', 'https://api.paymos.test', 30), new class($liveWire, $liveInvoice) implements \Paymos\Http\TransportInterface {
        private $wire;
        private $invoice;
        public function __construct($wire, $invoice) { $this->wire = $wire; $this->invoice = $invoice; }
        public function request($method, $url, array $headers, $body, $timeoutSeconds)
        {
            $path = (string) parse_url($url, PHP_URL_PATH);
            if ($path === '/v1/refunds') { return new \Paymos\Http\HttpResponse(200, json_encode(array('items' => array($this->wire), 'next_cursor' => null)), array('content-type' => 'application/json')); }
            if (strpos($path, '/v1/refunds/') === 0) { return new \Paymos\Http\HttpResponse(200, json_encode($this->wire), array('content-type' => 'application/json')); }
            return new \Paymos\Http\HttpResponse(200, json_encode($this->invoice), array('content-type' => 'application/json'));
        }
    });
    $configs = array(
        'sandbox' => array('api_key' => 'pk_test', 'api_secret' => 'sk_test', 'project_id' => 'prj_123'),
        'live' => array('api_key' => 'pk_live', 'api_secret' => 'sk_live', 'project_id' => 'prj_live'),
    );
    $adapter = new \PaymosEasyDigitalDownloads\RefundAdapter(
        $store,
        static function ($env) use ($liveClient) {
            if ($env === 'sandbox') { throw new RuntimeException('sandbox_network_outage'); }
            return $liveClient;
        },
        static function ($env) use ($configs) { return $configs[$env] ?? array(); }
    );
    $adapter->sweep();
    assertTrueValue(isset($store->externals['wdl_live_ext']), 'A sandbox discovery exception must never starve live refund discovery.');

    // Missing api_secret skips environment cleanly without calling clientFactory.
    $clientCalls = array();
    $skipAdapter = new \PaymosEasyDigitalDownloads\RefundAdapter(
        $store,
        static function ($env) use (&$clientCalls, $liveClient) { $clientCalls[] = $env; return $liveClient; },
        static function ($env) {
            return $env === 'sandbox'
                ? array('api_key' => 'pk_test', 'project_id' => 'prj_123') // missing api_secret!
                : array();
        }
    );
    $skipAdapter->sweep();
    assertSameValue(array(), $clientCalls, 'Environment missing api_secret must be skipped before creating an API client.');
}

function test_edd_refund_panel_renders_external_observations()
{
    list($adapter, $store, $transport) = edd_refund_harness();
    $wire = edd_refund_wire('wdl_panel_ext_full', 'full', 'dashboard_refund', 'completed');
    $transport->refunds['wdl_panel_ext_full'] = $wire;
    $adapter->callback($wire, 'sandbox');

    ob_start();
    PaymosEasyDigitalDownloads\RefundAdapter::panel(100, $adapter);
    $html = (string) ob_get_clean();

    assertContainsValue('Refund from Paymos dashboard/API', $html, 'Panel must label external dashboard/API refunds.');
    assertContainsValue('This refund needs manual review.', $html, 'Panel must explain why external full refunds block new refund buttons.');
    assertContainsValue('120 USDT/tron', $html, 'Panel must display observed external refund amount and asset.');
}

function test_edd_refund_callback_ignores_unknown_foreign_invoice_and_rejects_duplicate_local_mapping()
{
    // 1. Unknown foreign invoice_id on shared Paymos project -> callback() ignores cleanly with 0 API calls
    list($adapter, $store, $transport) = edd_refund_harness();
    $foreignWire = edd_refund_wire('wdl_foreign_edd_1', 'full', 'foreign_store_refund_1', 'completed');
    $foreignWire['invoice_id'] = 'inv_foreign_edd_999';
    $adapter->callback($foreignWire, 'sandbox');
    assertSameValue(array(), $transport->requests, 'R8-A4-03: unknown foreign refund callback must perform 0 API calls.');
    assertSameValue(array(), $store->externals, 'R8-A4-03: unknown foreign refund must not persist an external observation.');
    assertSameValue(array(), $GLOBALS['paymos_edd_payment_notes'], 'R8-A4-03: unknown foreign refund must not add payment notes.');

    // Direct observeExternal() without $ignoreUnknown still rejects unknown invoice_id
    edd_refund_expect_failure(static function () use ($adapter, $foreignWire) {
        $adapter->observeExternal($foreignWire['withdrawal_id'], $foreignWire['invoice_id'], 'sandbox', $foreignWire);
    }, 'refund_external_mapping_ambiguous');
    assertSameValue(array(), $transport->requests, 'Direct observeExternal rejection must perform 0 API calls.');

    // 2. Duplicate local EDD payments mapped to the same invoice_id MUST still throw refund_external_mapping_ambiguous
    $GLOBALS['paymos_edd_payments'][200] = $GLOBALS['paymos_edd_payments'][100];
    $GLOBALS['paymos_edd_payments'][200]['id'] = 200;
    $GLOBALS['paymos_edd_payment_meta'][200] = $GLOBALS['paymos_edd_payment_meta'][100];
    $localWire = edd_refund_wire('wdl_dup_local_1', 'overpayment', 'dashboard_dup_1', 'completed');
    edd_refund_expect_failure(static function () use ($adapter, $localWire) {
        $adapter->callback($localWire, 'sandbox');
    }, 'refund_external_mapping_ambiguous');
    assertSameValue(array(), $transport->requests, 'R8-A4-03: ambiguous duplicate local mapping must reject before API calls.');
    assertSameValue(array(), $store->externals, 'R8-A4-03: ambiguous duplicate local mapping must not persist observation.');
}
