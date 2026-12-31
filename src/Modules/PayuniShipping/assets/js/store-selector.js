(function($) {
    'use strict';

    const PayuniStoreSelector = {
        config: {
            debug: false, // Set to true for debugging
            namespace: 'moksafowo_payuni_store',
            cvsMethodPrefix: 'moksafowo_payuni_shipping_711',
            checkDelay: 200 // Single delay for initialization check
        },

        state: {
            initialized: false,
            currentMethod: null,
            isProcessing: false
        },

        cache: {},

        init: function() {
            if (this.state.initialized) {
                return;
            }

            if (typeof moksafowo_payuni_store_selector === 'undefined') {
                window.moksafowo_payuni_store_selector = {
                    ajax_url: '/wp-admin/admin-ajax.php',
                    nonce: '',
                    stored_store_data: null,
                    hide_billing_address_fields: false,
                    labels: {
                        select_store: 'Choose a store',
                        change_store: 'Change store', 
                        no_store_selected: 'No store chosen yet',
                        open_map: 'Choose a store',
                        loading: 'Redirecting…',
                        error: 'Loading failed. Please try again later'
                    }
                };
            }

            this.cacheElements();
            this.bindEvents();
            
            setTimeout(() => {
                this.initializeStoreData();
                this.checkShippingMethod();
                const selected = this.getSelectedShippingMethod();
                this.updateShipToDifferentLabel(selected);
            }, this.config.checkDelay);

            this.state.initialized = true;
            this.log('Store Selector initialized');
        },

        cacheElements: function() {
            this.cache = {
                $body: $(document.body),
                $checkoutForm: $('form.checkout, form#order_review'),
                $shippingFields: $('.woocommerce-shipping-fields'),
                $shippingWrapper: $('.woocommerce-shipping-fields__field-wrapper')
            };
        },

        getSelectedShippingMethod: function() {
            // 只有一種運送方式時是 hidden input；多個包裹時超商不一定排第一包。
            const all = $('input[name^="shipping_method["]').filter(':checked, [type="hidden"]').get().map((input) => String(input.value || ''));
            const selected = all.find((id) => id.indexOf(this.config.cvsMethodPrefix) !== -1) || all[0];

            this.log('Selected shipping method:', selected);
            return selected;
        },

        allPackagesCvs: function() {
            const prefix = this.config.cvsMethodPrefix;
            return $('input[name^="shipping_method["]').filter(':checked, [type="hidden"]').get()
                .every((input) => String(input.value || '').indexOf(prefix) !== -1);
        },

        bindEvents: function() {
            const ns = this.config.namespace;

            $(document).on(`change.${ns}`, 'input[name^="shipping_method["]', () => {
                this.handleShippingMethodChange();
            });

            $(document).on(`click.${ns}`, '.moksafowo-payuni-store-map-btn', (e) => {
                e.preventDefault();
                this.openStoreMap();
            });

            this.cache.$body.on(`updated_checkout.${ns}`, (event, data) => {
                this.handleCheckoutUpdate(data);
            });

            $(document).on(`change.${ns}`, '#ship-to-different-address-checkbox', () => {
                this.updateFieldVisibility();
            });
        },

        initializeStoreData: function() {
            window.moksafowoPayuniSelectingStore = false;
            
            if (moksafowo_payuni_store_selector.stored_store_data) {
                this.log('Found stored data from WC Session');
                this.displayStore(moksafowo_payuni_store_selector.stored_store_data);
                return;
            }

            const postData = this.getPostData();
            if (postData) {
                this.log('Found POST data from store map');
                this.displayStore(postData);
                this.cleanupPostData();
                return;
            }

            const hiddenData = this.getHiddenFieldData();
            if (hiddenData) {
                this.log('Found data in hidden fields');
                this.displayStore(hiddenData);
            }
        },

        getPostData: function() {
            const $tempId = $('input[name="moksafowo_payuni_selected_store_id"]:not(#moksafowo_payuni_selected_store_id)');
            const $tempName = $('input[name="moksafowo_payuni_selected_store_name"]');
            const $tempAddress = $('input[name="moksafowo_payuni_selected_store_address"]');

            if ($tempId.length && $tempName.length && $tempAddress.length) {
                return {
                    id: $tempId.val(),
                    name: $tempName.val(),
                    address: $tempAddress.val()
                };
            }

            return null;
        },

        getHiddenFieldData: function() {
            const dataStr = $('#moksafowo_payuni_selected_store_data').val();
            if (dataStr) {
                try {
                    return JSON.parse(dataStr);
                } catch (e) {
                    this.log('Error parsing hidden field data', e);
                }
            }
            return null;
        },

        cleanupPostData: function() {
            $('input[name="moksafowo_payuni_selected_store_id"]:not(#moksafowo_payuni_selected_store_id)').remove();
            $('input[name="moksafowo_payuni_selected_store_name"]').remove();
            $('input[name="moksafowo_payuni_selected_store_address"]').remove();
            $('input[name="moksafowo_payuni_selected_store_telephone"]').remove();
            $('input[name="moksafowo_payuni_selected_store_outside"]').remove();
            $('input[name="moksafowo_payuni_selected_store_ship"]').remove();
            $('input[name="moksafowo_payuni_selected_store_data"]:not(#moksafowo_payuni_selected_store_data)').remove();
        },

        handleShippingMethodChange: function() {
            const selected = this.getSelectedShippingMethod();
            
            if (selected !== this.state.currentMethod) {
                this.state.currentMethod = selected;
                this.checkShippingMethod();
                this.updateShipToDifferentLabel(selected);
            }
        },

        updateShipToDifferentLabel: function(shippingMethod) {
            const $labelSpan = $('h3#ship-to-different-address span');
            
            if ($labelSpan.length) {
                if (!$labelSpan.data('original-text')) {
                    $labelSpan.data('original-text', $labelSpan.text());
                }
                
                // 有一包是宅配就要填地址，標題照原本的。
                if (shippingMethod && shippingMethod.indexOf(this.config.cvsMethodPrefix) !== -1 && this.allPackagesCvs()) {
                    $labelSpan.text(( moksafowo_payuni_store_selector.labels.recipient_toggle || 'Different recipient?' ));
                } else {
                    const originalText = $labelSpan.data('original-text') || ( moksafowo_payuni_store_selector.labels.ship_to_different || 'Ship to a different address?' );
                    $labelSpan.text(originalText);
                }
            }
        },

        checkShippingMethod: function() {
            const selected = this.getSelectedShippingMethod();
            
            if (!selected && $('.moksafowo-payuni-store-selector-row').length > 0) {
                this.showStoreSelector();
                this.updateFieldVisibility();
                return;
            }
            
            const methodId = selected ? selected.split(':')[0] : '';
            
            const isCVS = methodId && methodId.indexOf(this.config.cvsMethodPrefix) !== -1;

            if (isCVS) {
                this.showStoreSelector();
                this.updateFieldVisibility();
            } else {
                this.hideStoreSelector();
                this.restoreFieldVisibility();
            }
        },

        handleCheckoutUpdate: function(data) {
            this.checkShippingMethod();
            
            const selected = this.getSelectedShippingMethod();
            this.updateShipToDifferentLabel(selected);

            if (data && data.fragments && data.fragments.moksafowo_payuni_stored_data) {
                const methodId = selected ? selected.split(':')[0] : '';
                
                if (methodId && methodId.indexOf(this.config.cvsMethodPrefix) !== -1) {
                    this.displayStore(data.fragments.moksafowo_payuni_stored_data);
                }
            }

            setTimeout(() => {
                this.updateFieldVisibility();
            }, 100);
        },

        showStoreSelector: function() {
            this.ensureHiddenFields();
            this.checkExistingStoreData();
            
            $('.moksafowo-payuni-store-selector').show();
            $('.moksafowo-payuni-store-selector-row').show();
            
            this.log('Store selector shown');
        },

        hideStoreSelector: function() {
            $('.moksafowo-payuni-store-selector').hide();
            $('.moksafowo-payuni-store-selector-row').hide();
        },

        ensureHiddenFields: function() {
            const $form = this.cache.$checkoutForm;
            
            if ($form.length === 0) {
                this.log('Warning: Checkout form not found');
                return;
            }

            if ($('#moksafowo_payuni_selected_store_id').length === 0) {
                $form.append('<input type="hidden" name="moksafowo_payuni_selected_store_id" id="moksafowo_payuni_selected_store_id" value="">');
            }
            
            if ($('#moksafowo_payuni_selected_store_data').length === 0) {
                $form.append('<input type="hidden" name="moksafowo_payuni_selected_store_data" id="moksafowo_payuni_selected_store_data" value="">');
            }
        },

        checkExistingStoreData: function() {
            const data = this.getHiddenFieldData();
            if (data) {
                this.displayStore(data);
                return true;
            }
            return false;
        },

        openStoreMap: function() {
            if (this.state.isProcessing) {
                return;
            }

            this.state.isProcessing = true;
            const $btn = $('.moksafowo-payuni-store-map-btn');
            $btn.prop('disabled', true).text(moksafowo_payuni_store_selector.labels.loading);
            
            // 離開結帳頁前保住已填欄位（共用層 cvs-checkout-fields.js）。
            window.moksafowoPayuniSelectingStore = true;
            if ( window.moksafowoCvsFields && window.moksafowoCvsFields.save ) {
                window.moksafowoCvsFields.save();
            }

            const shippingMethod = this.getSelectedShippingMethod();

            $.ajax({
                url: moksafowo_payuni_store_selector.ajax_url,
                type: 'POST',
                data: {
                    action: 'moksafowo_payuni_open_store_map',
                    nonce: moksafowo_payuni_store_selector.nonce,
                    shipping_method: shippingMethod
                },
                success: (response) => {
                    if (response.success && response.data.form_data) {
                        this.submitMapForm(response.data);
                    } else {
                        this.handleMapError(response.data ? response.data.message : null);
                    }
                },
                error: () => {
                    this.handleMapError();
                },
                complete: () => {
                    this.state.isProcessing = false;
                }
            });
        },

        submitMapForm: function(data) {
            const $form = $('<form>', {
                method: 'POST',
                action: data.api_url,
                id: 'moksafowo-payuni-store-map-form'
            });

            $.each(data.form_data, (key, value) => {
                $form.append($('<input>', {
                    type: 'hidden',
                    name: key,
                    value: value
                }));
            });

            $('body').append($form);
            $form.submit();
        },

        handleMapError: function(message) {
            alert(message || moksafowo_payuni_store_selector.labels.error);
            $('.moksafowo-payuni-store-map-btn')
                .prop('disabled', false)
                .text(moksafowo_payuni_store_selector.labels.open_map);
        },

        displayStore: function(storeData) {
            if (!storeData || !storeData.id || !storeData.name) {
                this.log('Invalid store data');
                return;
            }

            this.ensureHiddenFields();

            $('#moksafowo_payuni_selected_store_id').val(storeData.id);
            $('#moksafowo_payuni_selected_store_data').val(JSON.stringify(storeData));

            $('.moksafowo-payuni-selected-store .store-name').text(storeData.name);
            $('.moksafowo-payuni-selected-store .store-address').text(storeData.address);
            $('.moksafowo-payuni-selected-store .store-id').text(( moksafowo_payuni_store_selector.labels.store_id || 'Store number: ' ) + storeData.id);

            $('.moksafowo-payuni-no-store').hide();
            $('.moksafowo-payuni-selected-store').show();
        },

        clearStoreData: function() {
            $('#moksafowo_payuni_selected_store_id').val('');
            $('#moksafowo_payuni_selected_store_data').val('');

            $('.moksafowo-payuni-selected-store').hide();
            $('.moksafowo-payuni-no-store').show();

            if (moksafowo_payuni_store_selector.ajax_url) {
                $.post(moksafowo_payuni_store_selector.ajax_url, {
                    action: 'moksafowo_payuni_clear_store_data',
                    nonce: moksafowo_payuni_store_selector.nonce
                });
            }
        },

        updateFieldVisibility: function() {
            const selected = this.getSelectedShippingMethod();
            const methodId = selected ? selected.split(':')[0] : '';
            // 有一包是宅配就要填地址。
            const isCVS = methodId && methodId.indexOf(this.config.cvsMethodPrefix) !== -1 && this.allPackagesCvs();
            const isShipToDifferent = $('#ship-to-different-address-checkbox').is(':checked');

            if (isCVS && isShipToDifferent) {
                this.hideAddressFields();
                this.updateCheckboxLabel(( moksafowo_payuni_store_selector.labels.recipient_toggle || 'Different recipient?' ));
            } else {
                this.showAddressFields();
                
                if (isCVS) {
                    this.updateCheckboxLabel(( moksafowo_payuni_store_selector.labels.recipient_toggle || 'Different recipient?' ));
                } else {
                    this.restoreCheckboxLabel();
                }
            }

            if (moksafowo_payuni_store_selector.hide_billing_address_fields) {
                if (isCVS) {
                    this.hideBillingAddressFields();
                } else {
                    this.showBillingAddressFields();
                }
            }
        },

        hideAddressFields: function() {
            this.cache.$shippingFields.show();
            
            $('.moksafowo-payuni-cvs-hide').hide();
            
            $('#shipping_country_field').hide();
            $('#shipping_postcode_field').hide();
            $('#shipping_state_field').hide();
            $('#shipping_city_field').hide();
            $('#shipping_address_1_field').hide();
            $('#shipping_address_2_field').hide();
            $('#shipping_company_field').hide();
            
            $('#shipping_first_name_field').show().removeClass('moksafowo-payuni-cvs-hide');
            $('#shipping_last_name_field').show().removeClass('moksafowo-payuni-cvs-hide');
            $('#shipping_phone_field').show().removeClass('moksafowo-payuni-cvs-hide');
        },

        showAddressFields: function() {
            if (this.cache.$shippingFields.length) {
                this.cache.$shippingFields.show();
                
                // .moksafowo-payuni-cvs-hide 有 !important，class 和 inline style 都要拿掉。
                const fieldsToShow = [
                    '#shipping_country_field',
                    '#shipping_postcode_field', 
                    '#shipping_state_field',
                    '#shipping_city_field',
                    '#shipping_address_1_field',
                    '#shipping_address_2_field',
                    '#shipping_company_field',
                    '#shipping_first_name_field',
                    '#shipping_last_name_field',
                    '#shipping_phone_field'
                ];
                
                fieldsToShow.forEach(field => {
                    $(field).removeClass('moksafowo-payuni-cvs-hide').removeAttr('style').show();
                });
                
                this.cache.$shippingWrapper.find('p, .form-row').each(function() {
                    $(this).removeClass('moksafowo-payuni-cvs-hide').removeAttr('style');
                });
            }
        },

        restoreFieldVisibility: function() {
            this.showAddressFields();
            this.restoreCheckboxLabel();
            
            if (moksafowo_payuni_store_selector.hide_billing_address_fields) {
                this.showBillingAddressFields();
            }
        },

        updateCheckboxLabel: function(text) {
            const $label = $('label[for="ship-to-different-address-checkbox"]');
            const $target = $label.find('span').length ? $label.find('span') : $label;
            
            if ($target.length) {
                if (!$target.data('original-text')) {
                    $target.data('original-text', $target.text());
                }
                $target.text(text);
            }
        },

        restoreCheckboxLabel: function() {
            const $label = $('label[for="ship-to-different-address-checkbox"]');
            const $target = $label.find('span').length ? $label.find('span') : $label;
            
            if ($target.length && $target.data('original-text')) {
                $target.text($target.data('original-text'));
            }
        },

        hideBillingAddressFields: function() {
            const fieldsToHide = [
                '#billing_country_field',
                '#billing_postcode_field',
                '#billing_state_field',
                '#billing_city_field',
                '#billing_address_1_field',
                '#billing_address_2_field',
                '#billing_company_field'
            ];
            
            fieldsToHide.forEach(field => {
                const $field = $(field);
                const $input = $field.find('input, select');

                // 傳統結帳的必填記在外層 class，不在 input 的 required 屬性上
                if ($field.data('moksafowo-payuni-original-required') === undefined) {
                    $field.data(
                        'moksafowo-payuni-original-required',
                        $field.hasClass('validate-required') || $field.hasClass('moksafowo-payuni-required-for-home')
                    );
                }

                $input.prop('required', false);
                $field.removeClass('validate-required');
                $field.find('.required').hide();
                
                // 不填 'N/A' 佔位：切回宅配時會跑出來。
                $field.addClass('moksafowo-payuni-cvs-hide-billing').hide();
            });
            
            this.log('Billing address fields hidden for CVS shipping');
        },

        showBillingAddressFields: function() {
            const fieldsToShow = [
                '#billing_country_field',
                '#billing_postcode_field',
                '#billing_state_field',
                '#billing_city_field',
                '#billing_address_1_field',
                '#billing_address_2_field',
                '#billing_company_field'
            ];
            
            fieldsToShow.forEach(field => {
                const $field = $(field);
                const $input = $field.find('input, select');

                const originalRequired = $field.data('moksafowo-payuni-original-required')
                    || $field.hasClass('moksafowo-payuni-required-for-home');
                if (originalRequired) {
                    $field.addClass('validate-required');
                    const $label = $field.find('label').first();
                    $label.find('.optional').remove();
                    // WooCommerce 切換運送方式時自己會補 <span class="required">，已有就不要再加。
                    if (!$label.find('.required').length) {
                        $label.append(' <span class="required" aria-hidden="true">*</span>');
                    }
                }

                $field.find('.required').show();

                // 清掉殘留的 'N/A' 佔位。
                if ($input.val() === 'N/A') {
                    $input.val('');
                }

                $field.removeClass('moksafowo-payuni-cvs-hide-billing').removeAttr('style').show();
            });
            
            this.log('Billing address fields shown');
        },

        log: function(...args) {
            if (this.config.debug) {
                console.log('[PAYUNi Store]', ...args);
            }
        }
    };

    $(document).ready(function() {
        PayuniStoreSelector.init();
    });

    window.PayuniStoreSelector = PayuniStoreSelector;

})(jQuery);
