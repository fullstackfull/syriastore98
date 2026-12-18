@php
    $setting = getSuperAdminAllSetting();
    // Drive the modal's language from the document's own locale so an Arabic (RTL) admin gets an
    // Arabic banner. The previous version pinned this to English with an English-only label map.
    $ccLang = app()->getLocale() ?: 'en';
@endphp
<link rel='stylesheet' href='{{ asset('css/cookieconsent.css') }}' media="screen" />
<script src="{{ asset('js/cookieconsent.js') }}"></script>

<script>
    function setCookie(cname, cvalue, exdays) {
        const d = new Date();
        d.setTime(d.getTime() + (exdays * 24 * 60 * 60 * 1000));
        let expires = "expires=" + d.toUTCString();
        document.cookie = cname + "=" + cvalue + ";" + expires + ";path=/";
    }

    function getCookie(cname) {
        let name = cname + "=";
        let decodedCookie = decodeURIComponent(document.cookie);
        let ca = decodedCookie.split(';');
        for (let i = 0; i < ca.length; i++) {
            let c = ca[i];
            while (c.charAt(0) == ' ') {
                c = c.substring(1);
            }
            if (c.indexOf(name) == 0) {
                return c.substring(name.length, c.length);
            }
        }
        return "";
    }


    if (typeof initCookieConsent === 'function') {
        var cc = initCookieConsent();

        // One language entry, keyed by the live locale, so current_lang always has a match whatever
        // the admin's language is. Every label is a translated, JSON-encoded string literal, which
        // also fixes the old apostrophe-breaks-the-string hazard on the operator's settings.
        var ccLang = @json($ccLang);
        var ccLanguages = {};
        ccLanguages[ccLang] = {
            consent_modal: {
                title: @json($setting['cookie_title'] ?? ''),
                description: @json($setting['cookie_description'] ?? '') + '. <button type="button" data-cc="c-settings" class="cc-link">' + @json(__('Let me choose')) + '</button>',
                primary_btn: {
                    text: @json(__('Accept all')),
                    role: 'accept_all'
                },
                secondary_btn: {
                    text: @json(__('Reject all')),
                    role: 'accept_necessary'
                }
            },
            settings_modal: {
                title: @json(__('Cookie preferences')),
                save_settings_btn: @json(__('Save settings')),
                accept_all_btn: @json(__('Accept all')),
                reject_all_btn: @json(__('Reject all')),
                close_btn_label: @json(__('Close')),
                cookie_table_headers: [
                    { col1: @json(__('Name')) },
                    { col2: @json(__('Domain')) },
                    { col3: @json(__('Expiration')) },
                    { col4: @json(__('Description')) }
                ],
                blocks: [
                    {
                        title: @json($setting['cookie_title'] ?? ''),
                        description: @json($setting['cookie_description'] ?? '')
                    },
                    {
                        title: @json($setting['strictly_cookie_title'] ?? ''),
                        description: @json($setting['strictly_cookie_description'] ?? ''),
                        toggle: {
                            value: 'necessary',
                            enabled: true,
                            readonly: true
                        }
                    },
                    {
                        title: @json(__('More information')),
                        description: @json($setting['more_information_description'] ?? '') + ' <a class="cc-link" href="' + @json($setting['contactus_url'] ?? '#') + '">' + @json(__('contact us')) + '</a>.'
                    }
                ]
            }
        };

        cc.run({
            current_lang: ccLang,
            autoclear_cookies: true, // default: false
            page_scripts: true,
            gui_options: {
                consent_modal: {
                    layout: 'cloud', // box/cloud/bar
                    position: 'bottom center', // bottom/middle/top + left/right/center
                    transition: 'slide', // zoom/slide
                    swap_buttons: false // enable to invert buttons
                },
                settings_modal: {
                    layout: 'box', // box/bar
                    transition: 'slide' // zoom/slide
                }
            },

            onChange: function(cookie, changed_preferences) {},
            onAccept: function(cookie) {
                if (!getCookie('ecom_cookie_status')) {
                    var cookie = cookie.level;
                    $.ajax({
                        url: '{{ route('cookie-consent') }}',
                        datType: 'json',
                        data: {
                            cookie: cookie,
                        },
                    })
                    setCookie('ecom_cookie_status', '1', 182, '/');
                }
            },

            languages: ccLanguages
        });
    }
</script>
