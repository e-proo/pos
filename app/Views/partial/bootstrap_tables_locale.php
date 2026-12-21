<?php
/**
 * @var string $controller_name
 * @var string|null $editable
 */
?>

(function($) {
    'use strict';

    $.fn.bootstrapTable.locales['<?= current_language_code() ?>'] = {
        formatLoadingMessage: function() {
            return "<?= lang('Bootstrap_tables.loading') ?>";
        },
        formatRecordsPerPage: function(pageNumber) {
            return "<?= lang('Bootstrap_tables.rows_per_page') ?>".replace('{0}', pageNumber);
        },
        formatShowingRows: function(pageFrom, pageTo, totalRows) {
            return "<?= lang('Bootstrap_tables.page_from_to') ?>".replace('{0}', pageFrom).replace('{1}', pageTo).replace('{2}', totalRows);
        },
        formatSearch: function() {
            return "<?= lang('Common.search') ?>";
        },
        formatNoMatches: function() {
            return "<?= preg_match('(customers|suppliers|employees)', $controller_name)
                        ? lang('Common.no_persons_to_display')
                        : lang(ucfirst($editable ?? $controller_name) . '.no_' . $controller_name . '_to_display') ?>";
        },
        formatPaginationSwitch: function() {
            return "<?= lang('Bootstrap_tables.hide_show_pagination') ?>";
        },
        formatSRPaginationPreText: function() {
            return <?= json_encode(lang('ReceivableAging.previous'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        },
        formatSRPaginationNextText: function() {
            return <?= json_encode(lang('ReceivableAging.next'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        },
        formatRefresh: function() {
            return "<?= lang('Bootstrap_tables.refresh') ?>";
        },
        formatToggle: function() {
            return "<?= lang('Bootstrap_tables.toggle') ?>";
        },
        formatColumns: function() {
            return "<?= lang('Bootstrap_tables.columns') ?>";
        },
        formatAllRows: function() {
            return "<?= lang('Bootstrap_tables.all') ?>";
        },
        formatConfirmAction: function(action) {
            if (action == "delete") {
                return "<?= lang(ucfirst($editable ?? $controller_name) . '.confirm_delete') ?>";
            } else {
                return "<?= lang(ucfirst($editable ?? $controller_name) . '.confirm_restore') ?>";
            }
        }
    };

    $.extend($.fn.bootstrapTable.defaults, $.fn.bootstrapTable.locales["<?= current_language_code() ?>"], {
        exportTypes: <?= json_encode(\App\Libraries\TableExportPolicy::formats()) ?>
    });

})(jQuery);
