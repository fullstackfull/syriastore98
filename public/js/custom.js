$.ajaxSetup({
    headers: {
        'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
    }
});

var site_url = $('meta[name="base-url"]').attr('content');

/* THE DATATABLE EMPTY STATE.  P2.5-WAVE-6a
   =================================================================================================
   WHAT THE 19 MERCHANT TABLES USED TO SHOW WHEN THEY HELD NOTHING. simple-datatables renders
   `<tr><td class="dataTables-empty" colspan="N">{label}</td></tr>` from `setMessage()`, with the
   colspan taken from the live heading count -- so the row itself was always correct. Two things
   about it were not:

     * the label was the library's hard-coded ENGLISH `"No Data Found"`. Measured: `noRows` is
       overridden nowhere in this repository, so an Arabic merchant read English on every empty
       table in the product.
     * `td.dataTables-empty` is styled in NEITHER first-party sheet, so it inherited the row
       treatment -- bare text at body size, start-aligned, in the body colour. A merchant with no
       orders saw a table head and one line of English.

   WHY THE FIX IS HERE AND NOT `@forelse`/`@empty` IN THE VIEWS. That was the first approach and it
   is WRONG for these tables: simple-datatables initialises every `.dataTable` and REBUILDS the
   tbody from the rows it parsed, so a hand-written empty row becomes a DATA row -- counted in
   "Showing 1 to 1 of 1 entries", sortable, and searchable. The library already has an empty state;
   it needed words and a treatment, not a second mechanism beside it.

   THE MARKUP IS THE PROJECT'S OWN. `setMessage` injects its label with `html:`, so the label can
   carry the same structure as `resources/views/components/ss/empty.blade.php` -- icon, title,
   subtitle -- and the `.ss-empty` rules in store-syria-ds.css then style it in both themes with no
   new CSS vocabulary. The strings are escaped before they are injected even though they come from
   first-party translation files: a label is still being used as HTML, and the escape costs nothing.

   THE WORDS COME FROM `<body data-ss-dt-*>`, written by `layouts/app.blade.php:421-428` through
   `__()`. See the comment beside that body tag for why an attribute there and not a `<head>` meta.

   ONE INIT SITE, 19 TABLES. `partision/footerlink.blade.php:72,80` loads the library and this file,
   and `layouts/app.blade.php:785` includes it, so this is the only place any `.dataTable` in the
   merchant admin is constructed -- measured: 17 tables across 14 first-party views, plus two in
   vendored modules (`SMS/.../notification_templates/index.blade.php`,
   `RewardClubPoint/.../clubPointTransections.blade.php`) which render inside this same layout and
   so are served by it too. `new simpleDatatables.DataTable` appears ZERO times anywhere else in
   `resources/views/` or `packages/workdo/`, so there is no second construction site to keep in
   step. (`packages/workdo/LandingPage/.../simple-datatables.js` is a second COPY of the library,
   not a table, and nothing in the merchant admin loads it.) */
function ssDataTableEscape(text) {
    return $('<div>').text(text == null ? '' : text).html();
}

function ssDataTableEmptyMarkup(title, body, icon) {
    if (!title) {
        return null;
    }
    var html = '<div class="ss-scope ss-empty">'
        + '<div class="ss-empty__icon" aria-hidden="true"><i class="ti ti-' + icon + '"></i></div>'
        + '<div class="ss-empty__body">'
        + '<p class="ss-empty__title">' + ssDataTableEscape(title) + '</p>';
    if (body) {
        html += '<p class="ss-page-header__subtitle">' + ssDataTableEscape(body) + '</p>';
    }
    return html + '</div></div>';
}

/* Returns only the labels it can actually source. An absent meta -- a view reached through another
   layout -- leaves that key out, so the library keeps its own default rather than rendering
   "undefined" or an empty state with no words in it. */
/* READ FROM `<body data-ss-dt-*>`, NOT FROM A `<head>` META, and that is a correction.
   The first version of this reached for `<meta name="dt-*">` reasoning from `base-url` --
   the wrong precedent, because `base-url` and `csrf-token` are transport facts and these are
   user-facing copy. This codebase had already answered the localised-copy question twice, both
   times with a `data-ss-*` attribute on the element that consumes it:
   `layouts/app.blade.php:420` (`data-ss-label-table-options`, read by store-syria-ds.js:1683)
   and `partision/command-palette.blade.php:35-38` (four `data-ss-*-text` strings). */
function ssDataTableLabels() {
    var body = document.body;
    var read = function (name) {
        return (body && body.getAttribute('data-ss-dt-' + name)) || '';
    };
    var labels = {};
    var noRows = ssDataTableEmptyMarkup(read('no-rows'), read('no-rows-body'), 'inbox');
    // `zoom-cancel`, NOT `search-off`. The first version used `search-off`, which READS correctly
    // and DOES NOT EXIST in the bundled tabler-icons.min.css -- so the no-results state rendered
    // an empty circle where its icon should be. The DOM probe beside this said "ok": the <i>
    // element was there with the right class, and a class that matches no `:before` rule is
    // invisible, not absent. Found by LOOKING at the capture. A test now asserts every icon name
    // here resolves in the shipped font.
    var noResults = ssDataTableEmptyMarkup(read('no-results'), read('no-results-body'), 'zoom-cancel');

    if (noRows) {
        labels.noRows = noRows;
    }
    if (noResults) {
        labels.noResults = noResults;
    }

    // The table's own furniture. Plain strings, NOT markup: the library puts `placeholder` in an
    // input attribute and substitutes `{select}` / `{start}` / `{end}` / `{rows}` inside the other
    // two, so HTML here would be escaped by the attribute or would break the substitution.
    $.each({ search: 'placeholder', 'per-page': 'perPage', info: 'info' }, function (attr, key) {
        var value = read(attr);
        if (value) {
            labels[key] = value;
        }
    });

    return labels;
}

/* Both table libraries name their search box by its placeholder only, which goes away with the first letter. And
   Bootstrap takes the `title` off a control to make a tooltip of it, but gives it back as `aria-label` only to a control
   with no text at all: the line breaks round our icons count as text, so those controls were left without a name. */
function ssNameControls() {
    var search = document.body.getAttribute('data-ss-dt-search');
    if (search) {
        $('.dataTable-input, .dataTables_filter input').not('[aria-label]').attr('aria-label', search);
    }
    $('a, button').not('[aria-label], [aria-labelledby]').each(function () {
        if ($.trim($(this).text()) || $(this).find('img[alt!=""]').length) {
            return;
        }
        var titled = $(this).is('[data-bs-original-title], [title]') ? $(this) : $(this).find('[data-bs-original-title], [title]').first();
        var name = titled.attr('data-bs-original-title') || titled.attr('title');
        if (name) {
            $(this).attr('aria-label', name);
        }
    });
}
$(document).on('init.dt draw.dt shown.bs.modal ajaxComplete', function () {
    setTimeout(ssNameControls, 0);
});

$(document).ready(function () {
    comman_function();
    daterange();
    /* The lists that the server fills are built by DataTables, which adds this same class and has already run by now:
       they came out with two search boxes, two page-size menus and two pairs of sorting arrows. */
    const tables = $(".dataTable").filter(function () {
        return !($.fn.dataTable && $.fn.dataTable.isDataTable(this));
    });
    if (tables.length > 0) {
        tables.each(function() {
            new simpleDatatables.DataTable(this, { labels: ssDataTableLabels() });
        });
      //  const dataTable = new simpleDatatables.DataTable(".dataTable");
    }
    if ($(".dataTable-5").length > 0) {
        const dataTable = new simpleDatatables.DataTable(".dataTable-5", {
            labels: ssDataTableLabels()
        })

    }
    if ($(".dataTable-6").length > 0) {
        const dataTable = new simpleDatatables.DataTable(".dataTable-6", {
            labels: ssDataTableLabels()
        })
    }
    ssNameControls();
});


$(document).on('input', '.autogrow', function () {
    $(this).height("auto").height($(this)[0].scrollHeight - 18);
});

$(document).on('click', 'a[data-ajax-popup="true"], button[data-ajax-popup="true"], div[data-ajax-popup="true"]', function () {

    var title = $(this).data('title');
    var size = ($(this).attr('data-size') == '') ? 'md' : $(this).attr('data-size');
    var url = $(this).data('url');
    $("#commanModel .modal-title").text(title); /* P1-SEC-80 round 4: a title is text, whatever a data-title attribute holds */
    $("#commanModel .modal-dialog").removeClass('modal-lg').removeClass('modal-md').removeClass('modal-sm');
    $("#commanModel .modal-dialog").addClass('modal-' + size);

    $.ajax({
        url: url,
        success: function (data) {
            $('#commanModel .modal-body').html(data);
            $("#commanModel").modal('show');
            $('#loader').fadeOut();
            $('#theme_id').trigger('change');

            // Product Page
            $('#enable_product_variant').trigger('change');
            $('#variant_tag').trigger('change');
            $('#maincategory').trigger('change');

            // Review Page
            $('#category_id').trigger('change');

            // coupone Code Page
            $('.code').trigger('click');

            comman_function();
        },
        error: function (data) {
            data = data.responseJSON;
        }
    });

});

$(document).on('click', 'a[data-ajax-popup-over="true"], button[data-ajax-popup-over="true"], div[data-ajax-popup-over="true"]', function () {
    var title = $(this).data('title');
    var size = ($(this).attr('data-size') == '') ? 'md' : $(this).attr('data-size');
    var url = $(this).data('url');
    $("#commanModelOver .modal-title").text(title); /* P1-SEC-80 round 4 */
    $("#commanModelOver .modal-dialog").removeClass('modal-lg').removeClass('modal-md').removeClass('modal-sm');
    $("#commanModelOver .modal-dialog").addClass('modal-' + size);
    $.ajax({
        url: url,
        success: function (data) {
            $('#commanModelOver .modal-body').html(data);
            $("#commanModelOver").modal('show');
            $('#loader').fadeOut();
            $('#theme_id').trigger('change');

            // Product Page
            $('#enable_product_variant').trigger('change');
            $('#variant_tag').trigger('change');
            $('#maincategory').trigger('change');

            // Review Page
            $('#category_id').trigger('change');

            // coupone Code Page
            $('.code').trigger('click');

            comman_function();
        },
        error: function (data) {
            data = data.responseJSON;
        }
    });

});

$(document).on('click', '.show_confirm', function (e) {
    /*
     * F204 -- CANCEL THE CLICK, BEFORE ANYTHING ELSE.
     *
     * SweetAlert is asynchronous: `fire()` returns a promise and the `.then()` below runs on a
     * later tick. Without this line the click's OWN default action completes first, so a trigger
     * that is a `type="submit"` inside the form submits it immediately -- and the row is deleted
     * whether the merchant presses Yes or No. The dialog becomes a picture of a question that has
     * already been answered, which is the defect F184 exists to prevent, reached through a
     * different door.
     *
     * Measured blast radius rather than assumed: 65 `.show_confirm` triggers across 55 views. For
     * a `type="button"` trigger (21 of the 30 single-line ones) there is no default action and
     * this is a no-op -- which is why the defect survived. For the 7 anchors, every one is
     * `href="#"` or `#!`, so it suppresses a jump to the top of the page, an improvement. The two
     * that needed it are `setting/webhook_setting.blade.php` and
     * `setting/pixel_field_setting.blade.php`, and the confirm branch below already calls
     * `form.submit()` itself, so nothing is lost by stopping the native one.
     */
    e.preventDefault();

    var form = $(this).closest("form");
    var title = $(this).attr("data-confirm");
    var text = $(this).attr("data-text");
    var yes = $(this).attr("data-text-yes");
    var no = $(this).attr("data-text-no");
    if (title == '' || title == undefined) {
        title = "Are you sure?";
    }
    if (text == '' || text == undefined) {
        text = "This action can not be undone. Do you want to continue?";
    }
    if (yes == '' || yes == undefined) {
        yes = "Yes";
    }
    if (no == '' || no == undefined) {
        no = "No";
    }
    /*
     * P2.5-PKG-I -- THE COLOURS ARE INVERTED ON A DESTRUCTIVE DIALOG, AND THIS IS OPT-IN REPAIR.
     *
     * The default below paints the CONFIRM button -- the one that submits the DELETE form --
     * `btn-success` (green), and the CANCEL button -- the one that does nothing -- `btn-danger`
     * (red). So on a delete confirmation the eye is pulled to the safe action and the destructive
     * one reads as the mild choice. Seen in a capture of the abandoned-cart dialog before anyone
     * went looking for it.
     *
     * IT IS NOT CHANGED GLOBALLY, and that is deliberate rather than timid. Measured: 123
     * `.show_confirm` triggers across 107 views. 91 are demonstrably inside a DELETE form, and the
     * other 32 are UNRESOLVED rather than known-safe -- the detector's window simply did not reach
     * their `Form::open`, which is how `customer/action.blade.php` landed in that bucket despite
     * being a DELETE form I had just edited. Flipping a colour for 123 dialogs on a measurement I
     * know to be imprecise is not a repair, it is a guess with wide reach.
     *
     * So a trigger OPTS IN with `data-confirm-tone="danger"` and gets the correct pairing; every
     * trigger that does not is byte-for-byte unaffected. Same shape as the per-trigger
     * `data-text-yes`/`-no` labels in the same package, and for the same reason: the repo-wide
     * sweep is a separate slice with its own evidence.
     */
    var tone = $(this).attr("data-confirm-tone");
    /*
     * THE OPT-IN PATH USES THE DESIGN SYSTEM'S BUTTONS, NOT THE VENDORED `.btn` VARIANTS, and
     * that is a correction to my own first attempt rather than a preference. The first version of
     * this opt-in used `btn btn-danger` / `btn btn-secondary`, and the dark-mode capture showed
     * the confirm button with NO VISIBLE LABEL. Measured in the running page:
     *
     *   btn btn-danger       #E8EAED on rgba(255,174,189,.41) over white  ->   1.04:1  FAIL
     *   btn btn-secondary    #A7ABB2 on rgba(108,117,125,.25) over white  ->   1.68:1  FAIL
     *   ss-btn ss-btn--danger    #3B0D0A on #F3A9A4                       ->   8.83:1  PASS
     *   ss-btn ss-btn--secondary #E8EAED on #262B33                       ->  11.81:1  PASS
     *
     * The vendored variants pair near-white ink with a translucent pastel, which over the
     * dialog's white panel is a label you cannot read. The design system's own are built for
     * both themes and are already ratcheted.
     *
     * THE DEFAULT PATH IS LEFT EXACTLY AS IT WAS and is NOT fixed here, which means the other
     * 120 `.show_confirm` triggers still cancel through a `btn btn-danger` measured at 1.04:1 in
     * dark mode. That is a real finding and it is recorded rather than swept in: changing it
     * touches every confirmation in the admin and belongs to the repository-wide slice, with its
     * own captures. What is NOT acceptable is introducing a new broken pairing while claiming a
     * repair, which is what the first version of this block did.
     */
    const swalWithBootstrapButtons = Swal.mixin({
        customClass: {
            confirmButton: tone === 'danger' ? 'ss-btn ss-btn--danger' : 'btn btn-success',
            cancelButton: tone === 'danger' ? 'ss-btn ss-btn--secondary' : 'btn btn-danger'
        },
        buttonsStyling: false
    })
    swalWithBootstrapButtons.fire({
        title: title,
        text: text,
        icon: 'warning',
        showCancelButton: true,
        confirmButtonText: yes,
        cancelButtonText: no,
        reverseButtons: true
    }).then((result) => {
        if (result.isConfirmed) {
            form.submit();
        }
    })
});

function comman_function() {
    if ($('[data-role="tagsinput"]').length > 0) {
        $('[data-role="tagsinput"]').each(function (index, element) {
            if (typeof Choices !== 'undefined') {
                var obj_id = $(this).attr('id');

                /*
                 * CHOICES' OWN STRINGS, in the merchant's language.
                 *
                 * `removeItemButton: true` renders an X whose text is the library's English
                 * default `Remove item`, and `placeholderValue` was the English literal
                 * "Please Select". Both appeared verbatim on the Arabic testimonial modal.
                 *
                 * This file is static and cannot call `__()`, so the translated strings ride on
                 * <body> as `data-ss-choices-*` -- the same bridge `layouts/app.blade.php`
                 * already uses for the DataTables copy. The `||` fallbacks keep the English
                 * behaviour on any layout that does not carry them (guest, storefront, the
                 * vendored LandingPage), rather than rendering empty controls there.
                 */
                var ssBody = document.body ? document.body.dataset : {};

                var textRemove = new Choices(
                    document.getElementById(obj_id), {
                    delimiter: ',',
                    editItems: true,
                    placeholderValue: ssBody.ssChoicesPlaceholder || "Please Select",
                    removeItemButton: true,
                    noResultsText: ssBody.ssChoicesNoResults || "No results found",
                    noChoicesText: ssBody.ssChoicesNoChoices || "No choices to choose from",
                    itemSelectText: ssBody.ssChoicesSelect || "Press to select",
                }
                );

                /*
                 * THE REMOVE BUTTON'S TEXT IS NOT AN OPTION IN THIS VERSION OF CHOICES.
                 *
                 * `removeItemIconText` and `removeItemLabelText` -- the options that would do
                 * this -- appear ZERO times in `public/assets/js/plugins/choices.min.js`; they
                 * arrived in a later release. This copy hardcodes `var _ = "Remove item"` and
                 * writes it as both the button's text and its `aria-label`. Passing those
                 * options was measured to change nothing.
                 *
                 * The button is an X ICON to a sighted user -- the text is styled away -- so
                 * this is a screen-reader-only string, and an Arabic-speaking merchant using one
                 * heard `Remove item: '3'` on every chip.
                 *
                 * Relabelled from the DOM instead, through an observer rather than a one-shot
                 * pass: Choices re-renders its item list on every add and remove, so a single
                 * sweep after construction would only fix the chips that existed at load.
                 */
                var ssChoicesRemoveText = ssBody.ssChoicesRemove;

                if (ssChoicesRemoveText) {
                    var ssRelabel = function (root) {
                        var buttons = root.querySelectorAll('.choices__button[data-button]');

                        for (var i = 0; i < buttons.length; i++) {
                            /*
                             * IDEMPOTENT, AND THAT IS LOAD-BEARING. Writing `textContent` is
                             * itself a childList mutation on the button, so an unconditional
                             * write re-triggers the observer that called this, which writes
                             * again -- an infinite loop that hung the page and timed out the
                             * capture harness twice before this guard was added.
                             */
                            if (buttons[i].textContent === ssChoicesRemoveText) {
                                continue;
                            }

                            var label = buttons[i].getAttribute('aria-label') || '';
                            // `Remove item: 'x'` -- keep the value, replace only the phrase.
                            var value = label.indexOf(':') >= 0 ? label.slice(label.indexOf(':')) : '';

                            buttons[i].textContent = ssChoicesRemoveText;
                            buttons[i].setAttribute('aria-label', ssChoicesRemoveText + value);
                        }
                    };

                    var ssContainer = document.getElementById(obj_id);
                    ssContainer = ssContainer && ssContainer.closest('.choices');

                    if (ssContainer && typeof MutationObserver !== 'undefined') {
                        ssRelabel(ssContainer);
                        new MutationObserver(function () {
                            ssRelabel(ssContainer);
                        }).observe(ssContainer, { childList: true, subtree: true });
                    }
                }
            }
        });
    }

    if ($(".summernote-simple").length) {
        $('.summernote-simple').summernote({
            codemirror: {
                mode: 'text/html',
                htmlMode: true,
                lineNumbers: true,
                theme: 'monokai', // You can choose a different theme if desired
                lineWrapping: false
            },
            dialogsInBody: !0,
            minHeight: 200,

            toolbar: [
                ['style', ['style']],
                ['font', ['bold', 'italic', 'underline', 'strikethrough']],
                ['list', ['ul', 'ol', 'paragraph']],
                ['insert', ['link', 'unlink']],
                ['view', ['codeview']] 
            ],
            callbacks: {
                onChange: function(contents, $editable) {
                    // Optional: Strip <p> if there's only plain text inside
                    const isWrappedInP = contents.trim().match(/^<p>(.*?)<\/p>$/);
                    if (isWrappedInP && !isWrappedInP[1].includes('<')) {
                        $(this).summernote('code', isWrappedInP[1]);
                    }
                }
            }
        });

    }

// use for Product
    if ($(".summernote-simple-product").length) {
        $('.summernote-simple-product').summernote({
            codemirror: {
                mode: 'text/html',
                htmlMode: true,
                lineNumbers: true,
                theme: 'monokai', // You can choose a different theme if desired
                lineWrapping: false
            },
            dialogsInBody: !0,
            minHeight: 200,
            toolbar: [
                ['style', ['style']],
                ["font", ["bold", "italic", "underline", "clear", "strikethrough"]],
                ['fontname', ['fontname']],
                ['color', ['color']],
                ["para", ["ul", "ol", "paragraph"]],
                ['view', ['codeview']] 
                ],
                callbacks: {
                    onChange: function(contents, $editable) {
                        // Optional: Strip <p> if there's only plain text inside
                        const isWrappedInP = contents.trim().match(/^<p>(.*?)<\/p>$/);
                        if (isWrappedInP && !isWrappedInP[1].includes('<')) {
                            $(this).summernote('code', isWrappedInP[1]);
                        }
                    }
                }
        });

    }
}

/**
 * P2-06-9 -- the transient feedback surface, now announced to assistive technology.
 *
 * THE TOAST WAS SILENT FOR A SCREEN READER, and it is the merchant admin's main feedback
 * channel: `layouts/app.blade.php` calls this for every flashed `success` and `error`, and 59
 * files call it besides. `public/assets/js/plugins/notifier.js` contains ZERO `aria-*`
 * attributes -- measured, and pinned by a premise test -- so a merchant using a screen reader
 * saved a product and was told nothing at all.
 *
 * MIRRORED, NOT REPLACED. The visual toast and all 59 call sites are untouched; the message is
 * additionally written into a live region. Rewriting the toast would have been a far larger
 * change for no accessibility gain.
 *
 * AND IT CANNOT GO THROUGH `window.StoreSyriaDS`. The flash calls in `layouts/app.blade.php` are
 * BARE INLINE SCRIPTS -- not wrapped in a ready handler -- so they run during parsing, while
 * `store-syria-ds.js` is `defer`red and has not executed yet. `window.StoreSyriaDS` is undefined
 * at that moment, so this is self-contained and converges on the SAME region ids the design
 * system uses, rather than creating a second set that would compete with them.
 *
 * ERRORS ARE ASSERTIVE, SUCCESSES ARE POLITE, and they are two elements because one cannot be
 * both. A failed save announced politely can wait for a pause in speech that never comes; a
 * successful one announced assertively interrupts whatever the merchant was reading.
 */
function ss_announce_transient(message, assertive) {
    if (!message) { return; }

    var id = assertive ? 'ss-live-region-assertive' : 'ss-live-region';
    var region = document.getElementById(id);

    if (!region) {
        region = document.createElement('div');
        region.id = id;
        region.className = 'ss-visually-hidden';
        region.setAttribute('role', assertive ? 'alert' : 'status');
        region.setAttribute('aria-live', assertive ? 'assertive' : 'polite');
        region.setAttribute('aria-atomic', 'true');
        document.body.appendChild(region);
    }

    /* Cleared first, then set on a later frame: an identical string written twice is not
       re-announced, and two saves in a row produce the same "Saved successfully" both times. */
    region.textContent = '';
    window.setTimeout(function () { region.textContent = String(message); }, 50);
}

/**
 * MAY AN ERROR TOAST BE DESTROYED ON A TIMER HERE? Not in the merchant admin, and yes everywhere
 * else -- and the asymmetry is the point.
 *
 * `notifier.js` ends `show()` in `timeout > 0 && setTimeout(function(){hide(ntfId)}, timeout)`,
 * and `hide()` strips ` shown` and then `removeChild`s the node 600ms later. So a 4000ms timeout
 * DESTROYS the message, and `layouts/app.blade.php` has already run `Session::forget('error')` in
 * the same render that emitted it -- a merchant who looked away loses the reason their save
 * failed for good, and a reload does not bring it back. WCAG 2.2.1 exempts a time limit only
 * above 20 hours or when it is adjustable; 4000ms is neither.
 *
 * BUT THIS FILE IS NOT ADMIN-ONLY, which is why the fix is gated rather than unconditional. Five
 * live surfaces pull `public/js/custom.js` with NO `show_toastr` of their own -- `payment/
 * whatsapp`, `payment/telegram`, `payment/khalti`, `DPO/pay` and the vendored `LandingPage` public
 * layout. Making errors permanent for all of them would change customer checkout and the public
 * website, which this slice does not authorise. `#commanModelOver` is declared by
 * `resources/views/layouts/app.blade.php` and by no other loader of this file, so it is the
 * admin-chrome signal; `window.ss_persist_errors` overrides it either way for a surface that
 * wants to opt in or out explicitly.
 */
function ss_errors_persist() {
    if (window.ss_persist_errors === true) { return true; }
    if (window.ss_persist_errors === false) { return false; }

    return !!document.getElementById('commanModelOver');
}

/**
 * THE CAP IS NOT OPTIONAL ONCE ERRORS PERSIST. `notifier.css` gives `.notifier-container` no
 * `max-height` and no `overflow`, and each `.notifier` is `min-height:62px;margin-bottom:12px`, so
 * a merchant retrying a failing save a dozen times builds a fixed column taller than the viewport
 * whose lowest toasts cannot be reached -- and the only dismiss control is a 16x16
 * `.notifier-close` whose whole content is `innerHTML = "&times;"`.
 *
 * REMOVED SYNCHRONOUSLY, NOT THROUGH `notifier.hide()`, for two measured reasons: the plugin only
 * assigns the node its id 100ms after creation, so an id-based hide silently no-ops on rapid-fire;
 * and `hide()` queues a `removeChild` 600ms later that would throw against a null `parentNode` if
 * the user had already clicked close in the meantime.
 */
function ss_cap_error_stack(keep) {
    var stack = document.querySelectorAll('.notifier-container .notifier.danger');

    for (var k = 0; k < stack.length - keep; k++) {
        if (stack[k].parentNode) { stack[k].parentNode.removeChild(stack[k]); }
    }
}

function show_toastr(title, message, type) {
    var o, i;
    var icon = '';
    var cls = '';
    // P2.5-WAVE-33. These two urls were `site_url + '/public/assets/...'` and 404d: the docroot
    // already IS `public/`, so the segment doubled -- the same mistake as P2-A-01 (the layout
    // stylesheet) and F16 (three script tags). MEASURED on the running admin: the old url answers
    // 404 on /dashboard and /profile while `/assets/images/notification/high_priority-48.png`
    // answers 200 for the file that is on disk. It is VISIBLE, not just a wasted request:
    // notifier.js:34-42 appends `<img class="img" src=icon>` whenever `icon.length > 0` and
    // notifier.css sizes `.img` at 48x48, so every toast carried a broken-image glyph.
    if (type == 'success') {
        cls = 'primary';
        notifier.show('Success', message, 'success', site_url + '/assets/images/notification/ok-48.png', 4000);
    } else {
        cls = 'danger';
        var persist = ss_errors_persist();
        if (persist) { ss_cap_error_stack(3); }
        notifier.show('Error', message, 'danger', site_url + '/assets/images/notification/high_priority-48.png', persist ? 0 : 4000);
    }

    // The toast is visual only; this is the same message for anyone who cannot see it.
    ss_announce_transient(message, type != 'success');
}

document.addEventListener('DOMContentLoaded', function () {
    PurposeStyle = function () {
        var e = getComputedStyle(document.body);
        return {
            colors: {
                gray: {100: "#f6f9fc", 200: "#e9ecef", 300: "#dee2e6", 400: "#ced4da", 500: "#adb5bd", 600: "#8898aa", 700: "#525f7f", 800: "#32325d", 900: "#212529"},
                theme: {
                    primary: e.getPropertyValue("--primary") ? e.getPropertyValue("--primary").replace(" ", "") : "#6e00ff",
                    info: e.getPropertyValue("--info") ? e.getPropertyValue("--info").replace(" ", "") : "#00B8D9",
                    success: e.getPropertyValue("--success") ? e.getPropertyValue("--success").replace(" ", "") : "#36B37E",
                    danger: e.getPropertyValue("--danger") ? e.getPropertyValue("--danger").replace(" ", "") : "#FF5630",
                    warning: e.getPropertyValue("--warning") ? e.getPropertyValue("--warning").replace(" ", "") : "#FFAB00",
                    dark: e.getPropertyValue("--dark") ? e.getPropertyValue("--dark").replace(" ", "") : "#212529"
                },
                transparent: "transparent"
            }, fonts: {base: "Nunito"}
        }
    }

    var PurposeStyle = PurposeStyle();
});
/********* Cart Popup ********/
$('.wish-header').on('click',function(e){
    e.preventDefault();
    setTimeout(function(){
    $('body').addClass('no-scroll wishOpen');
    $('.overlay').addClass('wish-overlay');
    }, 50);
});
$('body').on('click','.overlay.wish-overlay, .closewish', function(e){
    e.preventDefault();
    $('.overlay').removeClass('wish-overlay');
    $('body').removeClass('no-scroll wishOpen');
});

/********* Domain-subdomain tab ********/
$(document).on('change', '.domain_click#enable_storelink', function (e) {
    $('#StoreLink').show();
    $('.sundomain').hide();
    $('.domain').hide();
    $('#domainnote').hide();
    $( "#enable_storelink" ).parent().addClass('active');
    $( "#enable_domain" ).parent().removeClass('active');
    $( "#enable_subdomain" ).parent().removeClass('active');
});
$(document).on('change', '.domain_click#enable_domain', function (e) {
    $('.domain').show();
    $('#StoreLink').hide();
    $('.sundomain').hide();
    $('#domainnote').show();
    $( "#enable_domain" ).parent().addClass('active');
    $( "#enable_storelink" ).parent().removeClass('active');
    $( "#enable_subdomain" ).parent().removeClass('active');
});
$(document).on('change', '.domain_click#enable_subdomain', function (e) {
    $('.sundomain').show();
    $('#StoreLink').hide();
    $('.domain').hide();
    $('#domainnote').hide();
    $( "#enable_subdomain" ).parent().addClass('active');
    $( "#enable_storelink" ).parent().removeClass('active');
    $( "#enable_domain" ).parent().removeClass('active');
});

/********* Domain-subdomain tab ********/


/********* POS Module ********/
$(document).on('click', 'a[data-ajax-popup="true"], button[data-ajax-popup="true"], div[data-ajax-popup="true"]', function () {

    var data = {};
    var title = $(this).data('title');
    var size = ($(this).data('size') == '') ? 'md' : $(this).data('size');
    var url = $(this).data('url');
    $("#commonModal .modal-title").text(title); /* P1-SEC-80 round 4 */
    $("#commonModal .modal-dialog").addClass('modal-' + size);
    if ($('#vc_name_hidden').length > 0) {
        data['vc_name'] = $('#vc_name_hidden').val();
    }
    if ($('#store_id').length > 0) {
        data['store_id'] = $('#store_id').val();
    }
    if ($('#discount_hidden').length > 0) {
        data['discount'] = $('#discount_hidden').val();
    }
    $.ajax({
        url: url,
        data:data,
        success: function (data) {

            $('#commonModal .modal-body').html(data);
            $("#commonModal").modal('show');

        },
        error: function (data) {
            data = data.responseJSON;
        }
    });

});

function addCommas(num) {
    var number = parseFloat(num).toFixed(2).replace(/(\d)(?=(\d{3})+(?!\d))/g, '$1,');
    return ((site_currency_symbol_position == "pre") ? site_currency_symbol : '') + number + ((site_currency_symbol_position == "post") ? site_currency_symbol : '');
}

function wcqib_refresh_quantity_increments() {
    jQuery("div.quantity:not(.buttons_added), td.quantity:not(.buttons_added)").each(function (a, b) {
        var c = jQuery(b);
        c.addClass("buttons_added"),
            c.children().first().before('<input type="button" value="-" class="minus" />'),
            c.children().last().after('<input type="button" value="+" class="plus" />')
    })
}

String.prototype.getDecimals || (String.prototype.getDecimals = function () {
    var a = this,
        b = ("" + a).match(/(?:\.(\d+))?(?:[eE]([+-]?\d+))?$/);
    return b ? Math.max(0, (b[1] ? b[1].length : 0) - (b[2] ? +b[2] : 0)) : 0
}), jQuery(document).ready(function () {
    wcqib_refresh_quantity_increments()
}), jQuery(document).on("updated_wc_div", function () {
    wcqib_refresh_quantity_increments()
}), jQuery(document).on("click", ".plus, .minus", function () {
    var a = jQuery(this).closest(".quantity").find('input[name="quantity"], input[name="quantity[]"]'),
        b = parseFloat(a.val()),
        c = parseFloat(a.attr("max")),
        d = parseFloat(a.attr("min")),
        e = a.attr("step");
    b && "" !== b && "NaN" !== b || (b = 0), "" !== c && "NaN" !== c || (c = ""), "" !== d && "NaN" !== d || (d = 0), "any" !== e && "" !== e && void 0 !== e && "NaN" !== parseFloat(e) || (e = 1), jQuery(this).is(".plus") ? c && b >= c ? a.val(c) : a.val((b + parseFloat(e)).toFixed(e.getDecimals())) : d && b <= d ? a.val(d) : b > 0 && a.val((b - parseFloat(e)).toFixed(e.getDecimals())), a.trigger("change")
});

$(document).on('click', 'input[name="quantity"], input[name="quantity[]"]', function (e) {
    // Allow: backspace, delete, tab, escape, enter and .
    if ($.inArray(e.keyCode, [46, 8, 9, 27, 13, 190]) !== -1 ||
        // Allow: Ctrl+A
        (e.keyCode == 65 && e.ctrlKey === true) ||
        // Allow: home, end, left, right
        (e.keyCode >= 35 && e.keyCode <= 39)) {
        // let it happen, don't do anything
        return;
    }
    // Ensure that it is a number and stop the keypress
    if ((e.shiftKey || (e.keyCode < 48 || e.keyCode > 57)) && (e.keyCode < 96 || e.keyCode > 105)) {
        e.preventDefault();
    }
});

/********* POS Module ********/
/********* daterange ********/
function daterange() {
    if ($("#pc-daterangepicker-1").length > 0) {
        document.querySelector("#pc-daterangepicker-1").flatpickr({
            mode: "range"
        });
    }
}
/*********End daterange ********/

if ($(".summernote-simple").length) {
    setTimeout(function (){
        $('.summernote-simple').summernote({
            codemirror: {
                mode: 'text/html',
                htmlMode: true,
                lineNumbers: true,
                theme: 'monokai', // You can choose a different theme if desired
                lineWrapping: false
            },
            dialogsInBody: !0,
            minHeight: 200,
            toolbar: [
                ['style', ['style']],
                ['font', ['bold', 'italic', 'underline', 'strikethrough']],
                ['list', ['ul', 'ol', 'paragraph']],
                ['insert', ['link', 'unlink']],
                ['view', ['codeview']]
            ],
            callbacks: {
                onChange: function(contents, $editable) {
                    // Optional: Strip <p> if there's only plain text inside
                    const isWrappedInP = contents.trim().match(/^<p>(.*?)<\/p>$/);
                    if (isWrappedInP && !isWrappedInP[1].includes('<')) {
                        $('.summernote-simple').summernote('code', isWrappedInP[1]);
                    }
                }
            }
        });
    },3000);
}

/************ store setting page **************/
$(window).scroll(function(){
    if ($(this).scrollTop() > 100) {
       $('.theme-set-tab').addClass('sticy-tab');
    } else {
       $('.theme-set-tab').removeClass('sticy-tab');
    }
});


$(".external-left-btn .show-btn").click(function () {
    $(".external-left-btn").toggleClass("active");
});
