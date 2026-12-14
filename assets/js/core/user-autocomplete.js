(function ($) {
    $(function () {
        // Generic user autocomplete for any .user-autocomplete-input
        $('.user-autocomplete-input').each(function () {
            var $input = $(this);
            var hiddenSelector = $input.data('user-autocomplete-for');
            var $hidden = hiddenSelector ? $(hiddenSelector) : $input.siblings('input[type="hidden"]');
            var clearSelector = $input.data('user-autocomplete-clear');
            var $clear = clearSelector ? $(clearSelector) : $input.siblings('.user-autocomplete-clear');
            $input.autocomplete({
                minLength: 2,
                source: function (request, response) {
                    // Every page that enqueues this script localizes PolyTransUserAutocomplete
                    // (server-side AJAX URL and nonce). There is no hardcoded fallback: a literal
                    // REST path breaks on subdirectory installs and plain permalinks.
                    if (typeof PolyTransUserAutocomplete === 'undefined' || !PolyTransUserAutocomplete.ajaxUrl) {
                        response([]);
                        return;
                    }
                    $.post(PolyTransUserAutocomplete.ajaxUrl, {
                        action: 'polytrans_search_users',
                        search: request.term,
                        nonce: PolyTransUserAutocomplete.nonce
                    }, function (data) {
                        if (data && data.success) {
                            response(data.data.users.map(function (u) {
                                return {
                                    label: u.label,
                                    value: u.label,
                                    id: u.id
                                };
                            }));
                        } else {
                            response([]);
                        }
                    }).fail(function () {
                        response([]);
                    });
                },
                select: function (event, ui) {
                    $input.val(ui.item.label);
                    $hidden.val(ui.item.id);
                    $clear.show();
                    return false;
                },
                change: function (event, ui) {
                    if (!ui.item) {
                        $input.val('');
                        $hidden.val('none');
                        $clear.hide();
                    }
                }
            });
            $clear.on('click', function () {
                $input.val('');
                $hidden.val('none');
                $clear.hide();
            });
        });
    });
})(jQuery);
