/* wp-plugins/kaf-wp-connector/js/kaf-connector.js */
/* KAF Connector — admin dashboard interactions. */
jQuery(document).ready(function ($) {
    var $message = $('#kaf-message');

    function setMessage(type, text) {
        if (!text) {
            $message.removeClass('is-success is-error').empty();
            return;
        }
        $message
            .removeClass('is-success is-error')
            .addClass(type === 'success' ? 'is-success' : 'is-error')
            .text(text);
    }

    function setBusy($btn, busy, busyText) {
        if (!$btn || !$btn.length) return;
        if (busy) {
            $btn.data('orig-html', $btn.html());
            $btn.prop('disabled', true).addClass('is-busy').html(busyText || 'İşleniyor…');
        } else {
            var orig = $btn.data('orig-html');
            $btn.prop('disabled', false).removeClass('is-busy');
            if (orig) $btn.html(orig);
        }
    }

    // Bağlan
    $('#kaf-connect').on('click', function () {
        var $btn = $(this);
        var code = $.trim($('#kaf_connection_code').val());

        if (!code) {
            setMessage('error', 'Lütfen KAF Panel\'den aldığın eşleştirme anahtarını gir.');
            $('#kaf_connection_code').trigger('focus');
            return;
        }
        if (!/^KAF_[A-Za-z0-9_-]+$/.test(code)) {
            setMessage('error', 'Anahtar formatı hatalı görünüyor (KAF_ ile başlamalı).');
            return;
        }

        setBusy($btn, true, 'Bağlanıyor…');
        setMessage(null);

        $.ajax({
            url: kafConnector.ajaxurl,
            type: 'POST',
            data: {
                action: 'kaf_verify_connection',
                code: code,
                nonce: kafConnector.nonce
            }
        }).done(function (response) {
            if (response && response.success) {
                setMessage('success', 'Anahtar kaydedildi. Sayfa yenileniyor…');
                setTimeout(function () { location.reload(); }, 350);
            } else {
                var msg = (response && response.data) ? response.data : 'Bağlantı kurulamadı.';
                setMessage('error', msg);
                setBusy($btn, false);
            }
        }).fail(function () {
            setMessage('error', 'Sunucuyla iletişim kurulamadı. Tekrar dene.');
            setBusy($btn, false);
        });
    });

    // Enter ile bağlan
    $('#kaf_connection_code').on('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            $('#kaf-connect').trigger('click');
        }
    });

    // Bağlantıyı kes
    $('#kaf-disconnect').on('click', function () {
        if (!window.confirm('Bağlantıyı kesmek istediğine emin misin? KAF Panel bu siteye REST API üzerinden erişimi kaybeder.')) {
            return;
        }

        var $btn = $(this);
        setBusy($btn, true, 'Kesiliyor…');
        setMessage(null);

        $.ajax({
            url: kafConnector.ajaxurl,
            type: 'POST',
            data: {
                action: 'kaf_disconnect',
                nonce: kafConnector.nonce
            }
        }).done(function (response) {
            if (response && response.success) {
                location.reload();
            } else {
                setMessage('error', 'Bağlantı kesilemedi.');
                setBusy($btn, false);
            }
        }).fail(function () {
            setMessage('error', 'Sunucuyla iletişim kurulamadı.');
            setBusy($btn, false);
        });
    });

    // Rollback (Geri Al) — diff timeline event'inde
    $(document).on('click', '.kaf-rollback-btn', function () {
        var $btn = $(this);
        var $event = $btn.closest('.kaf-event');
        var postId = $event.data('post-id');
        var batchId = $event.data('batch-id');
        var idx = $event.data('mutation-index');

        if (!confirm('Bu mutation\'ı geri almak istediğine emin misin?\n\nÖnceki değer geri yüklenir. Bir sonraki KAF crawl\'ı tekrar deploy etmesin diye KAF Panel\'den de bu mutation\'ı devre dışı bırakman gerekebilir.')) {
            return;
        }

        setBusy($btn, true, 'Geri alınıyor…');

        $.ajax({
            url: kafConnector.ajaxurl,
            type: 'POST',
            data: {
                action: 'kaf_rollback_mutation',
                nonce: kafConnector.nonce,
                post_id: postId,
                batch_id: batchId,
                mutation_index: idx
            }
        }).done(function (response) {
            if (response && response.success) {
                $event.addClass('is-rolled-back');
                $btn.replaceWith(
                    '<span class="kaf-event-rolled-tag">' +
                        '<span class="dashicons dashicons-undo"></span> Geri Alındı <em>az önce</em>' +
                    '</span>'
                );
                setMessage('success', response.data.message || 'Geri alındı.');
                setTimeout(function () { setMessage(null); }, 3000);
            } else {
                var msg = (response && response.data) ? response.data : 'Geri alma başarısız.';
                setMessage('error', msg);
                setBusy($btn, false);
            }
        }).fail(function () {
            setMessage('error', 'Sunucuyla iletişim kurulamadı.');
            setBusy($btn, false);
        });
    });

    // Cross-sell upsell card — dismiss (60 gün gizle)
    $(document).on('click', '.kaf-upsell-close', function () {
        var $card = $(this).closest('.kaf-upsell');
        var version = $card.data('upsell-version') || 'v1';
        $card.fadeOut(220, function () { $card.remove(); });
        $.ajax({
            url: kafConnector.ajaxurl,
            type: 'POST',
            data: {
                action: 'kaf_upsell_dismiss',
                nonce: kafConnector.nonce,
                version: version
            }
        });
    });

    // Anahtarı kopyala (mask'a tıklayınca)
    $('.kaf-code').on('click', function () {
        var full = $(this).attr('data-full');
        if (!full) return;
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(full).then(function () {
                setMessage('success', 'Eşleştirme anahtarı kopyalandı.');
                setTimeout(function () { setMessage(null); }, 2200);
            });
        }
    }).css('cursor', 'pointer').attr('title', 'Kopyalamak için tıkla');
});
