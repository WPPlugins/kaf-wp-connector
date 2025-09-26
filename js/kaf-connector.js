jQuery(document).ready(function($) {
    // Bağlan butonuna tıklandığında
    $('#kaf-connect').on('click', function() {
        var code = $('#kaf_connection_code').val();
        
        if(!code) {
            $('#kaf-message').html('<div class="notice notice-error"><p>Lütfen bir kod girin.</p></div>');
            return;
        }

        $.ajax({
            url: kafConnector.ajaxurl,
            type: 'POST',
            data: {
                action: 'kaf_verify_connection',
                code: code,
                nonce: kafConnector.nonce
            },
            success: function(response) {
                if(response.success) {
                    location.reload();
                } else {
                    $('#kaf-message').html('<div class="notice notice-error"><p>' + response.data + '</p></div>');
                }
            }
        });
    });

    // Bağlantıyı kes butonuna tıklandığında
    $('#kaf-disconnect').on('click', function() {
        if(confirm('Bağlantıyı kesmek istediğinizden emin misiniz?')) {
            $.ajax({
                url: kafConnector.ajaxurl,
                type: 'POST',
                data: {
                    action: 'kaf_disconnect',
                    nonce: kafConnector.nonce
                },
                success: function(response) {
                    if(response.success) {
                        location.reload();
                    }
                }
            });
        }
    });
});