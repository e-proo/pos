(function(dialog_support, $) {

    let btn_id, dialog_ref;

    const hide = function() {
        dialog_ref && dialog_ref.close();
    };

    const clicked_id = function() {
        return btn_id;
    };

    const submit = function(button_id) {
        return function(dlog_ref) {
            if (dlog_ref.getModal().hasClass('pos-dialog-preparing')) return false;
            const form = $('form', dlog_ref.$modalBody).first();
            const validator = form.data('validator');
            const submitted = validator && validator.formSubmitted;

            btn_id = button_id;
            dialog_ref = dlog_ref;

            if (button_id == 'submit' && (!submitted && btn_id != "btnNew")) {
                form.submit();
                validator.valid() && $('#submit').prop('disabled', true).css('opacity', 0.5);
            }
            return false;
        }
    };

    const button_class = {
        'submit' : 'btn-primary',
        'delete' : 'btn-danger'
    };

    const init = function(selector) {

        const buttons = function(event) {
            const buttons = [];
            let dialog_class = 'modal-dlg';
            $.each($(this).attr('class').split(/\s+/), function(classIndex, className) {
                const width_class = className.split("modal-dlg-");
                if (width_class && width_class.length > 1) {
                    dialog_class = className;
                }
            });

            const has_new_btn = "btnNew" in $(this).data();
            const target = String($(this).attr('href') || $(this).data('href') || '');
            // Item editors contain keyboard-wedge scanner fields. A scanner's
            // trailing Enter must never activate a dialog footer hotkey.
            const itemEditor = /(?:^|\/)items\/view(?:[/?#]|$)/.test(target);
            $.each($(this).data(), function(name, value) {
                const btn_class = name.split("btn");
                if (btn_class && btn_class.length > 1) {
                    const btn_name = btn_class[1].toLowerCase();
                    const is_submit = btn_name == 'submit';
                    const is_new = btn_name === 'new';
                    const is_enter = has_new_btn ? is_new: is_submit;
                    buttons.push({
                        id: btn_name,
                        label: value,
                        cssClass: button_class[btn_name],
                        hotkey: is_enter && !itemEditor ? 13 : undefined, // Enter
                        action: submit(btn_name)
                    });
                }
            });

            !buttons.length && buttons.push({
                id: 'close',
                label: lang.line('common_close'),
                cssClass: 'btn-primary',
                action: function(dialog_ref) {
                    dialog_ref.close();
                }
            });
            return { buttons: buttons.sort(function(a, b) {
                return ($(b).text()) < ($(a).text()) ? -1 : 1;
            }), cssClass: dialog_class};
        };

        const add_content_buttons = function(dialog_ref, $content) {
            $content.find('[data-dialog-button]').each(function() {
                const $marker = $(this);
                const id = $marker.attr('id');

                dialog_ref.getButtons().unshift({
                    id: id,
                    label: $marker.data('label'),
                    cssClass: $marker.data('css-class') || 'btn-default',
                    action: function() {
                        $content.trigger('dialog-button:click', [id]);
                        return false;
                    }
                });

                $marker.remove();
            });

            dialog_ref.updateButtons();
        };

        // A modern write dialog owns one shell for loading, ready and failure.
        // Keep the fragment inert and its actions disabled until the synchronous
        // form system, fragment scripts and a paint have completed.
        const open_prepared = function($link, options) {
            const text = (key) => document.querySelector('meta[name="pos-dialog-' + key + '"]')?.content || '';
            const stage = $('<div class="pos-dialog-stage"></div>');
            const status = $('<div class="pos-dialog-status" role="status"></div>');
            const fragment = $('<div class="pos-dialog-fragment" inert aria-hidden="true" aria-busy="true"></div>');
            stage.append(status, fragment);
            const original = options.buttons;
            const cancel = {id: 'pos-dialog-wait-cancel', label: text('cancel'), cssClass: 'btn-default', action: (dialog) => dialog.close()};
            const waiting = () => [cancel, ...original.map(button => $.extend({}, button, {enabled: false}))];
            let dialog, pending, closed = false, generation = 0;

            const close = () => {
                closed = true;
                ++generation;
                pending?.abort();
            };
            const isCurrent = run => !closed && run === generation && dialog.isOpened();
            const showFailure = (run) => {
                if (!isCurrent(run)) return;
                fragment.empty().attr({'inert': '', 'aria-hidden': 'true', 'aria-busy': 'false'});
                dialog.setButtons(waiting());
                dialog.getModalFooter().find('.bootstrap-dialog-footer-buttons').removeAttr('inert aria-disabled');
                status.empty().attr('role', 'alert')
                    .append($('<p></p>').text(text('failed')),
                        $('<button type="button" class="btn btn-default pos-dialog-retry"></button>').text(text('retry')).on('click', load));
                status.find('button').trigger('focus');
            };
            const load = () => {
                const run = ++generation;
                status.empty().attr('role', 'status')
                    .append($('<span class="pos-dialog-spinner" aria-hidden="true"></span>'), $('<p></p>').text(text('loading')));
                fragment.attr({'inert': '', 'aria-hidden': 'true', 'aria-busy': 'true'});
                dialog.setButtons(waiting());
                pending = $.get($link.attr('href') || $link.data('href'))
                    .done(data => {
                        if (!isCurrent(run)) return;
                        try {
                            // Never inject a redirected login or full error
                            // document into a write dialog.
                            if (typeof data !== 'string' || /^\s*<(?:!doctype|html)\b/i.test(data)) {
                                showFailure(run);
                                return;
                            }
                            const parsed = new DOMParser().parseFromString(data, 'text/html');
                            if (!parsed.querySelector('form') || parsed.querySelector('#login-form') ||
                                typeof window.PosFormSystem?.prepare !== 'function') {
                                showFailure(run);
                                return;
                            }
                            fragment.html(data);
                            // Install real content buttons before the fragment's
                            // document-ready handlers register their callbacks.
                            dialog.setButtons(original.slice());
                            add_content_buttons(dialog, fragment);
                            const footer = dialog.getModalFooter().find('.bootstrap-dialog-footer-buttons');
                            footer.attr({'inert': '', 'aria-disabled': 'true'});
                            window.PosFormSystem.prepare(fragment[0]);
                            // jQuery ready callbacks are asynchronous. Wait one
                            // task and two frames before exposing the controls.
                            setTimeout(() => requestAnimationFrame(() => requestAnimationFrame(() => {
                                if (!isCurrent(run)) return;
                                try {
                                    window.PosFormSystem.prepare(fragment[0]);
                                    status.remove();
                                    fragment.removeAttr('inert aria-hidden aria-busy');
                                    dialog.getModal().removeClass('pos-dialog-preparing');
                                    footer.removeAttr('inert aria-disabled');
                                    if (!dialog.getModal()[0].contains(document.activeElement)) dialog.getModal().trigger('focus');
                                } catch (error) {
                                    showFailure(run);
                                }
                            })), 0);
                        } catch (error) {
                            showFailure(run);
                        }
                    })
                    .fail((request, reason) => {
                        if (reason !== 'abort') showFailure(run);
                    });
            };
            dialog = BootstrapDialog.show($.extend({}, options, {
                title: $link.attr('title'),
                cssClass: options.cssClass + ' pos-dialog-managed pos-dialog-preparing',
                message: stage,
                buttons: waiting(),
                onhide: close
            }));
            const modal = dialog.getModal()[0];
            // Cover implicit submit and BootstrapDialog's Enter hotkey without
            // trapping keyboard users on a loader, retry or close control.
            let heldEnter = false;
            const blockPreparing = event => {
                const preparing = modal.classList.contains('pos-dialog-preparing');
                const blockedEnter = event.key === 'Enter' &&
                    !event.target.closest('.pos-dialog-retry, #pos-dialog-wait-cancel, .bootstrap-dialog-close-button button');
                if (preparing && event.type === 'keydown' && blockedEnter) heldEnter = true;
                if ((preparing && (event.type === 'submit' || blockedEnter)) ||
                    (event.type === 'keyup' && event.key === 'Enter' && heldEnter)) {
                    if (event.type === 'keyup') heldEnter = false;
                    event.preventDefault();
                    event.stopImmediatePropagation();
                }
            };
            modal.addEventListener('keydown', blockPreparing, true);
            modal.addEventListener('keyup', blockPreparing, true);
            modal.addEventListener('submit', blockPreparing, true);
            load();
        };

        $(selector).each(function(index, $element) {

            return $(selector).off('click').on('click', function(event) {
                let $link = $(event.target);
                $link = !$link.is("a, button") ? $link.parents("a, button") : $link ;
                const options = buttons.call(this, event);
                if (document.body.classList.contains('pos-modern') && options.buttons.some(button => button.id === 'submit' || button.id === 'new')) {
                    open_prepared($link, options);
                    return false;
                }
                let dialog_ref;
                dialog_ref = BootstrapDialog.show($.extend({
                    title: $link.attr('title'),
                    message: (function() {
                        const node = $('<div></div>');
                        $.get($link.attr('href') || $link.data('href'), function(data) {
                            node.html(data);
                            add_content_buttons(dialog_ref, node);
                        });
                        return node;
                    })
                }, options));

                return false;
            });
        });
    };

    $.extend(dialog_support, {
        init: init,
        submit: submit,
        hide: hide,
        clicked_id: clicked_id
    });

})(window.dialog_support = window.dialog_support || {}, jQuery);

(function(table_support, $) {

    let enable_actions = function(callback) {
        return function() {
            const selection_empty = selected_rows().length == 0;
            $("#toolbar button:not(.dropdown-toggle)").attr('disabled', selection_empty);
            typeof callback == 'function' && callback();
        }
    };

    const table = function() {
        return $("#table").data('bootstrap.table');
    }

    const selected_ids = function () {
        return $.map(table().getSelections(), function (element) {
            return element[options.uniqueId || 'id'] !== '-' ? element[options.uniqueId || 'id'] : null;
        });
    };

    const selected_rows = function () {
        return $("#table td input:checkbox:checked").parents("tr");
    };

    const row_selector = function(id) {
        return "tr[data-uniqueid='" + id + "']";
    };

    const rows_selector = function(ids) {
        const selectors = [];
        ids = ids instanceof Array ? ids : ("" + ids).split(":");
        $.each(ids, function(index, element) {
            selectors.push(row_selector(element));
        });
        return selectors;;
    };

    const highlight_row = function (id, color) {
        $(rows_selector(id)).each(function(index, element) {
            const original = $(element).css('backgroundColor');
            $(element).find("td").animate({backgroundColor: color || '#e1ffdd'}, "slow", "linear")
                .animate({backgroundColor: color || '#e1ffdd'}, 5000)
                .animate({backgroundColor: original}, "slow", "linear");
        });
    };

    const do_action = function(action) {
        return function (url, ids) {
            if (confirm($.fn.bootstrapTable.defaults.formatConfirmAction(action))) {
                $.post((url || options.resource) + '/' + action, {'ids[]': ids || selected_ids()}, function (response) {
                    // Delete was successful, remove checkbox rows
                    if (response.success) {
                        if (options) {
                            const selector = ids ? row_selector(ids) : selected_rows();
                            table().collapseAllRows();
                            $(selector).each(function (index, element) {
                                $(this).find("td").animate({backgroundColor: "green"}, 1200, "linear")
                                    .end().animate({opacity: 0}, 1200, "linear", function () {
                                    table().remove({
                                        field: options.uniqueId,
                                        values: selected_ids()
                                    });
                                    if (index == $(selector).length - 1) {
                                        refresh();
                                        enable_actions();
                                    }
                                });
                            });
                        } else {
                            location.reload();
                        }
                        $.notify(response.message, {type: 'success'});
                    } else {
                        $.notify(response.message, {type: 'danger'});
                    }
                }, "json");
            } else {
                return false;
            }
        };
    };

    let load_success = function(callback) {
        return function(response) {
            typeof options.load_callback == 'function' && options.load_callback();
            options.load_callback = undefined;
            dialog_support.init("a.modal-dlg");
            typeof callback == 'function' && callback.call(this, response);
        }
    };

    let options;

    const toggle_column_visibility = function() {
        if (localStorage[options.employee_id]) {
            const user_settings = JSON.parse(localStorage[options.employee_id]);
            user_settings[options.resource] && $.each(user_settings[options.resource], function(index, element) {
                element ? table().showColumn(index) : table().hideColumn(index);
            });
        }
    };

    const init = function (_options) {
        options = _options;
        enable_actions = enable_actions(options.enableActions);
        load_success = load_success(options.onLoadSuccess);
        const export_suffix = new Date().toISOString().slice(0, 16).replace(/(-|\s*|T|:)*/g,"");
        $('#table')
            .addClass("table-striped")
            .addClass("table-bordered")
            .bootstrapTable($.extend(options, {
            columns: options.headers,
            stickyHeader: options.stickyHeader ?? true,
            url: options.resource + '/search',
            sidePagination: 'server',
            selectItemName: 'btSelectItem',
            pageSize: options.pageSize,
            pagination: true,
            search: options.resource || false,
            showColumns: true,
            clickToSelect: true,
            showExport: true,
            exportDataType: 'basic',
            exportOptions: {
                fileName: options.resource.replace(/.*\/(.*?)$/g, '$1') + "_" + export_suffix
            },
            onPageChange: function(response) {
                load_success(response);
                enable_actions();
            },
            toolbar: '#toolbar',
            uniqueId: options.uniqueId || 'id',
            trimOnSearch: false,
            onCheck: enable_actions,
            onUncheck: enable_actions,
            onCheckAll: enable_actions,
            onUncheckAll: enable_actions,
            onLoadSuccess: function(response) {
                load_success(response);
                enable_actions();
            },
            onColumnSwitch : function(field, checked) {
                let user_settings = localStorage[options.employee_id];
                user_settings = (user_settings && JSON.parse(user_settings)) || {};
                user_settings[options.resource] = user_settings[options.resource] || {};
                user_settings[options.resource][field] = checked;
                localStorage[options.employee_id] = JSON.stringify(user_settings);
                dialog_support.init("a.modal-dlg");
            },
            loadingTemplate: function (loadingMessage) {
                return '<div class="loading-message text-center"><span class="glyphicon glyphicon-refresh glyphicon-refresh-animate"></span><span role="status">' + loadingMessage + '</span></div>';
            },
            loadingFontSize: '1em',
            queryParamsType: 'limit',
            iconSize: 'sm',
            silentSort: true,
            paginationVAlign: 'bottom',
            escape: true
        }));
        enable_actions();
        init_delete();
        init_restore();
        toggle_column_visibility();
        dialog_support.init("button.modal-dlg");
    };

    const init_delete = function (confirmMessage) {
        $("#delete").click(function(event) {
            do_action("delete")();
        });
    };

    const init_restore = function (confirmMessage) {
        $("#restore").click(function(event) {
            do_action("restore")();
        });
    };

    const refresh = function() {
        table().refresh();
    }

    const submit_handler = function(url) {
        return function (resource, response) {
            const id = response.id !== undefined ? response.id.toString() : "";
            if (!response.success) {
                $.notify(response.message, { type: 'danger' });
            } else {
                const message = response.message;
                const selector = rows_selector(response.id);
                const rows = $(selector.join(",")).length;
                if (rows > 0 && rows < 15) {
                    const ids = id.split(":");
                    $.get([url || resource + '/row', id].join("/"), {}, function (response) {
                        $.each(selector, function (index, element) {
                            const id = $(element).data('uniqueid');
                            table().updateByUniqueId({id: id, row: response[id] || response});
                        });
                        dialog_support.init("a.modal-dlg");
                        highlight_row(ids);
                    }, 'json');
                } else {
                    // Call hightlight function once after refresh
                    options.load_callback = function () {
                        enable_actions();
                        highlight_row(id);
                    };
                    refresh();
                }
                $.notify(message, {type: 'success' });
            }
            return false;
        };
    };

    const handle_submit = submit_handler();

    $.extend(table_support, {
        submit_handler: function(url) {
            this.handle_submit = submit_handler(url);
        },
        handle_submit: handle_submit,
        init: init,
        do_delete: do_action("delete"),
        do_restore: do_action("restore"),
        refresh : refresh,
        selected_ids : selected_ids,
    });

})(window.table_support = window.table_support || {}, jQuery);

(function(form_support, $) {

    form_support.error = {
        errorClass: "has-error",
        errorLabelContainer: "#error_message_box",
        wrapper: "li",
        highlight: function (e) {
            $(e).closest('.form-group').addClass('has-error');
        },
        unhighlight: function (e) {
            $(e).closest('.form-group').removeClass('has-error');
        }
    };

    form_support.handler = $.extend({

        submitHandler: function(form) {
            $(form).ajaxSubmit({
                success: function(response)
                {
                    $.notify(response.message, { type: response.success ? 'success' : 'danger' });
                },
                dataType: 'json'
            });
        },

        rules:
        {

        },

        messages:
        {

        }
    }, form_support.error);

})(window.form_support = window.form_support || {}, jQuery);

function number_sorter(a, b) {
    a = +a.replace(/[^\-0-9]+/g, '');
    b = +b.replace(/[^\-0-9]+/g, '');
    return a - b;
}
