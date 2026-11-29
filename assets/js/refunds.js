(function ($) {
    'use strict';
    $(function () {
        var state = window.paymosEddRefunds, panel = $('#paymos-edd-refunds');
        if (!state || !panel.length) { return; }
        var labels = state.labels || {}, summary = $('<p>').appendTo(panel), status = $('<p role="status">').appendTo(panel);
        var buttons = {};
        ['full', 'overpayment'].forEach(function (mode) {
            buttons[mode] = $('<button type="button" class="button" disabled>').text(labels[mode]).appendTo(panel);
            buttons[mode].on('click', function () {
                buttons.full.prop('disabled', true); buttons.overpayment.prop('disabled', true);
                status.text(labels.pending || '');
                $.post(ajaxurl, {action: 'paymos_edd_refund', order_id: state.order_id, security: state.security,
                    mode: mode, paymos_refund_token: state.tokens[mode]}).done(function (response) {
                    if (response.data && response.data.paymos_refund) { window.location.reload(); return; }
                    status.text(response.data && response.data.message ? response.data.message : labels.request_failed); refresh();
                }).fail(function (xhr) {
                    var data = xhr.responseJSON && xhr.responseJSON.data;
                    status.text(data && data.message ? data.message : (labels.unknown || ''));
                    // Recover only an existing intent before permitting another attempt.
                    $.post(ajaxurl, {action: 'paymos_edd_refund', order_id: state.order_id, security: state.security,
                        mode: 'recover', paymos_refund_token: state.tokens[mode]})
                        .done(function (response) {
                            if (response.data && response.data.paymos_refund) { window.location.reload(); return; }
                            refresh();
                        }).fail(function () { refresh(); });
                });
                // Keep the same token after a timeout. A new click recovers this exact intent.
            });
        });
        function refresh() {
            $.post(ajaxurl, {action: 'paymos_edd_refund', order_id: state.order_id, security: state.security, mode: 'summary'})
                .done(function (response) {
                    if (!response.success) { status.text(response.data && response.data.message ? response.data.message : labels.request_failed); return; }
                    var value = response.data, asset = value.refund_asset || {};
                    var amountsKnown = value.full_refund_amount != null && value.overpayment_refund_amount != null;
                    summary.text((amountsKnown ? (labels.full) + ': ' + value.full_refund_amount + ' / '
                        + (labels.overpayment) + ': ' + value.overpayment_refund_amount : labels.server_calculates)
                        + ' ' + (asset.currency || '') + '/' + (asset.network || '')
                        + (value.sender_address ? ' → ' + value.sender_address : ''));
                    buttons.full.prop('disabled', value.can_refund_full !== true);
                    buttons.overpayment.prop('disabled', value.can_refund_overpayment !== true);
                }).fail(function (xhr) {
                    var data = xhr.responseJSON && xhr.responseJSON.data;
                    if (!status.text()) { status.text(data && data.message ? data.message : labels.request_failed); }
                });
        }
        if (typeof window.fetch === 'function') {
            var originalFetch = window.fetch;
            window.fetch = function (resource, init) {
                var body = init && init.body;
                var FormDataCtor = typeof window.FormData === 'function' ? window.FormData : (typeof FormData === 'function' ? FormData : null);
                var isRefundForm = FormDataCtor !== null && body instanceof FormDataCtor
                    && body.get('action') === 'edd_process_refund_form'
                    && String(body.get('order_id') || '') === String(state.order_id);
                if (!isRefundForm) {
                    return originalFetch.apply(window, arguments);
                }
                if (!body.has('paymos_refund_token')) {
                    body.append('paymos_refund_token', state.tokens.full);
                }
                return originalFetch.apply(window, arguments).then(function (response) {
                    if (!response || typeof response.clone !== 'function') {
                        return response;
                    }
                    return response.clone().json().then(function (json) {
                        if (!json || typeof json !== 'object') {
                            return response;
                        }
                        var data = json.data;
                        if (data && typeof data === 'object' && data.paymos_refund) {
                            if (typeof data.message === 'string') {
                                status.text(data.message);
                            }
                            window.location.reload();
                        }
                        if (json.success === false && data && typeof data === 'object' && typeof data.message === 'string') {
                            status.text(data.message);
                            var payload = JSON.stringify({ success: false, data: data.message });
                            var statusCode = typeof response.status === 'number' && response.status >= 200 && response.status <= 599 ? response.status : 200;
                            var ResponseCtor = typeof window.Response === 'function' ? window.Response : (typeof Response === 'function' ? Response : null);
                            if (ResponseCtor !== null) {
                                return new ResponseCtor(payload, {
                                    status: statusCode,
                                    statusText: response.statusText || '',
                                    headers: { 'Content-Type': 'application/json' }
                                });
                            }
                            return {
                                ok: Boolean(response.ok),
                                status: statusCode,
                                statusText: response.statusText || '',
                                headers: response.headers,
                                json: function () { return Promise.resolve({ success: false, data: data.message }); },
                                text: function () { return Promise.resolve(payload); }
                            };
                        }
                        return response;
                    }, function () {
                        return response;
                    });
                });
            };
        }
        $.ajaxPrefilter(function (options) {
            if (typeof options.data !== 'string') { return; }
            var data = new URLSearchParams(options.data);
            if (data.get('action') === 'edd_process_refund_form' && data.get('order_id') === String(state.order_id)) {
                data.set('paymos_refund_token', state.tokens.full); options.data = data.toString();
            }
        });
        $(document).ajaxComplete(function (event, xhr) {
            if (xhr.responseJSON && xhr.responseJSON.data && xhr.responseJSON.data.paymos_refund) { window.location.reload(); }
        });
        refresh();
    });
})(jQuery);
