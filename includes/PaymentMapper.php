<?php

declare(strict_types=1);

namespace PaymosEasyDigitalDownloads;

use Paymos\Plugin\AmountGuard;
use Paymos\Plugin\EnvironmentGuard;
use Paymos\Plugin\StatusMapper;
use Paymos\Plugin\WordPressOrderLock;

defined('ABSPATH') || exit;

final class PaymentMapper
{
    /**
     * @param array<string, mixed> $event
     */
    public function apply($paymentId, array $event, ?WordPressOrderLock $ownedLock = null)
    {
        $paymentId = (int) $paymentId;
        $lock = $ownedLock ?: new WordPressOrderLock('paymos-edd', $paymentId);
        if ($ownedLock === null && !$lock->acquire()) {
            throw new \RuntimeException('Paymos payment is already being processed.');
        }
        try {
            $lock->assertOwned();
            if ($ownedLock === null) {
                PaymentRepository::refresh($paymentId);
            }
            PaymentRepository::assertPaymosPayment($paymentId);
            $this->applyLocked($paymentId, $event, $lock);
        } finally {
            if ($ownedLock === null) {
                $lock->release();
            }
        }
    }

    private function applyLocked($paymentId, array $event, WordPressOrderLock $lock)
    {
        $eventType = isset($event['event_type']) && is_scalar($event['event_type']) ? (string) $event['event_type'] : '';
        $status = isset($event['data']['status']) && is_scalar($event['data']['status']) ? (string) $event['data']['status'] : null;
        $action = StatusMapper::invoiceAction($eventType, $status);

        $envMismatch = $this->environmentMismatch($paymentId, $event);
        if ($envMismatch !== null) {
            if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE && !PaymentRepository::isProtected($paymentId)) {
                $invoiceId = $this->fallbackTransactionId($event);
                $markerKey = '_paymos_env_mismatch_noted';
                $expectedMarker = $invoiceId . ':' . $envMismatch['attempt'] . ':' . $envMismatch['active'];
                $lock->assertOwned();
                PaymentRepository::updateMeta($paymentId, '_paymos_env_mismatch', 'yes');
                if (PaymentRepository::getMeta($paymentId, $markerKey) !== $expectedMarker) {
                    PaymentRepository::insertNote(
                        $paymentId,
                        EnvironmentGuard::mismatchNote($invoiceId, $envMismatch['attempt'], $envMismatch['active'])
                    );
                    PaymentRepository::updateMeta($paymentId, $markerKey, $expectedMarker);
                }
            }

            Logger::info('Paymos payment mapper blocked mutation due to environment mismatch.', array(
                'payment_id' => (string) $paymentId,
                'payment_environment' => $envMismatch['attempt'],
                'active_mode' => $envMismatch['active'],
                'event_type' => $eventType,
            ));
            return;
        }

        // invoice-late-payment: money crossed the invoice's total AFTER it closed. One native note,
        // idempotent per invoice, BEFORE the final-status guard below (a late event arrives after a
        // terminal status by definition). No status, stock or money action.
        if ($action === StatusMapper::ACTION_NOTE_PAID_LATE) {
            $this->addPaidLateNote($paymentId, $event);
            return;
        }

        // Read before recordEvent(): the status this payment already reached.
        $previousStatus = PaymentRepository::getMeta($paymentId, '_paymos_applied_status');
        if ($previousStatus === '') {
            $legacyStatus = PaymentRepository::getMeta($paymentId, '_paymos_last_status');
            // Legacy paid was written before the amount/native guards. It is
            // evidence of observation, not evidence of fulfilled downloads.
            $previousStatus = in_array($legacyStatus, array('underpaid', 'expired', 'cancelled'), true) ? $legacyStatus : '';
        }
        $this->recordEvent($paymentId, $event, $eventType);

        if (PaymentRepository::isProtected($paymentId)) {
            if (PaymentRepository::isComplete($paymentId) && $this->wouldRollBackCompletePayment($action)) {
                PaymentRepository::insertNote($paymentId, __('Payment already complete — later status update from Paymos disregarded.', 'paymos-easy-digital-downloads'));
            }
            return;
        }

        // Nothing leaves a final status on the server (Invoice.IsTerminal), so an
        // event that arrives after one is an out-of-order redelivery. Guarding only
        // completed payments let a late underpaid_waiting reopen a failed payment
        // as pending. The final status stays recorded.
        if (StatusMapper::isFinalStatus($previousStatus)) {
            Logger::info('Paymos ignored an invoice status that arrived after a final one.', array(
                'payment_id' => (string) $paymentId,
                'final_status' => (string) $previousStatus,
                'event_type' => $eventType,
            ));
            return;
        }

        // Guard native terminal EDD statuses ('abandoned', 'cancelled', 'trash') without
        // blocking 'failed', which edd_resume_payment uses to resume retried checkouts.
        $currentStatus = PaymentRepository::status($paymentId);
        if (in_array($currentStatus, array('abandoned', 'cancelled', 'trash'), true)) {
            if ($action === StatusMapper::ACTION_PAYMENT_COMPLETE) {
                $invoiceId = $this->fallbackTransactionId($event);
                $marker = '_paymos_terminal_paid_note' . ($invoiceId !== '' ? ':' . $invoiceId : '');
                if (PaymentRepository::getMeta($paymentId, $marker) === '') {
                    $lock->assertOwned();
                    PaymentRepository::insertNote(
                        $paymentId,
                        sprintf(
                            /* translators: 1: current EDD payment status, 2: Paymos invoice identifier */
                            __('Paymos payment completed for terminal (%1$s) order (invoice %2$s). Status was preserved for manual review.', 'paymos-easy-digital-downloads'),
                            $currentStatus,
                            $invoiceId !== '' ? $invoiceId : 'unknown'
                        )
                    );
                    PaymentRepository::updateMeta(
                        $paymentId,
                        $marker,
                        isset($event['event_id']) && is_scalar($event['event_id']) ? (string) $event['event_id'] : '1'
                    );
                }
            }
            Logger::info('Paymos ignored invoice transition for terminal EDD payment status.', array(
                'payment_id' => (string) $paymentId,
                'native_status' => $currentStatus,
                'event_type' => $eventType,
            ));
            return;
        }

        switch ($action) {
            case StatusMapper::ACTION_CONFIRMING:
                $lock->assertOwned();
                PaymentRepository::updateStatus($paymentId, 'pending');
                PaymentRepository::insertNote($paymentId, __('Paymos payment is confirming.', 'paymos-easy-digital-downloads'));
                break;

            // Pending for the same reason as confirming, but for a different cause, so
            // it must not borrow that wording: a short payment needs the customer to
            // send the rest, while "confirming" tells the merchant to simply wait.
            case StatusMapper::ACTION_AWAITING_PAYMENT:
                $lock->assertOwned();
                PaymentRepository::updateStatus($paymentId, 'pending');
                PaymentRepository::insertNote($paymentId, $this->awaitingPaymentNote($event));
                break;

            case StatusMapper::ACTION_PAYMENT_COMPLETE:
                // A second distinct terminal event (e.g. paid then paid_over) is a
                // re-complete, not a downgrade, so the roll-back guard lets it
                // through; short-circuit to avoid a duplicate completion note.
                if (PaymentRepository::isComplete($paymentId)) {
                    break;
                }

                if (!$this->isSafeToComplete($paymentId, $event)) {
                    PaymentRepository::updateMeta($paymentId, '_paymos_amount_mismatch', 'yes');
                    PaymentRepository::insertNote($paymentId, $this->mismatchNote($paymentId, $event));
                    throw new \RuntimeException('Paymos payment amount does not match the current purchase.');
                }

                $transfer = $this->selectedTransfer($event);
                $hash = $transfer['tx_hash'] !== '' ? $transfer['tx_hash'] : $this->fallbackTransactionId($event);
                if ($transfer['tx_hash'] !== '') {
                    PaymentRepository::updateMeta($paymentId, '_paymos_tx_hash', $transfer['tx_hash']);
                }
                if ($transfer['explorer_url'] !== '') {
                    PaymentRepository::updateMeta($paymentId, '_paymos_explorer_url', $transfer['explorer_url']);
                }
                PaymentRepository::updateMeta($paymentId, '_paymos_amount_mismatch', 'no');
                PaymentRepository::setTransactionId($paymentId, $hash);
                $lock->assertOwned();
                PaymentRepository::updateStatus($paymentId, 'complete');
                PaymentRepository::insertNote($paymentId, __('Paymos payment completed.', 'paymos-easy-digital-downloads'));
                break;

            case StatusMapper::ACTION_FAIL_ORDER:
                $lock->assertOwned();
                PaymentRepository::updateStatus($paymentId, 'failed');
                PaymentRepository::insertNote($paymentId, __('Underpaid — the on-chain amount was less than the invoice total.', 'paymos-easy-digital-downloads'));
                break;

            case StatusMapper::ACTION_CANCEL_ORDER:
                // EDD 3.x has no 'cancelled' order status; an invoice that expired
                // or was cancelled before payment is idiomatically 'abandoned'.
                $lock->assertOwned();
                PaymentRepository::updateStatus($paymentId, 'abandoned');
                PaymentRepository::insertNote($paymentId, __('Paymos invoice was cancelled or expired.', 'paymos-easy-digital-downloads'));
                break;
        }
        if ($action !== StatusMapper::ACTION_IGNORE) {
            $lock->assertOwned();
            $this->recordStatus($paymentId, $event);
        }
    }

    /**
     * @param int $paymentId
     * @param array<string, mixed> $event
     * @return array{attempt: string, active: string}|null
     */
    private function environmentMismatch($paymentId, array $event)
    {
        $activeEnv = EnvironmentGuard::normalize(Config::mode());
        $paymentEnv = PaymentRepository::getMeta($paymentId, '_paymos_environment');
        $attemptEnv = $paymentEnv;

        $hasEventIsTest = isset($event['data']) && is_array($event['data']) && array_key_exists('is_test', $event['data']);
        if ($attemptEnv === '' && $hasEventIsTest) {
            $attemptEnv = is_bool($event['data']['is_test'])
                ? ($event['data']['is_test'] ? EnvironmentGuard::SANDBOX : EnvironmentGuard::LIVE)
                : 'invalid';
        }

        if ($attemptEnv === '') {
            // Fail closed in live mode when a payment lacks an environment binding.
            // In sandbox mode, allow isolated PaymentMapper unit fixtures that omit _paymos_environment
            // (WebhookController always requires a non-empty _paymos_environment).
            if ($activeEnv !== EnvironmentGuard::SANDBOX) {
                return array('attempt' => '', 'active' => $activeEnv);
            }
            return null;
        }

        if ($hasEventIsTest && !EnvironmentGuard::matchesIsTest($event['data']['is_test'], $attemptEnv)) {
            $eventEnv = is_bool($event['data']['is_test'])
                ? ($event['data']['is_test'] ? EnvironmentGuard::SANDBOX : EnvironmentGuard::LIVE)
                : 'invalid';
            return array('attempt' => $eventEnv, 'active' => $activeEnv);
        }

        if (!EnvironmentGuard::isSettlementAllowed($attemptEnv, $activeEnv)) {
            return array('attempt' => $attemptEnv, 'active' => $activeEnv);
        }

        return null;
    }

    /**
     * invoice-late-payment: the one allowed effect of a late payment — a native payment note.
     * Marker per invoice (one order can outlive several invoices); it lands only after the note
     * call, so duplicates/redeliveries never write a second note.
     *
     * @param int $paymentId
     * @param array<string, mixed> $event
     */
    private function addPaidLateNote($paymentId, array $event)
    {
        $invoiceId = isset($event['data']['invoice_id']) && is_scalar($event['data']['invoice_id'])
            ? (string) $event['data']['invoice_id']
            : '';
        $marker = '_paymos_paid_late_note' . ($invoiceId !== '' ? ':' . $invoiceId : '');

        if (PaymentRepository::getMeta($paymentId, $marker) !== '') {
            Logger::info('Paymos paid-late note already recorded for this invoice.', array(
                'payment_id' => (string) $paymentId,
                'invoice_id' => $invoiceId,
            ));
            return;
        }

        PaymentRepository::insertNote($paymentId, __('Paymos: the customer finished paying for this order after the invoice closed. Check stock, then fulfil the order manually or refund the payment.', 'paymos-easy-digital-downloads'));
        PaymentRepository::updateMeta($paymentId, $marker, isset($event['event_id']) && is_scalar($event['event_id'])
            ? (string) $event['event_id']
            : '1');
    }

    /**
     * @param array<string, mixed> $event
     */
    private function isSafeToComplete($paymentId, array $event)
    {
        return AmountGuard::isSafeToComplete(
            PaymentRepository::getMeta($paymentId, '_paymos_invoice_amount'),
            PaymentRepository::getMeta($paymentId, '_paymos_invoice_currency'),
            PaymentRepository::amount($paymentId),
            PaymentRepository::currency($paymentId),
            $this->eventOrderField($event, 'amount'),
            $this->eventOrderField($event, 'currency')
        );
    }

    /**
     * @param array<string, mixed> $event
     */
    private function mismatchNote($paymentId, array $event)
    {
        return AmountGuard::mismatchSummary(
            PaymentRepository::getMeta($paymentId, '_paymos_invoice_amount'),
            PaymentRepository::getMeta($paymentId, '_paymos_invoice_currency'),
            PaymentRepository::amount($paymentId),
            PaymentRepository::currency($paymentId),
            $this->eventOrderField($event, 'amount'),
            $this->eventOrderField($event, 'currency')
        );
    }

    /**
     * @param array<string, mixed> $event
     */
    private function eventOrderField(array $event, $field)
    {
        return isset($event['data']['order'][$field]) && is_scalar($event['data']['order'][$field])
            ? (string) $event['data']['order'][$field]
            : '';
    }

    /**
     * Select the on-chain transfer (tx_hash + explorer_url) representing the
     * payment. Canonical location is data.payment.transfers; data.transfers
     * (top-level) is read only as a defensive fallback for any payload still
     * queued from an older server build. Prefer the latest confirmed transfer.
     * Returns empty strings when no transfers are present (sandbox/simulated).
     *
     * @param array<string, mixed> $event
     * @return array{tx_hash: string, explorer_url: string}
     */
    private function selectedTransfer(array $event)
    {
        $transfers = null;
        if (isset($event['data']['payment']['transfers']) && is_array($event['data']['payment']['transfers'])) {
            $transfers = $event['data']['payment']['transfers'];
        } elseif (isset($event['data']['transfers']) && is_array($event['data']['transfers'])) {
            $transfers = $event['data']['transfers'];
        }

        $confirmed = null;
        $latest = null;
        if ($transfers !== null) {
            foreach ($transfers as $transfer) {
                if (!is_array($transfer) || !isset($transfer['tx_hash']) || !is_string($transfer['tx_hash']) || $transfer['tx_hash'] === '') {
                    continue;
                }

                $latest = $transfer;
                $status = isset($transfer['status']) && is_string($transfer['status']) ? strtolower($transfer['status']) : '';
                if ($status === 'confirmed') {
                    $confirmed = $transfer;
                }
            }
        }

        $chosen = $confirmed !== null ? $confirmed : $latest;
        if ($chosen === null) {
            return array('tx_hash' => '', 'explorer_url' => '');
        }

        return array(
            'tx_hash' => (string) $chosen['tx_hash'],
            'explorer_url' => isset($chosen['explorer_url']) && is_string($chosen['explorer_url']) ? $chosen['explorer_url'] : '',
        );
    }

    /**
     * @param array<string, mixed> $event
     */
    private function fallbackTransactionId(array $event)
    {
        return isset($event['data']['invoice_id']) && is_scalar($event['data']['invoice_id']) ? (string) $event['data']['invoice_id'] : '';
    }

    /**
     * @param array<string, mixed> $event
     */
    private function recordEvent($paymentId, array $event, $eventType)
    {
        PaymentRepository::updateMeta($paymentId, '_paymos_last_event_type', $eventType);
        if (isset($event['event_id']) && is_scalar($event['event_id'])) {
            PaymentRepository::updateMeta($paymentId, '_paymos_last_event_id', (string) $event['event_id']);
        }
        // Paymos serializes timestamps as Unix seconds (int); fall back to
        // data.created_at when the envelope omits occurred_at.
        $ts = null;
        if (isset($event['occurred_at']) && is_numeric($event['occurred_at'])) {
            $ts = (int) $event['occurred_at'];
        } elseif (isset($event['data']['created_at']) && is_numeric($event['data']['created_at'])) {
            $ts = (int) $event['data']['created_at'];
        }
        if ($ts !== null) {
            PaymentRepository::updateMeta($paymentId, '_paymos_last_event_at', gmdate('c', $ts));
        }
    }

    /**
     * Recorded apart from the rest of the event, and only for an event that is
     * actually applied: a stale one must not overwrite the final status the
     * guard in apply() relies on.
     *
     * @param array<string, mixed> $event
     */
    private function recordStatus($paymentId, array $event)
    {
        if (isset($event['data']['status']) && is_scalar($event['data']['status'])) {
            PaymentRepository::updateMeta($paymentId, '_paymos_last_status', (string) $event['data']['status']);
            PaymentRepository::updateMeta($paymentId, '_paymos_applied_status', (string) $event['data']['status']);
        }
    }

    /**
     * ACTION_AWAITING_PAYMENT covers two very different situations: the customer paid
     * less than the invoice, or a payment that had been counted vanished in a chain
     * reorg. Only the first is the customer's to fix, so the note names the shortfall
     * whenever the server reported one.
     *
     * @param array<string, mixed> $event
     * @return string
     */
    private function awaitingPaymentNote(array $event)
    {
        $payment = isset($event['data']['payment']) && is_array($event['data']['payment'])
            ? $event['data']['payment']
            : array();
        $remaining = isset($payment['remaining']) && is_scalar($payment['remaining'])
            ? trim((string) $payment['remaining'])
            : '';
        $currency = isset($payment['currency']) && is_scalar($payment['currency'])
            ? trim((string) $payment['currency'])
            : '';

        if ($remaining === '' || !is_numeric($remaining) || (float) $remaining <= 0) {
            return __('Paymos is waiting for the payment again — a confirmed transfer was rolled back on-chain.', 'paymos-easy-digital-downloads');
        }

        return sprintf(
            /* translators: 1: outstanding amount, 2: token symbol such as USDT */
            __('Paymos received only part of the payment. %1$s %2$s is still outstanding — the payment stays pending until the customer sends the rest.', 'paymos-easy-digital-downloads'),
            $remaining,
            $currency !== '' ? $currency : __('in the invoice currency', 'paymos-easy-digital-downloads')
        );
    }

    private function wouldRollBackCompletePayment($action)
    {
        return in_array($action, array(
            StatusMapper::ACTION_CONFIRMING,
            StatusMapper::ACTION_AWAITING_PAYMENT,
            StatusMapper::ACTION_FAIL_ORDER,
            StatusMapper::ACTION_CANCEL_ORDER,
        ), true);
    }
}
