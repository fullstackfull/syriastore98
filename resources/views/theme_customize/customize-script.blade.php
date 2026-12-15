<script src="{{ asset('js/jquery-ui.min.js') }}"></script>
<script src="{{ asset('js/repeater.js') }}"></script>
<script>
$(function() {
    "use restrict";
    
    // Destroy any existing summernote instances in repeaters to prevent duplicates
    $('.repeater-slider .summernote-simple').each(function() {
        if ($(this).next('.note-editor').length > 0) {
            $(this).summernote('destroy');
        }
    });
    /*
     * P03-B-02 -- `.ss-field` AND NOT `.form-group`, IN EIGHT PLACES, AND THIS IS THE ONE THING
     * THE CONVERSION REALLY BROKE.
     *
     * Every `closest('.form-group')` below is a STRUCTURAL hook: the script walks up from a
     * control to its field wrapper and then back down to the preview, the label or the input.
     * `customize.blade.php` no longer renders `form-group` -- the design system's wrapper is
     * `ss-field` -- so all eight resolved to an EMPTY jQuery set and every one of them silently
     * did nothing.
     *
     * MEASURED, not reasoned about: clicking the icon-picker trigger on
     * `/theme-customize/stylique/page/footer` produced `.icon-dropdown` count 0, with NO console
     * error and NO page error, because `formGroup.append(dropdown)` on an empty set is a no-op.
     * A class census over the markup cannot see this: the class that went missing is named in a
     * SCRIPT, not in a `class` attribute, which is why
     * `ThemeEditorShellDesignSystemTest::test_every_class_the_shell_scripts_select_on_exists_in
     * _the_shell` now asserts the other direction.
     */
    // Icon picker functionality
    $(document).on('click', '.icon-picker-button', function(e) {
        e.stopPropagation();
        
        // Close any open dropdowns first
        $('.icon-dropdown').remove();
        
        var currentButton = $(this);
        var iconInput = currentButton.closest('.ss-input-group').find('.icon-input');
        var iconPreview = currentButton.closest('.ss-field').find('.icon-preview i');
        var formGroup = currentButton.closest('.ss-field');
        
        // Create icon picker dropdown
        /* P03-B-02. THIS BUILT A `bg-white` PANEL WITH AN INLINE `z-index`, and the admin's dark
           mode is `[data-ss-theme]` on <html> set by the server -- so the picker opened as a WHITE
           surface on a dark page, under dark-theme ink, every time. `.icon-dropdown` now owns the
           whole appearance from `public/css/store-syria-theme-editor.css` in design-system tokens,
           including `--ss-z-dropdown`, so the panel follows the theme and the stacking order is the
           system's rather than a number typed here. */
        var dropdown = $('<div class="icon-dropdown"></div>');
        formGroup.append(dropdown);
        
        // Add search input
        var searchInput = $('<input type="text" class="ss-input mb-2" placeholder="{{ __('Search icons...') }}">');
        dropdown.append(searchInput);
        
        // Add icons container
        var iconsContainer = $('<div class="icons-container d-flex flex-wrap"></div>');
        dropdown.append(iconsContainer);
        
        // Add Font Awesome icons
        var icons = [
            'ti ti-brand-facebook', 'ti ti-brand-twitter', 'fab fa-x-twitter', 'fab fa-instagram', 
            'fab fa-linkedin', 'fab fa-pinterest', 'fab fa-youtube', 'fab fa-tiktok',
            'fab fa-whatsapp', 'fab fa-telegram', 'fab fa-discord', 'fab fa-slack',
            'fab fa-github', 'fab fa-dribbble', 'fab fa-behance', 'fab fa-reddit',
            'ti ti-home', 'ti ti-mail', 'fas fa-phone', 'fas fa-map-marker-alt',
            'fas fa-shopping-cart', 'ti ti-user', 'ti ti-heart', 'ti ti-star'
        ];
        
        // Get current icon value
        var currentIcon = iconInput.val();
        
        $.each(icons, function(i, icon) {
            var isSelected = (currentIcon === icon);
            /* Size, layout, ellipsis and the selected ring were SEVEN inline `style` declarations
               plus `border-primary border-2`. An inline style outranks every stylesheet and is
               invisible to a token audit, which is how a 10px label on a host border survived
               here. `.icon-item`, `.icon-item__name` and `.icon-item--selected` own all of it. */
            var iconItem = $('<div class="icon-item' + (isSelected ? ' icon-item--selected' : '') +
                '" data-icon="' + icon + '" role="button" tabindex="0">' +
                '<i class="' + icon + '" aria-hidden="true"></i>' +
                '<div class="icon-item__name">' + icon + '</div>' +
                '</div>');
                
            /* `role="button"` PROMISES KEYBOARD ACTIVATION, so it comes with the handler rather
               than without. A `<div>` carrying the role and only a `click` binding is announced as
               a button and cannot be pressed -- which is worse than no role at all, because the
               announcement is now wrong. Enter and Space, the two keys a real button answers;
               Space's default is scrolling, so it is prevented. */
            function choose(element) {
                var selectedIcon = $(element).data('icon');
                iconInput.val(selectedIcon);
                iconPreview.attr('class', selectedIcon);
                dropdown.remove();
            }

            iconItem.on('click', function() {
                choose(this);
            });

            iconItem.on('keydown', function(e) {
                if (e.key === 'Enter' || e.key === ' ' || e.key === 'Spacebar') {
                    e.preventDefault();
                    choose(this);
                }
            });
            
            iconsContainer.append(iconItem);
        });
        
        // Search functionality
        searchInput.on('keyup', function(e) {
            e.stopPropagation();
            var value = $(this).val().toLowerCase();
            dropdown.find('.icon-item').each(function() {
                var iconName = $(this).data('icon').toLowerCase();
                $(this).toggle(iconName.indexOf(value) > -1);
            });
        });
        
        // Focus search input
        setTimeout(function() {
            searchInput.focus();
        }, 100);
        
        // Close dropdown when clicking outside
        $(document).one('click', function() {
            dropdown.remove();
        });
    });
    
    // Initialize icon previews when repeater items are loaded
    function initIconPreviews() {
        $('.icon-input').each(function() {
            var iconClass = $(this).val();
            if (iconClass) {
                $(this).closest('.ss-field').find('.icon-preview i').attr('class', iconClass);
            }
            
            // Fix label association
            var id = $(this).attr('id');
            if (id) {
                $(this).closest('.ss-field').find('label.icon-field-label').attr('for', id);
            }
        });
    }
    
    // Initialize on page load
    initIconPreviews();
    
   var $repeater = $(".repeater-slider");
    $repeater.repeater({
        initEmpty: true,
        show: function() {
            var data = $(this).find('input,textarea,select').toArray();
            data.forEach(function(val) {
                var name = $(val).attr('name');
                var uniqueId = name ? name.replace(/\[|\]/g, '_') : 'field_' + Math.random().toString(36).substr(2, 9);
                $(val).attr('id', uniqueId);
                
                // Find the closest label within the same form group and update its for attribute
                $(val).closest('.ss-field').find('label').attr('for', uniqueId);
            });
            var image = $(this).find('input[type="hidden"]').attr('name');
            // Handle image fields
            var hiddenInputs = $(this).find('input[type="hidden"]').filter(function() {
                return $(this).hasClass('selected-files');
            });

            hiddenInputs.each(function(index) {
                var inputName = $(this).attr('name');
                if (inputName) {
                    var convertedString = inputName.replace(/\[|\]/g, '_').replace(/_/g, '').replace(/_+/g, '_');
                    // Find the closest img element to this hidden input
                    $(this).closest('.choose-files').find('img').addClass(convertedString);
                }
            });
            
            // Initialize Summernote for new repeater items
            $(this).find('.summernote-simple').each(function() {
                var $textarea = $(this);
                if ($textarea.next('.note-editor').length > 0) {
                    $textarea.summernote('destroy');
                }
                $textarea.summernote({
                    dialogsInBody: true,
                    minHeight: 200,
                    toolbar: [
                        ['style', ['style']],
                        ['font', ['bold', 'italic', 'underline', 'strikethrough']],
                        ['list', ['ul', 'ol', 'paragraph']],
                        ['insert', ['link', 'unlink']],
                        ['view', ['codeview']]
                    ]
                });
            });
            
            $(this).slideDown();
            
            // Fix icon field labels specifically
            setTimeout(function() {
                $('.icon-input').each(function() {
                    var id = $(this).attr('id');
                    $(this).closest('.ss-field').find('label.icon-field-label').attr('for', id);
                });
            }, 10);
        },
        hide: function(e) {
           $(this).slideUp(e);
        },
    });
    
    var input_repeater = ($('#repeaters-data').attr('data-json')) ? $('#repeaters-data').attr('data-json') : "[]";
    input_repeater = JSON.parse(input_repeater);
    if ($repeater.length > 0) {
        $repeater.setList(input_repeater);
        
        // Initialize Summernote for existing items after a short delay
        setTimeout(function() {
            $repeater.find('.summernote-simple').each(function() {
                var $textarea = $(this);
                // Destroy any existing instance
                if ($textarea.next('.note-editor').length > 0) {
                    $textarea.summernote('destroy');
                }
                // Wait a bit more for DOM to settle
                setTimeout(function() {
                    $textarea.summernote({
                        dialogsInBody: true,
                        minHeight: 200,
                        toolbar: [
                            ['style', ['style']],
                            ['font', ['bold', 'italic', 'underline', 'strikethrough']],
                            ['list', ['ul', 'ol', 'paragraph']],
                            ['insert', ['link', 'unlink']],
                            ['view', ['codeview']]
                        ]
                    });
                }, 50);
            });
        }, 200);
        
        $.each(input_repeater, function(key, item) {
            // Handle icon previews
            if (item.icon) {
                setTimeout(function() {
                    var iconInputs = $repeater.find('.icon-input');
                    iconInputs.each(function(index) {
                        if (index === key) {
                            $(this).val(item.icon);
                            $(this).closest('.ss-field').find('.icon-preview i').attr('class', item.icon);
                        }
                    });
                }, 100);
            }
         
            // Handle images
            var imgSrc = item.image;
            var list = $repeater.find('[data-repeater-list]').attr('data-repeater-list');
            let liast = list.replace(/\[|\]/g, '_').replace(/_/g, '').replace(/_+/g, '_');
            var imgClasses = liast + key + 'image';
            if (imgClasses && $('.' + imgClasses).length > 0) {
                $.ajax({
                    url: '{{ route("theme.file.get") }}',
                    method: 'POST',
                    data: {
                        imgSrc: imgSrc
                    },
                    success: function(response) {
                        /** Update the image source after getting the URL from the server */
                        $('.' + imgClasses).attr('src', response);
                    },
                    error: function(xhr, status, error) {
                        try {
                            var res = JSON.parse(xhr.responseText);
                            show_toastr('Error', res.message || 'Something went wrong',
                                'error');
                        } catch (e) {
                            show_toastr('Error', 'Something went wrong', 'error');
                        }
                    }
                });
            }

            var backImgSrc = item.background_image;
            var backImgClasses = liast + key + 'backgroundimage';
            if (backImgClasses && $('.' + backImgClasses).length > 0) {
                $.ajax({
                    url: '{{ route("theme.file.get") }}',
                    method: 'POST',
                    data: {
                        imgSrc: backImgSrc
                    },
                    success: function(response) {
                        /** Update the image source after getting the URL from the server */
                        $('.' + backImgClasses).attr('src', response);
                    },
                    error: function(xhr, status, error) {
                        try {
                            var res = JSON.parse(xhr.responseText);
                            show_toastr('Error', res.message || 'Something went wrong',
                                'error');
                        } catch (e) {
                            show_toastr('Error', 'Something went wrong', 'error');
                        }
                    }
                });
            }
        });
    }

    var $repeater1 = $(".repeater1");
    $repeater1.repeater({
        initEmpty: true,
        show: function() {
            var data = $(this).find('input,textarea,select').toArray();
            data.forEach(function(val) {
                var name = $(val).attr('name');
                var uniqueId = name ? name.replace(/\[|\]/g, '_') : 'field_' + Math.random().toString(36).substr(2, 9);
                $(val).attr('id', uniqueId);
                $(val).closest('.ss-field').find('label').attr('for', uniqueId);
            });
            var image = $(this).find('input[type="hidden"]').attr('name');
            var imagearray = $(this).find('input[type="hidden"]').attr('name').toArray();
            console.log('imagearray', imagearray)
            if (image && image.length > 0) {
                let convertedString = image.replace(/\[|\]/g, '_').replace(/_/g, '').replace(/_+/g,
                    '_');
                    console.log('convertedString', convertedString)
                var img = $(this).find('img').addClass(convertedString);
            }
            $(this).slideDown();
        },
        hide: function(e) {
            $(this).slideUp(e);
        },
    });

    var input_repeater = ($('#repeater-data').attr('data-json')) ? $('#repeater-data').attr('data-json') :
        "[]";
    input_repeater = JSON.parse(input_repeater);
    if ($repeater1.length > 0) {
        $repeater1.setList(input_repeater);
        $.each(input_repeater, function(key, item) {
            var imgSrc = item.image;
            var list = $repeater1.find('[data-repeater-list]').attr('data-repeater-list');
            let liast = list.replace(/\[|\]/g, '_').replace(/_/g, '').replace(/_+/g, '_');
            var imgClass = liast + key + 'image';
            if (imgClasses && $('.' + imgClasses).length > 0) {
                $.ajax({
                    url: '{{ route("theme.file.get") }}',
                    method: 'POST',
                    data: {
                        imgSrc: imgSrc
                    },
                    success: function(response) {
                        $('.' + imgClass).attr('src', response);
                    },
                    error: function(xhr, status, error) {
                        try {
                            var res = JSON.parse(xhr.responseText);
                            show_toastr('Error', res.message || 'Something went wrong', 'error');
                        } catch (e) {
                            show_toastr('Error', 'Something went wrong', 'error');
                        }
                    }
                });
            }
        });
    }
});
</script>