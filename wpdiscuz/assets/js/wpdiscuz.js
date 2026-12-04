;
let wpdiscuzLoadRichEditor = parseInt(wpdiscuzAjaxObj.loadRichEditor, 10);
if (wpdiscuzLoadRichEditor) {
    var wpDiscuzEditor = new WpdEditor();
}


function wpdMessagesOnInit(message, type) {
    wpdiscuzAjaxObj.setCommentMessage(message, type);
    setTimeout(function () {
        location.href = location.href.substring(0, location.href.indexOf('wpdiscuzUrlAnchor') - 1);
    }, 3000);
}

/**
 * @param {string/array} message(s) - message(s) to show
 * @param {string/array} type(s) - message(s) type(s). acceptable values error/success/warning
 * @param {string/array} delay(s) - timeout(s) before message(s) disappears
 */
wpdiscuzAjaxObj.setCommentMessage = function (message, type, delay) {
    var className = 'wpdiscuz-message-error';
    if (message instanceof Array) {
        for (var i in message) {
            if (type instanceof Array) {
                if (type[i] === 'success') {
                    className = 'wpdiscuz-message-success';
                } else if (type[i] === 'warning') {
                    className = 'wpdiscuz-message-warning';
                }
            } else {
                if (type === 'success') {
                    className = 'wpdiscuz-message-success';
                } else if (type === 'warning') {
                    className = 'wpdiscuz-message-warning';
                }
            }
            jQuery('<div/>')
                .addClass(className)
                .html(message[i])
                .prependTo('#wpdiscuz-comment-message')
                .delay(delay instanceof Array ? delay[i] : delay ? delay : 4000)
                .fadeOut(1000, function () {
                    jQuery(this).remove();
                });
        }
    } else {
        if (type === 'success') {
            className = 'wpdiscuz-message-success';
        } else if (type === 'warning') {
            className = 'wpdiscuz-message-warning';
        }
        jQuery('<div/>')
            .addClass(className)
            .html(message)
            .prependTo('#wpdiscuz-comment-message')
            .delay(delay ? delay : 4000)
            .fadeOut(1000, function () {
                jQuery(this).remove();
            });
    }
};

wpdiscuzAjaxObj.applyFilterOnPhrase = function (phrase, key, el) {
    if (wpdiscuzAjaxObj.phraseFilters) {
        jQuery.each(wpdiscuzAjaxObj.phraseFilters, function (i) {
            if (typeof wpdiscuzAjaxObj[wpdiscuzAjaxObj.phraseFilters[i]] === "function") {
                phrase = wpdiscuzAjaxObj[wpdiscuzAjaxObj.phraseFilters[i]](phrase, key, el);
            }
        });
    }
    return phrase;
};
jQuery(document).ready(function ($) {
    /* global wpdiscuzAjaxObj */
    /* global Cookies */
    /* global grecaptcha */
    /* global Quill */
    $('body').addClass('wpdiscuz_' + wpdiscuzAjaxObj.version);
    var isUserLoggedIn = wpdiscuzAjaxObj.is_user_logged_in;
    var isShowCaptchaForGuests = wpdiscuzAjaxObj.wc_captcha_show_for_guest == 1 && !isUserLoggedIn;
    var isShowCaptchaForMembers = wpdiscuzAjaxObj.wc_captcha_show_for_members == 1 && isUserLoggedIn;
    var wpdiscuzRecaptchaVersion = wpdiscuzAjaxObj.wpDiscuzReCaptchaVersion;
    var commentListLoadType = parseInt(wpdiscuzAjaxObj.commentListLoadType, 10);
    var wpdiscuzPostId = parseInt(wpdiscuzAjaxObj.wc_post_id, 10);
    var commentListUpdateType = parseInt(wpdiscuzAjaxObj.commentListUpdateType, 10);
    var commentListUpdateTimer = parseInt(wpdiscuzAjaxObj.commentListUpdateTimer, 10) * 1000;
    var enableGuestsLiveUpdate = parseInt(wpdiscuzAjaxObj.liveUpdateGuests, 10);
    var loadLastCommentId = wpdiscuzAjaxObj.loadLastCommentId;
    var bubbleLastCommentId = loadLastCommentId;
    var firstLoadWithAjax = parseInt(wpdiscuzAjaxObj.firstLoadWithAjax, 10);
    var isRateEditable = parseInt(wpdiscuzAjaxObj.is_rate_editable, 10);
    if (Cookies.get('wpdiscuz_comments_sorting')) {
        Cookies.remove('wpdiscuz_comments_sorting', {path: ''});
    }
    if (Cookies.get('wordpress_last_visit')) {
        Cookies.remove('wordpress_last_visit', {path: ''});
    }
    if (Cookies.get('wpdiscuz_last_visit')) {
        Cookies.remove('wpdiscuz_last_visit', {path: ''});
    }
    var wordpressIsPaginate = parseInt(wpdiscuzAjaxObj.wordpressIsPaginate, 10);
    var storeCommenterData = wpdiscuzAjaxObj.storeCommenterData;
    var wpdiscuzUploader = parseInt(wpdiscuzAjaxObj.wmuEnabled, 10);
    var isCookiesEnabled = wpdiscuzAjaxObj.isCookiesEnabled;
    var wpdCookiesConsent = true;
    var wpdiscuzCookiehash = wpdiscuzAjaxObj.cookiehash;
    var isLoadOnlyParentComments = parseInt(wpdiscuzAjaxObj.isLoadOnlyParentComments, 10);
    var enableDropAnimation = parseInt(wpdiscuzAjaxObj.enableDropAnimation, 10) ? 500 : 0;
    var isNativeAjaxEnabled = parseInt(wpdiscuzAjaxObj.isNativeAjaxEnabled, 10);
    var userInteractionCheck = parseInt(wpdiscuzAjaxObj.userInteractionCheck, 10);
    var bubbleEnabled = parseInt(wpdiscuzAjaxObj.enableBubble, 10);
    var bubbleLiveUpdate = parseInt(wpdiscuzAjaxObj.bubbleLiveUpdate, 10);
    var bubbleHintTimeout = parseInt(wpdiscuzAjaxObj.bubbleHintTimeout, 10);
    var bubbleHintHideTimeout = parseInt(wpdiscuzAjaxObj.bubbleHintHideTimeout, 10) ? parseInt(wpdiscuzAjaxObj.bubbleHintHideTimeout, 10) : 5;
    var bubbleShowNewCommentMessage = parseInt(wpdiscuzAjaxObj.bubbleShowNewCommentMessage, 10);
    var bubbleLocation = wpdiscuzAjaxObj.bubbleLocation;
    var inlineFeedbackAttractionType = wpdiscuzAjaxObj.inlineFeedbackAttractionType;
    var scrollSize = parseInt(wpdiscuzAjaxObj.scrollSize, 10);
    scrollSize = scrollSize ? scrollSize : 32;
    var wpdiscuzAgreementFields = [];
    var reCaptchaWidgets = [];
    var bubbleNewCommentIds = [];
    var addingComment = false;
    var wpdiscuzLoadCount = 1;
    var userInteractedAt = 0;
    var wpdiscuzNonce = null;
    var pendingNoncePromise = null;

    function ensureNonce(isNative) {
        if (wpdiscuzNonce) {
            return $.Deferred().resolve(wpdiscuzNonce).promise();
        }
        if (pendingNoncePromise) {
            return pendingNoncePromise;
        }
        var nonceData = new FormData();
        nonceData.append('action', 'wpdGetNonce');
        pendingNoncePromise = getAjaxObj(isNative, false, nonceData).always(function (response) {
            if (response && response.data) {
                wpdiscuzNonce = response.data[wpdiscuzAjaxObj.nonceName];
            }
            pendingNoncePromise = null;
        });
        return pendingNoncePromise;
    }


    var htmlScrollBehavior = $('html').css('scroll-behavior');
    var bodyScrollBehavior = $('body').css('scroll-behavior');

    if (userInteractionCheck) {
        document.addEventListener('mousedown', wpdEventTriggered);
        document.addEventListener('mousemove', wpdEventTriggered);
        document.addEventListener('touchstart', wpdEventTriggered);
        document.addEventListener('scroll', wpdEventTriggered);
        document.addEventListener('keydown', wpdEventTriggered);
    }

    function wpdEventTriggered(evt) {
        userInteractedAt = Math.ceil(Date.now() / 1000);
    }

    $("#wp-admin-bar-wpdiscuz > .ab-item").prepend("<img src='" + wpdiscuzAjaxObj.menu_icon + "' style='width:22px;height:22px;vertical-align:middle;'>");
    $(document).on('mouseover', '#wp-admin-bar-wpdiscuz', function () {
        $(this).find('> .ab-item img').attr('src', wpdiscuzAjaxObj.menu_icon_hover);
    });
    $(document).on('mouseleave', '#wp-admin-bar-wpdiscuz', function () {
        $(this).find('> .ab-item img').attr('src', wpdiscuzAjaxObj.menu_icon);
    });

    loginButtonsClone();
    if (wpdiscuzLoadRichEditor && $('#wpd-editor-0_0').length) {
        wpDiscuzEditor.createEditor('#wpd-editor-0_0');
    }

    window.addEventListener('beforeunload', function (e) {
        var forms = $('.wpd-form').not(':hidden');
        if (forms.length) {
            if (wpdiscuzLoadRichEditor && document.querySelector('.wpdiscuz-textarea-wrap')) {
                for (var i = 0; i < forms.length; i++) {
                    if (wpDiscuzEditor.createEditor($(forms[i]).find('.ql-container').attr('id')).getText() !== '\n') {
                        e.preventDefault();
                        e.returnValue = '';
                        return;
                    }
                }
            } else {
                for (var i = 0; i < forms.length; i++) {
                    if ($(forms[i]).find('.wc_comment').val()) {
                        e.preventDefault();
                        e.returnValue = '';
                        return;
                    }
                }
            }
        }
    });

    if (!wpdiscuzLoadRichEditor) {
        $(document).on('input', 'textarea.wc_comment', function () {
            setTextareaCharCount($(this));
        });

        $.each($('textarea.wc_comment'), function () {
            setTextareaCharCount($(this));
        });
    }

    $('body').on('focus', '#wpdcom .ql-editor, #wpdcom .wc_comment', function () {
        $('.wpd-form-foot', $(this).parents('.wpd_comm_form')).slideDown(enableDropAnimation);
    });
    $('body').on('focus', '#wpdcom textarea', function () {
        if (!$(this).next('.autogrow-textarea-mirror').length) {
            $(this).autoGrow();
        }
    });

    if (!isUserLoggedIn) {
        var commentAuthorCookies = {
            comment_author: Cookies.get('comment_author_' + wpdiscuzCookiehash),
            comment_author_email: Cookies.get('comment_author_email_' + wpdiscuzCookiehash),
            comment_author_url: Cookies.get('comment_author_url_' + wpdiscuzCookiehash)
        };
        setCookieInForm(commentAuthorCookies);
    }

    $('.wpd-vote-down.wpd-dislike-hidden').remove();
    $('.wpd-toolbar-hidden').prev('[id^=wpd-editor-]').css('border-bottom', "1px solid #dddddd");

    $('body').on('click', '#wpd-editor-source-code-wrapper-bg', function () {
        $(this).hide();
        $('#wpd-editor-source-code-wrapper').hide();
        $('#wpd-editor-uid').val('');
        $('#wpd-editor-source-code').val('');
    });

    if (wpdiscuzLoadRichEditor) {
        $('body').on('click', '#wpd-insert-source-code', function () {
            var editor = wpDiscuzEditor.createEditor('#' + $('#wpd-editor-uid').val());
            editor.deleteText(0, editor.getLength(), Quill.sources.USER);
            var html = $('#wpd-editor-source-code').val();
            if (html.length) {
                editor.clipboard.dangerouslyPasteHTML(0, html, Quill.sources.USER);
            }
            editor.update();
            $('#wpd-editor-source-code-wrapper-bg').hide();
            $('#wpd-editor-source-code-wrapper').hide();
            $('#wpd-editor-uid').val('');
            $('#wpd-editor-source-code').val('');
        });
    }

    $('body').on('click', '.wpd-reply-button', function () {
        var uniqueID = getUniqueID($(this), 0);
        if (!uniqueID) {
            return;
        }
        if ($(this).hasClass('wpdiscuz-clonned')) {
            if (wpdiscuzLoadRichEditor) {
                setTimeout(function () {
                    wpDiscuzEditor.createEditor('#wpd-editor-' + uniqueID).focus();
                }, enableDropAnimation);
            } else {
                setTimeout(function () {
                    $('#wc-textarea-' + uniqueID).trigger('focus');
                }, enableDropAnimation);
            }
            $('#wpd-secondary-form-wrapper-' + uniqueID).slideToggle(enableDropAnimation);
        } else {
            cloneSecondaryForm($(this));
        }
        generateReCaptcha(uniqueID);
    });

    $('body').on('click', '#wpdcom [data-wpd-clipboard]', function () {
        var val = $(this).data('wpd-clipboard');
        var mention = $(this).data('wpd-ismention');
        if (mention) {
            val = '@' + val;
        }
        var el = $('<input/>');
        el.appendTo('body').css({'position': 'absolute', 'top': '-10000000px'}).val(val);
        el.trigger('select');
        document.execCommand('copy');
        el.remove();
        wpdiscuzAjaxObj.setCommentMessage(val + '<br/>' + wpdiscuzAjaxObj.wc_copied_to_clipboard, 'success', 5000);
    });

    $('body').on('click', '.wpdiscuz-nofollow,.wc_captcha_refresh_img,.wpd-load-more-submit', function (e) {
        e.preventDefault();
    });

    $('body').on('click', '.wpd-toggle.wpd_not_clicked', function () {
        var btn = $(this);
        btn.removeClass('wpd_not_clicked');
        var uniqueID = getUniqueID($(this), 0);
        var toggle = $(this);
        var icon = $('.fas', toggle);
        if (!toggle.parents('.wpd-comment:not(.wpd-reply)').children('.wpd-reply').length && isLoadOnlyParentComments) {
            wpdiscuzShowReplies(uniqueID, btn);
        } else {
            $('#wpd-comm-' + uniqueID + '> .wpd-reply').slideToggle(700, function () {
                if ($(this).is(':hidden')) {
                    icon.removeClass('fa-chevron-up');
                    icon.addClass('fa-chevron-down');
                    toggle.find('.wpd-view-replies-text').text(wpdiscuzAjaxObj.wc_show_replies_text);
                    toggle.attr('wpd-tooltip', wpdiscuzAjaxObj.wc_show_replies_text);
                } else {
                    icon.removeClass('fa-chevron-down');
                    icon.addClass('fa-chevron-up');
                    toggle.find('.wpd-view-replies-text').text(wpdiscuzAjaxObj.wc_hide_replies_text);
                    toggle.attr('wpd-tooltip', wpdiscuzAjaxObj.wc_hide_replies_text);
                }
                btn.addClass('wpd_not_clicked');
            });
        }
    });

    $('body').on('mouseenter', '.wpd-new-loaded-comment', function () {
        $(this).removeClass('wpd-new-loaded-comment');
    });

    $('body').on('click', '.wpd-sbs-toggle', function () {
        $('.wpdiscuz-subscribe-bar').slideToggle(enableDropAnimation);
    });
//============================== reCAPTCHA ============================== //
    if (parseInt(wpdiscuzAjaxObj.wpDiscuzIsShowOnSubscribeForm, 10) && !isUserLoggedIn && wpdiscuzAjaxObj.wpDiscuzReCaptchaSK && $('#wpdiscuz-subscribe-form').length) {
        if (wpdiscuzRecaptchaVersion === '2.0') {
            setTimeout(function () {
                try {
                    grecaptcha.render('wpdiscuz-recaptcha-subscribe-form', {
                        'sitekey': wpdiscuzAjaxObj.wpDiscuzReCaptchaSK,
                        'theme': wpdiscuzAjaxObj.wpDiscuzReCaptchaTheme,
                        'callback': function (response) {
                            $('#wpdiscuz-recaptcha-field-subscribe-form').val('key');
                        },
                        'expired-callback': function () {
                            $('#wpdiscuz-recaptcha-field-subscribe-form').val("");
                        }
                    });
                } catch (e) {
                    console.log(e);
                    wpdiscuzAjaxObj.setCommentMessage('reCaptcha Error: ' + e.message, 'error');
                }
            }, 1000);

            $('body').on('submit', '#wpdiscuz-subscribe-form', function (e) {
                if (!$('#wpdiscuz-recaptcha-field-subscribe-form').val()) {
                    $('.wpdiscuz-recaptcha', $(this)).css('border', '1px solid red');
                    wpdValidateFieldRequired($(this), '');
                    e.preventDefault();
                } else {
                    $('.wpdiscuz-recaptcha', $(this)).css('border', 'none');
                }
            });
        } else if (wpdiscuzRecaptchaVersion === '3.0') {
            $('body').on('click', '#wpdiscuz_subscription_button', function (e) {
                var subscriptionForm = $(this).parents('#wpdiscuz-subscribe-form');
                wpdValidateFieldRequired(subscriptionForm, '');
                e.preventDefault();
                try {
                    grecaptcha.ready(function () {
                        grecaptcha.execute(wpdiscuzAjaxObj.wpDiscuzReCaptchaSK, {action: 'wpdiscuz/wpdAddSubscription'})
                            .then(function (token) {
                                document.getElementById('wpdiscuz-recaptcha-field-subscribe-form').value = token;
                                subscriptionForm.trigger('submit');
                            }, function (reason) {
                                wpdiscuzAjaxObj.setCommentMessage('reCaptcha Error', 'error');
                                console.log(reason);
                            });
                    });
                } catch (e) {
                    console.log(e);
                    wpdiscuzAjaxObj.setCommentMessage('reCaptcha Error: ' + e.message, 'error');
                }
            });
        }
    }

    function generateReCaptcha(uniqueId) {
        if ((isShowCaptchaForGuests || isShowCaptchaForMembers) && wpdiscuzRecaptchaVersion === '2.0') {
            var commentId = getCommentID(uniqueId);
            setTimeout(function () {
                if (!reCaptchaWidgets[commentId]) {
                    try {
                        reCaptchaWidgets[commentId] = grecaptcha.render('wpdiscuz-recaptcha-' + uniqueId, {
                            'sitekey': wpdiscuzAjaxObj.wpDiscuzReCaptchaSK,
                            'theme': wpdiscuzAjaxObj.wpDiscuzReCaptchaTheme,
                            'callback': function (response) {
                                $('#wpdiscuz-recaptcha-field-' + uniqueId).val('key');
                            },
                            'expired-callback': function () {
                                $('#wpdiscuz-recaptcha-field-' + uniqueId).val("");
                            }
                        });
                    } catch (e) {
                        console.log(e);
                        wpdiscuzAjaxObj.setCommentMessage('reCaptcha Error: ' + e.message, 'error');
                    }
                }
            }, 1000);
        }
    }

    function resetReCaptcha(uniqueId) {
        if ((isShowCaptchaForGuests || isShowCaptchaForMembers) && wpdiscuzRecaptchaVersion === '2.0') {
            var commentId = getCommentID(uniqueId);
            grecaptcha.reset(reCaptchaWidgets[commentId]);
        }
    }

    function wpdReCaptchaValidate(form) {
        var wpdGoogleRecaptchaValid = true;
        if (wpdiscuzRecaptchaVersion === '2.0' && $('input[name=wc_captcha]', form).length && !$('input[name=wc_captcha]', form).val().length) {
            wpdGoogleRecaptchaValid = false;
            $('.wpdiscuz-recaptcha', form).css('border', '1px solid red');
        } else if (wpdiscuzRecaptchaVersion === '2.0' && $('input[name=wc_captcha]', form).length) {
            $('.wpdiscuz-recaptcha', form).css('border', 'none');
        }
        return wpdGoogleRecaptchaValid;
    }

    function wpdReCaptchaValidateOnSubscribeForm(form) {
        var wpdGoogleRecaptchaValid = true;
        if (wpdiscuzRecaptchaVersion === '2.0' && $('input[name=wpdiscuz_recaptcha_subscribe_form]', form).length && !$('input[name=wpdiscuz_recaptcha_subscribe_form]', form).val().length) {
            wpdGoogleRecaptchaValid = false;
            $('.wpdiscuz-recaptcha', form).css('border', '1px solid red');
        } else if (wpdiscuzRecaptchaVersion === '2.0' && $('input[name=wpdiscuz_recaptcha_subscribe_form]', form).length) {
            $('.wpdiscuz-recaptcha', form).css('border', 'none');
        }
        return wpdGoogleRecaptchaValid;
    }

    if ((isShowCaptchaForGuests || isShowCaptchaForMembers) && wpdiscuzRecaptchaVersion === '2.0') {
        var ww = $(window).width();
        var wpcomm = $('#wpdcom').width();
        if (wpcomm >= 1100) {
            $("#wpdcom .wpd_main_comm_form .wpd-field-captcha .wpdiscuz-recaptcha").css({
                "transform-origin": "right 0",
                "-webkit-transform-origin": "right 0",
                "transform": "scale(0.9)",
                "-webkit-transform": "scale(0.9)"
            });
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-field-captcha .wpdiscuz-recaptcha").css({
                "transform-origin": "right 0",
                "-webkit-transform-origin": "right 0",
                "transform": "scale(0.9)",
                "-webkit-transform": "scale(0.9)"
            });
            $("#wpdcom .wpd_main_comm_form .wpd-form-col-left").css({"width": "65%"});
            $("#wpdcom .wpd_main_comm_form .wpd-form-col-right").css({"width": "35%"});
        }
        if (wpcomm >= 940 && wpcomm < 1100) {
            $("#wpdcom .wpd_main_comm_form .wpd-field-captcha .wpdiscuz-recaptcha").css({
                "transform-origin": "right 0",
                "-webkit-transform-origin": "right 0",
                "transform": "scale(0.9)",
                "-webkit-transform": "scale(0.9)"
            });
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-field-captcha .wpdiscuz-recaptcha").css({
                "transform-origin": "right 0",
                "-webkit-transform-origin": "right 0",
                "transform": "scale(0.9)",
                "-webkit-transform": "scale(0.9)"
            });
            $("#wpdcom .wpd_main_comm_form .wpd-form-col-left").css({"width": "60%"});
            $("#wpdcom .wpd_main_comm_form .wpd-form-col-right").css({"width": "40%"});
        }
        if (wpcomm >= 810 && wpcomm < 940) {
            $("#wpdcom .wpd_main_comm_form .wpd-field-captcha .wpdiscuz-recaptcha").css({
                "transform": "scale(0.9)",
                "-webkit-transform": "scale(0.9)"
            });
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-field-captcha .wpdiscuz-recaptcha").css({
                "transform": "scale(0.8)",
                "-webkit-transform": "scale(0.8)"
            });
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-form-col-left").css({"width": "40%"});
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-form-col-right").css({"width": "60%"});
        }
        if (wpcomm >= 730 && wpcomm < 810) {
            $("#wpdcom .wpd_main_comm_form .wpd-field-captcha .wpdiscuz-recaptcha").css({
                "transform": "scale(0.9)",
                "-webkit-transform": "scale(0.9)"
            });
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-field-captcha .wpdiscuz-recaptcha").css({
                "transform-origin": "right 0",
                "-webkit-transform-origin": "right 0",
                "transform": "scale(0.8)",
                "-webkit-transform": "scale(0.8)"
            });
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-form-col-left").css({"width": "45%"});
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-form-col-right").css({"width": "55%"});
        }
        if (wpcomm >= 610 && wpcomm < 730) {
            $("#wpdcom .wpd_main_comm_form .wpd-field-captcha .wpdiscuz-recaptcha").css({
                "transform": "scale(0.85)",
                "-webkit-transform": "scale(0.85)"
            });
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-field-captcha .wpdiscuz-recaptcha").css({
                "transform": "scale(0.8)",
                "-webkit-transform": "scale(0.8)"
            });
            $("#wpdcom .wpd_main_comm_form .wpd-form-col-left").css({"width": "43%"});
            $("#wpdcom .wpd_main_comm_form .wpd-form-col-right").css({"width": "55%"});
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-form-col-left").css({"width": "30%"});
            $("#wpdcom .wpd-secondary-form-wrapper .wpd-form-col-right").css({"width": "70%"});
        }
        if (ww > 650) {
            if (wpcomm >= 510 && wpcomm < 610) {
                $("#wpdcom .wpd_main_comm_form .wpd-field-captcha .wpdiscuz-recaptcha").css({
                    "transform-origin": "center 0",
                    "-webkit-transform-origin": "center 0",
                    "transform": "scale(0.77)",
                    "-webkit-transform": "scale(0.77)"
                });
                $("#wpdcom .wpd-secondary-form-wrapper .wpd-field-captcha .wpdiscuz-recaptcha").css({
                    "transform-origin": "right 0",
                    "-webkit-transform-origin": "right 0",
                    "transform": "scale(0.77)",
                    "-webkit-transform": "scale(0.77)"
                });
                $("#wpdcom .wpd_main_comm_form .wpd-form-col-left").css({"width": "35%"});
                $("#wpdcom .wpd_main_comm_form .wpd-form-col-right").css({"width": "63%"});
                $("#wpdcom .wpd-secondary-form-wrapper .wpd-form-col-left").css({
                    "width": "30%",
                    "position": "relative",
                    "right": "-60px"
                });
                $("#wpdcom .wpd-secondary-form-wrapper .wpd-form-col-right").css({"width": "70%"});
                $("#wpdcom .wpd-secondary-form-wrapper .wc-form-footer").css({"margin-left": "0px"});
            }
            if (wpcomm >= 470 && wpcomm < 510) {
                $("#wpdcom .wpd_main_comm_form .wpd-field-captcha .wpdiscuz-recaptcha").css({
                    "transform-origin": "center 0",
                    "-webkit-transform-origin": "center 0",
                    "transform": "scale(0.77)",
                    "-webkit-transform": "scale(0.77)"
                });
                $("#wpdcom .wpd-secondary-form-wrapper .wpd-field-captcha .wpdiscuz-recaptcha").css({
                    "transform-origin": "right 0",
                    "-webkit-transform-origin": "right 0",
                    "transform": "scale(0.77)",
                    "-webkit-transform": "scale(0.77)"
                });
                $("#wpdcom .wpd_main_comm_form .wpd-form-col-left").css({"width": "40%"});
                $("#wpdcom .wpd_main_comm_form .wpd-form-col-right").css({"width": "60%"});
                $("#wpdcom .wpd-secondary-form-wrapper .wpd-form-col-left").css({
                    "float": "none",
                    "width": "100%",
                    "display": "block"
                });
                $("#wpdcom .wpd-secondary-form-wrapper .wpd-form-col-right").css({
                    "float": "none",
                    "width": "100%",
                    "display": "block"
                });
                $("#wpdcom .wpd_main_comm_form .wc-form-footer").css({"margin-left": "0px"});
                $("#wpdcom .wpd-secondary-form-wrapper .wc-form-footer").css({"margin-left": "0px"});
            }
            if (wpcomm < 470) {
                $("#wpdcom .wpd-secondary-form-wrapper .wpd-field-captcha .wpdiscuz-recaptcha").css({
                    "margin": "0px auto",
                    "transform-origin": "center 0",
                    "-webkit-transform-origin": "center 0"
                });
                $("#wpdcom .wpd-form-col-left").css({"float": "none", "width": "100%", "display": "block"});
                $("#wpdcom .wpd-form-col-right").css({"float": "none", "width": "100%", "display": "block"});
                $("#wpdcom .wpd-secondary-form-wrapper .wc-form-footer").css({"margin-left": "0px"});
                $("#wpdcom .wpd-secondary-form-wrapper .wc_notification_checkboxes").css({"text-align": "center"});
                $("#wpdcom .wpd-secondary-form-wrapper .wc-field-submit").css({"text-align": "center"});
            }
        }
    }

//============================== /reCAPTCHA ============================== //
//============================== ADD COMMENT FUNCTION ============================== //

    $('body').on('click', '.wc_comm_submit.wpd_not_clicked', function () {
        var currentSubmitBtn = $(this);
        var depth = 1;
        var wcForm = $(this).parents('form');

        if (wcForm.attr('data-uploading') === 'true') {
            wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj.wmuPhraseDoingUpload, 'wmuPhraseDoingUpload', wcForm), 'warning');
            return;
        }

        if (!wcForm.hasClass('wpd_main_comm_form')) {
            depth = getCommentDepth($(this).parents('.wpd-comment'));
        }

        $(document.body).trigger('wpdiscuz_new_comment', [currentSubmitBtn, wcForm, depth]);

        wpdValidateFieldRequired(wcForm, '#wpd-editor-' + $('.wpdiscuz_unique_id', wcForm).val());
        wcForm.on('submit', function (e) {
            e.preventDefault();
        });
        if (wcForm[0].checkValidity() && wpdReCaptchaValidate(wcForm)) {
            addingComment = true;
            addAgreementInCookie(wcForm);
            $(currentSubmitBtn).removeClass('wpd_not_clicked');
            const data = new FormData();
            data.append('action', 'wpdAddComment');
            const inputs = $(":input", wcForm);
            let filesSize = 0;
            inputs.each(function () {
                let elem = this;

                if (elem.name !== '') {
                    if (elem.type == 'file') {
                        const files = elem.files;
                        $.each(files, function (i, file) {
                            data.append(elem.name + '[' + i + ']', file);
                            filesSize += file.size;
                        });
                    } else if (elem.type != 'checkbox' && elem.type != 'radio') {
                        data.append(elem.name + '', $(elem).val().trim());
                    } else if (elem.type == 'checkbox' || elem.type == 'radio') {
                        if ($(elem).is(':checked')) {
                            data.append(elem.name + '', $(elem).val());
                        }
                    }
                }
            });

            if (filesSize > parseInt(wpdiscuzAjaxObj.wmuMaxFileSize, 10)) {
                wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj.wmuPhraseMaxFileSize, 'wmuPhraseMaxFileSize', wcForm), 'error', 3000);
                $(currentSubmitBtn).addClass('wpd_not_clicked');
                return false;
            } else if (filesSize > parseInt(wpdiscuzAjaxObj.wmuPostMaxSize, 10)) {
                wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj.wmuPhrasePostMaxSize, 'wmuPhrasePostMaxSize', wcForm), 'error', 3000);
                $(currentSubmitBtn).addClass('wpd_not_clicked');
                return false;
            }

            data.append('wpd_comment_depth', depth);

            if (wpdiscuzAjaxObj.wpdiscuz_zs) {
                data.append('wpdiscuz_zs', wpdiscuzAjaxObj.wpdiscuz_zs);
            }

            if ($('.wpd-cookies-checkbox', wcForm).length) {
                if (!$('.wpd-cookies-checkbox', wcForm).prop("checked")) {
                    wpdCookiesConsent = false;
                }
            } else if (isUserLoggedIn) {
                wpdCookiesConsent = false;
            }
            $('#wpdiscuz-loading-bar').show();
            if (wpdiscuzAjaxObj.wpDiscuzReCaptchaSK && wpdiscuzRecaptchaVersion === '3.0' && ((wpdiscuzAjaxObj.wc_captcha_show_for_guest == 1 && !wpdiscuzAjaxObj.is_user_logged_in) || (wpdiscuzAjaxObj.wc_captcha_show_for_members == 1 && wpdiscuzAjaxObj.is_user_logged_in))) {
                try {
                    grecaptcha.ready(function () {
                        grecaptcha.execute(wpdiscuzAjaxObj.wpDiscuzReCaptchaSK, {action: 'wpdiscuz/addComment'})
                            .then(function (token) {
                                data.append('g-recaptcha-response', token);
                                wpdiscuzSendComment(wcForm, data, currentSubmitBtn);
                            }, function (reason) {
                                wpdiscuzAjaxObj.setCommentMessage('reCaptcha Error', 'error');
                                console.log(reason);
                            });
                    });
                } catch (e) {
                    console.log(e);
                    wpdiscuzAjaxObj.setCommentMessage('reCaptcha Error: ' + e.message, 'error');
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                }
            } else {
                wpdiscuzSendComment(wcForm, data, currentSubmitBtn);
            }

        }
        resetReCaptcha($('.wpdiscuz_unique_id', wcForm).val());
        wpdiscuzReset();
    });

    /**
     * Makes the current values of the anti-spam fields of a form their default values, see
     * isAntispamField(). Resetting the form after its comment is posted then keeps the values
     * anti-spam scripts set once the page loaded, instead of putting back the ones the page was
     * served with and getting the next comment from the form rejected. Every other field is
     * cleared by the reset as before.
     */
    function keepAntispamFieldValues(form) {
        $('input, textarea', form).not(':checkbox, :radio, :file, :submit, :button').each(function () {
            if (isAntispamField(this.name)) {
                this.defaultValue = this.value;
            }
        });
    }

    function wpdiscuzSendComment(wcForm, data, currentSubmitBtn) {
        $(document.body).trigger('wpdiscuz_before_send_comment', [wcForm, data, currentSubmitBtn]);
        getAjaxObj(isNativeAjaxEnabled, false, data)
            .done(function (r) {
                $(currentSubmitBtn).addClass('wpd_not_clicked');
                if (typeof r === 'object') {
                    if (r.success) {
                        if (wpdiscuzAjaxObj.commentFormView === "collapsed") {
                            $('.wpd-form-foot', wcForm).slideUp(enableDropAnimation);
                        }
                        r.data.wc_all_comments_count_new = parseInt(r.data.wc_all_comments_count_new, 10);
                        $('.wpd-thread-info').html(r.data.wc_all_comments_count_before_threads_html);
                        $('.wpd-thread-info').attr('data-comments-count', r.data.wc_all_comments_count_new);
                        $('#wpd-bubble-all-comments-count').replaceWith(r.data.wc_all_comments_count_bubble_html);
                        var animateDelay = enableDropAnimation;
                        if (r.data.is_main) {
                            addCommentsAfterSticky(r.data.message);
                        } else {
                            animateDelay = enableDropAnimation + 700;
                            $('#wpd-secondary-form-wrapper-' + r.data.uniqueid).slideToggle(700);
                            if (r.data.is_in_same_container == 1) {
                                $('#wpd-secondary-form-wrapper-' + r.data.uniqueid).after(r.data.message);
                            } else {
                                $('#wpd-comm-' + r.data.uniqueid).after(r.data.message);
                            }
                        }
                        notifySubscribers(r);
                        wpdiscuzRedirect(r);
                        if (isCookiesEnabled && wpdCookiesConsent) {
                            addCookie(r.data);
                        } else if (!wpdCookiesConsent) {
                            $('.wpd-cookies-checkbox').prop('checked', false);
                        }
                        keepAntispamFieldValues(wcForm);
                        wcForm.get(0).reset();
                        wpdClearDraft($('.wpdiscuz_unique_id', wcForm).val());
                        if (wpdiscuzLoadRichEditor) {
                            wpDiscuzEditor.createEditor('#wpd-editor-' + $('.wpdiscuz_unique_id', wcForm).val()).setContents([{insert: '\n'}]);
                        } else {
                            setTextareaCharCount(wcForm.find('.wc_comment'));
                        }
                        setCookieInForm(r.data);
                        $('.wmu-preview-wrap', wcForm).remove();
                        deleteAgreementFields();
                        if (parseInt(wpdiscuzAjaxObj.scrollToComment, 10)) {
                            setTimeout(function () {
                                unsetHtmlAndBodyScrollBehaviors();
                                $('html, body').animate({
                                    scrollTop: $('#comment-' + r.data.new_comment_id).offset().top - scrollSize
                                }, 1000, restoreHtmlAndBodyScrollBehaviors);
                            }, animateDelay);
                        }
                        runCallbacks(r, wcForm);
                        $(document.body).trigger('wpdiscuz_comment_post_success', [wcForm, data, currentSubmitBtn, r.data]);
                    } else if (r.data) {
                        var errCode = typeof r.data === 'object' && r.data.errorCode ? r.data.errorCode : r.data;
                        var errMsg = typeof r.data === 'object' && r.data.error
                            ? r.data.error
                            : wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj[errCode], errCode, wcForm);
                        wpdiscuzAjaxObj.setCommentMessage(errMsg, 'error');
                        runCallbacks(r, wcForm);
                        $(document.body).trigger('wpdiscuz_comment_post_error', [wcForm, data, currentSubmitBtn, r.data]);
                    }
                } else {
                    wpdiscuzAjaxObj.setCommentMessage(r, 'error');
                }
                $('#wpdiscuz-loading-bar').fadeOut(250);
                addingComment = false;
                $(document.body).trigger('wpdiscuz_comment_post_complete', [wcForm, data, currentSubmitBtn]);
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
                $(currentSubmitBtn).addClass('wpd_not_clicked');
                $('#wpdiscuz-loading-bar').fadeOut(250);
                $(document.body).trigger('wpdiscuz_comment_post_failed', [wcForm, data, currentSubmitBtn]);
            });
    }

    $(document.body).on('wpdiscuz_comment_post_success', function (e, wcForm, data, currentSubmitBtn, response) {
        const threadFilter = $('.wpd-thread-filter');

        if ((typeof response === 'undefined') || isNaN(response.wc_all_comments_count_new) || (typeof response.wc_all_comments_count_new === 'undefined') || !response.wc_all_comments_count_new) {
            threadFilter.find('.wpd-filter').addClass('wpdiscuz-hidden');
        } else {
            threadFilter.find('.wpd-filter').removeClass('wpdiscuz-hidden');
        }
    });

    function notifySubscribers(r) {
        if (!r.data.held_moderate) {
            var data = new FormData();
            data.append('action', 'wpdCheckNotificationType');
            data.append('comment_id', r.data.new_comment_id);
            data.append('email', r.data.comment_author_email);
            data.append('isParent', r.data.is_main);
            getAjaxObj(isNativeAjaxEnabled, true, data);
        }
    }

    function wpdiscuzRedirect(r) {
        if (r.data.redirect > 0 && r.data.new_comment_id) {
            var data = new FormData();
            data.append('action', 'wpdRedirect');
            data.append('commentId', r.data.new_comment_id);
            getAjaxObj(isNativeAjaxEnabled, true, data)
                .done(function (r) {
                    if (typeof r === 'object') {
                        if (r.success) {
                            setTimeout(function () {
                                location.href = r.data;
                            }, 2000);
                        }
                    }
                })
                .fail(function (jqXHR, textStatus, errorThrown) {
                    console.log(errorThrown);
                });
        }
    }

    function setCookieInForm(obj) {
        $('.wpd_comm_form .wc_name').val(obj.comment_author);
        if (obj.comment_author_email && obj.comment_author_email.indexOf('@example.com') < 0) {
            $('.wpd_comm_form .wc_email').val(obj.comment_author_email);
        }
        if (obj.comment_author_url) {
            $('.wpd_comm_form .wc_website').val(obj.comment_author_url);
        }
    }

    function addCookie(obj) {
        var email = obj.comment_author_email;
        var name = obj.comment_author;
        var weburl = obj.comment_author_url;
        if (storeCommenterData == null) {
            Cookies.set('comment_author_email_' + wpdiscuzCookiehash, email);
            Cookies.set('comment_author_' + wpdiscuzCookiehash, name);
            if (weburl.length) {
                Cookies.set('comment_author_url_' + wpdiscuzCookiehash, weburl);
            }
        } else {
            storeCommenterData = parseInt(storeCommenterData, 10);
            Cookies.set('comment_author_email_' + wpdiscuzCookiehash, email, {expires: storeCommenterData, path: '/'});
            Cookies.set('comment_author_' + wpdiscuzCookiehash, name, {expires: storeCommenterData, path: '/'});
            if (weburl.length) {
                Cookies.set('comment_author_url_' + wpdiscuzCookiehash, weburl, {
                    expires: storeCommenterData,
                    path: '/'
                });
            }
        }
        if ($('.wpd-cookies-checkbox').length) {
            $('.wpd-cookies-checkbox').prop('checked', true);
        }
    }

//============================== /ADD COMMENT FUNCTION ============================== //
//============================== EDIT COMMENT FUNCTION ============================== //
    var wcCommentTextBeforeEditing;

    $('body').on('click', '.wpd_editable_comment', function () {
        if (wcCommentTextBeforeEditing && $('.wpdiscuz-edit-form-wrap').length) {
            wpdCancelOrSave(getUniqueID($('.wpdiscuz-edit-form-wrap'), 0), wcCommentTextBeforeEditing);
        }
        var el = $(this);
        var uniqueID = getUniqueID(el, 0);
        var commentID = getCommentID(uniqueID);
        var data = new FormData();
        data.append('action', 'wpdEditComment');
        data.append('commentId', commentID);
        wcCommentTextBeforeEditing = $('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-text').get(0);
        getAjaxObj(isNativeAjaxEnabled, true, data)
            .done(function (r) {
                if (typeof r === 'object') {
                    if (r.success) {
                        $('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-right .wpd-comment-text').replaceWith(r.data.html);
                        if (wpdiscuzLoadRichEditor) {
                            var currentEditor = wpDiscuzEditor.createEditor('#wpd-editor-edit_' + uniqueID);
                            currentEditor.clipboard.dangerouslyPasteHTML(0, r.data.content);
                            currentEditor.update();
                            $('.wpd-toolbar-hidden').prev('[id^=wpd-editor-]').css('border-bottom', "1px solid #dddddd");
                        } else {
                            $('#wc-textarea-edit_' + uniqueID).val(r.data.content);
                            setTextareaCharCount($('#wc-textarea-edit_' + uniqueID));
                        }
                        $('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-right .wpd_editable_comment').hide();
                        $('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-last-edited').hide();
                    } else {
                        wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj[r.data], r.data, el), 'error');
                    }
                } else {
                    console.log(r);
                }
                $('#wpdiscuz-loading-bar').fadeOut(250);
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
                $('#wpdiscuz-loading-bar').fadeOut(250);
            });
    });

    $('body').on('click', '.wc_save_edited_comment', function () {
        var el = $(this)
        var uniqueID = getUniqueID(el);
        var commentID = getCommentID(uniqueID);
        var editCommentForm = $('#wpd-comm-' + uniqueID + ' #wpdiscuz-edit-form');
        wpdValidateFieldRequired(editCommentForm, '#wpd-editor-edit_' + uniqueID);
        editCommentForm.on('submit', function (e) {
            e.preventDefault();
        });

        if (editCommentForm[0].checkValidity()) {
            var data = new FormData();
            data.append('action', 'wpdSaveEditedComment');
            data.append('commentId', commentID);
            var inputs = $(":input", editCommentForm);
            inputs.each(function () {
                if (this.name !== '' && this.type !== 'checkbox' && this.type !== 'radio') {
                    data.append(this.name + '', $(this).val());
                }
                if (this.type === 'checkbox' || this.type === 'radio') {
                    if ($(this).is(':checked')) {
                        data.append(this.name + '', $(this).val());
                    }
                }
            });

            getAjaxObj(isNativeAjaxEnabled, true, data)
                .done(function (r) {
                    if (typeof r === 'object') {
                        if (r.success) {
                            wpdCancelOrSave(uniqueID, r.data.message);
                            if (r.data.comment_approved_html) {
                                $('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-subheader').append(r.data.comment_approved_html);
                            }
                            if (r.data.lastEdited) {
                                $('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-last-edited').remove();
                                $(r.data.lastEdited).insertAfter('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-right .wpd-comment-text');
                            }
                            if (r.data.twitterShareLink) {
                                $('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-share .wpd-tooltip-content .wc_tw').attr('href', r.data.twitterShareLink);
                            }
                            if (r.data.whatsappShareLink) {
                                $('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-share .wpd-tooltip-content .wc_whatsapp').attr('href', r.data.whatsappShareLink);
                            }
                            if (wpdiscuzLoadRichEditor) {
                                wpDiscuzEditor.removeEditor('#wpd-editor-edit_' + uniqueID);
                            }
                        } else {
                            wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj[r.data], r.data, el), 'error');
                        }
                        runCallbacks(r, commentID);
                    } else {
                        wpdiscuzAjaxObj.setCommentMessage(r, 'error');
                    }
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                })
                .fail(function (jqXHR, textStatus, errorThrown) {
                    console.log(errorThrown);
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                });
        }
    });

    $('body').on('click', '.wc_cancel_edit', function () {
        var uniqueID = getUniqueID($(this));
        wpdCancelOrSave(uniqueID, wcCommentTextBeforeEditing);
        if (wpdiscuzLoadRichEditor) {
            wpDiscuzEditor.removeEditor('#wpd-editor-edit_' + uniqueID);
        }
    });

    function wpdCancelOrSave(uniqueID, content) {
        var editFormWrap = $('#wpd-comm-' + uniqueID + ' .wpdiscuz-edit-form-wrap');
        $('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-right .wpd_editable_comment').show();
        wpdReleaseEditors(editFormWrap);
        editFormWrap.replaceWith(content);
        $('#wpd-comm-' + uniqueID + ' > .wpd-comment-wrap .wpd-comment-last-edited').show();
    }

//============================== /EDIT COMMENT FUNCTION ============================== //
//============================== LOAD MORE ============================== //
    if (!wordpressIsPaginate && firstLoadWithAjax) {
        wpdiscuzLoadCount = 0;
        if (firstLoadWithAjax == 1) {
            setTimeout(function () {
                wpdiscuzLoadComments(true);
            }, 500);
        } else {
            $('body').on('click', '.wpd-load-comments', function () {
                $(this).parent('.wpd-load-more-submit-wrap').remove();
                wpdiscuzLoadComments(true);
            });
        }
    }

    $('body').on('click', '.wpd-load-more-submit', function () {
        var loadButton = $(this);
        var loaded = 'wpd-loaded';
        var loading = 'wpd-loading';
        if (loadButton.hasClass(loaded)) {
            wpdiscuzLoadComments(false, loadButton, loaded, loading);
        }
    });

    var isRun = false;
    if (commentListLoadType === 2 && !wordpressIsPaginate) {
        $('.wpd-load-more-submit').parents('.wpdiscuz-comment-pagination').hide();
        wpdiscuzScrollEvents();
        $(window).scroll(function () {
            wpdiscuzScrollEvents();
        });
    }

    function wpdiscuzScrollEvents() {
        var wpdiscuzHasMoreCommentsElement = document.getElementById('wpdiscuzHasMoreComments');
        var wpdiscuzHasMoreComments = 0;
        if (wpdiscuzHasMoreCommentsElement) {
            wpdiscuzHasMoreComments = wpdiscuzHasMoreCommentsElement.dataset.is_show_load_more;
        }
        var scrollHeight = document.getElementById('wpdcom') ? document.getElementById('wpdcom').clientHeight : 0;
        var scrollPosition = $(window).height() + $(window).scrollTop();
        if (scrollHeight && scrollPosition) {
            var scrollPercent = scrollPosition * 100 / scrollHeight;
            if (scrollPercent >= 80 && isRun === false && wpdiscuzHasMoreComments == 1) {
                isRun = true;
                wpdiscuzLoadComments(false, $('.wpd-load-more-submit'));
            }
        }
    }

    function wpdiscuzLoadComments(isFirstLoad, loadButton, loaded, loading) {
        if (loadButton) {
            loadButton.toggleClass(loaded);
            loadButton.toggleClass(loading);
        }
        var data = new FormData();
        data.append('action', 'wpdLoadMoreComments');
        var sorting = $('.wpdiscuz-sort-button-active').attr('data-sorting');
        if (sorting) {
            data.append('sorting', sorting);
        }
        data.append('offset', wpdiscuzLoadCount);
        data.append('lastParentId', getLastParentID());
        data.append('isFirstLoad', isFirstLoad ? 1 : 0);
        var filterType = $('.wpdf-active').attr('data-filter-type');
        data.append('wpdType', filterType ? filterType : '');
        getAjaxObj(isNativeAjaxEnabled, isFirstLoad && firstLoadWithAjax == 1 ? false : true, data)
            .done(function (r) {
                if (typeof r === 'object') {
                    if (r.success) {
                        wpdiscuzLoadCount++;
                        if (isFirstLoad) {
                            wpdRemoveComments($('.wpd-comment'));
                        }
                        wpdInsertLoadedComments(r.data.comment_list);
                        setLoadMoreVisibility(r, isFirstLoad && commentListLoadType !== 2);
                        isRun = false;
                        if (r.data.loadLastCommentId) {
                            loadLastCommentId = r.data.loadLastCommentId;
                        }
                        runCallbacks(r);
                        if (isFirstLoad) {
                            getSingleComment(false);
                        }
                    }
                }
                $('#wpdiscuz-loading-bar').fadeOut(250);
                $('.wpd-load-more-submit').blur();
                if (loadButton) {
                    loadButton.toggleClass(loaded);
                    loadButton.toggleClass(loading);
                }
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
                $('#wpdiscuz-loading-bar').fadeOut(250);
                $('.wpd-load-more-submit').blur();
                if (loadButton) {
                    loadButton.toggleClass(loaded);
                    loadButton.toggleClass(loading);
                }
            });
    }

    function setLoadMoreVisibility(r, showPagination) {
        var wpdiscuzHasMoreCommentsElement = document.getElementById('wpdiscuzHasMoreComments');
        if (r.data.is_show_load_more == false) {
            if (wpdiscuzHasMoreCommentsElement) {
                wpdiscuzHasMoreCommentsElement.dataset.is_show_load_more = 0;
            }
            $('.wpd-load-more-submit').parents('.wpdiscuz-comment-pagination').hide();
        } else {
            setLastParentID(r.data.last_parent_id);
            if (wpdiscuzHasMoreCommentsElement) {
                wpdiscuzHasMoreCommentsElement.dataset.is_show_load_more = 1;
            }
            if (showPagination) {
                $('.wpd-load-more-submit').parents('.wpdiscuz-comment-pagination').show();
            }
            if (r.data.comments_left > 0) {
                if (!($('.wpd-load-more-submit .wpd-comments-left').length)) {
                    const commentsLeftSpan = $("<span>");
                    commentsLeftSpan.addClass("wpd-comments-left");
                    $('.wpd-load-more-submit').append(commentsLeftSpan);
                }
                $('.wpd-load-more-submit .wpd-comments-left').text(r.data.comments_left_text);
            }
        }

        runCallbacks(r);
    }

    wpdiscuzAjaxObj.setLoadMoreVisibility = setLoadMoreVisibility;
//============================== /LOAD MORE ============================== //
//============================== VOTE  ============================== //
    $('body').on('click', '.wpd-vote-up.wpd_not_clicked, .wpd-vote-down.wpd_not_clicked', function () {
        var currentVoteBtn = $(this);
        $(currentVoteBtn).removeClass('wpd_not_clicked');
        var uniqueId = getUniqueID(currentVoteBtn);
        var commentID = getCommentID(uniqueId);
        var voteType;
        if ($(this).hasClass('wpd-vote-up')) {
            voteType = 1;
        } else {
            voteType = -1;
        }

        var data = new FormData();
        data.append('action', 'wpdVoteOnComment');
        data.append('commentId', commentID);
        data.append('voteType', voteType);
        getAjaxObj(isNativeAjaxEnabled, true, data)
            .done(function (r) {
                $(currentVoteBtn).addClass('wpd_not_clicked');
                if (typeof r === 'object') {
                    if (r.success) {
                        if (r.data.buttonsStyle === 'total') {
                            var voteCountDiv = $('#comment-' + commentID + ' .wpd-comment-footer .wpd-vote-result');
                            var votes = r.data.votes;
                            voteCountDiv.text(r.data.votesHumanReadable);
                            voteCountDiv.attr('title', votes);
                            voteCountDiv.removeClass('wpd-up wpd-down');
                            if (votes > 0) {
                                voteCountDiv.addClass('wpd-up');
                            }
                            if (votes < 0) {
                                voteCountDiv.addClass('wpd-down');
                            }
                        } else {
                            var likeCountDiv = $('#comment-' + commentID + ' .wpd-comment-footer .wpd-vote-result-like');
                            var dislikeCountDiv = $('#comment-' + commentID + ' .wpd-comment-footer .wpd-vote-result-dislike');
                            likeCountDiv.text(r.data.likeCountHumanReadable);
                            likeCountDiv.attr('title', r.data.likeCount);
                            dislikeCountDiv.text(r.data.dislikeCountHumanReadable);
                            dislikeCountDiv.attr('title', r.data.dislikeCount);
                            parseInt(r.data.likeCount, 10) > 0 ? likeCountDiv.addClass('wpd-up') : likeCountDiv.removeClass('wpd-up');
                            parseInt(r.data.dislikeCount, 10) < 0 ? dislikeCountDiv.addClass('wpd-down') : dislikeCountDiv.removeClass('wpd-down');
                        }
                        var voteUpDiv = $('#comment-' + commentID + ' .wpd-comment-footer .wpd-vote-up');
                        var voteDownDiv = $('#comment-' + commentID + ' .wpd-comment-footer .wpd-vote-down');
                        voteUpDiv.removeClass('wpd-up');
                        voteDownDiv.removeClass('wpd-down');
                        if (r.data.curUserReaction > 0) {
                            voteUpDiv.addClass('wpd-up');
                        } else if (r.data.curUserReaction < 0) {
                            voteDownDiv.addClass('wpd-down');
                        }
                    } else if (r.data) {
                        wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj[r.data], r.data, currentVoteBtn), 'error');
                    }
                    runCallbacks(r, commentID, voteType);
                } else {
                    console.log(r);
                }
                $('#wpdiscuz-loading-bar').fadeOut(250);
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
                $(currentVoteBtn).addClass('wpd_not_clicked');
                $('#wpdiscuz-loading-bar').fadeOut(250);
            });
    });
//============================== /VOTE ============================== //
//============================== SORTING ============================== //
    $(document).on('click', 'body', function (e) {
        var children = $('.wpdiscuz-sort-buttons');
        if ($(e.target).hasClass('wpdf-sorting') || $(e.target).parent().hasClass('wpdf-sorting')) {
            children.css({display: children.is(':visible') ? 'none' : 'flex'});
        } else {
            children.hide();
        }
    });
    $('body').on('click', '.wpdiscuz-sort-button:not(.wpdiscuz-sort-button-active)', function () {
        var clickedBtn = $(this);
        var sorting = $(this).attr("data-sorting");
        if (sorting) {
            $('.wpd-load-comments').parents('.wpd-load-more-submit-wrap').remove();
            $('.wpdiscuz-sort-button.wpdiscuz-sort-button-active').removeClass('wpdiscuz-sort-button-active').appendTo('.wpdiscuz-sort-buttons');
            clickedBtn.addClass('wpdiscuz-sort-button-active').prependTo('.wpdf-sorting');
            var data = new FormData();
            data.append('action', 'wpdSorting');
            data.append('sorting', sorting);
            var filterType = $('.wpdf-active').attr('data-filter-type');
            data.append('wpdType', filterType ? filterType : '');
            getAjaxObj(isNativeAjaxEnabled, true, data)
                .done(function (r) {
                    if (typeof r === 'object') {
                        if (r.success) {
                            wpdRemoveComments($('#wpdcom .wpd-comment'));
                            $('#wpdcom .wpd-thread-list').prepend(r.data.message);
                            setLoadMoreVisibility(r, false);
                            wpdiscuzLoadCount = 1;
                        }
                    }
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                })
                .fail(function (jqXHR, textStatus, errorThrown) {
                    console.log(errorThrown);
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                });
        }
    });
//============================== /SORTING ============================== //
//============================== SINGLE COMMENT ============================== //
    function getSingleComment(showReply) {
        var loc = location.href;
        var matches = loc.match(/#comment\-(\d+)/);
        if (matches !== null) {
            var commentId = matches[1];
            if (!$('#comment-' + commentId).length) {
                var data = new FormData();
                data.append('action', 'wpdGetSingleComment');
                data.append('commentId', commentId);
                getAjaxObj(isNativeAjaxEnabled, true, data)
                    .done(function (r) {
                        if (typeof r === 'object') {
                            if (r.success) {
                                var scrollToSelector = '#comment-' + commentId;
                                if ($('#comment-' + r.data.parentCommentID).length) {
                                    var parentThread = $('#comment-' + r.data.parentCommentID).parents('[id^="wpd-comm-' + r.data.parentCommentID + '_"]');
                                    wpdReleaseEditors(parentThread);
                                    parentThread.replaceWith(r.data.message);
                                } else {
                                    $('.wpd-thread-list').prepend(r.data.message);
                                }

                                runCallbacks(r);

                                unsetHtmlAndBodyScrollBehaviors();
                                $('html, body').animate({
                                    scrollTop: $(scrollToSelector).offset().top - scrollSize
                                }, 1000, restoreHtmlAndBodyScrollBehaviors);
                                if (showReply) {
                                    showReplyForm(commentId);
                                }
                            }
                        }
                        $('#wpdiscuz-loading-bar').fadeOut(250);
                    })
                    .fail(function (jqXHR, textStatus, errorThrown) {
                        console.log(errorThrown);
                        $('#wpdiscuz-loading-bar').fadeOut(250);
                    });
            } else {
                setTimeout(function () {
                    unsetHtmlAndBodyScrollBehaviors();
                    $('html, body').animate({
                        scrollTop: $('#comment-' + commentId).parents('[id^=wpd-comm-]').offset().top - scrollSize
                    }, 1000, restoreHtmlAndBodyScrollBehaviors);
                    if (showReply) {
                        showReplyForm(commentId);
                    }
                }, 500);
            }
        }
    }

    window.onhashchange = function () {
        getSingleComment(false);
    };
    if (firstLoadWithAjax != 1) {
        getSingleComment(false);
    }

    function showReplyForm(commentId) {
        setTimeout(function () {
            if (!$('#comment-' + commentId).siblings('.wpd-secondary-form-wrapper').is(':visible')) {
                $('#comment-' + commentId).find('.wpd-reply-button').trigger('click');
            }
        }, 1100);
    }

//============================== /SINGLE COMMENT ============================== //
//============================== LIVE UPDATE ============================== //
    function liveUpdate() {
        var data = new FormData();
        data.append('action', 'wpdUpdateAutomatically');
        data.append('loadLastCommentId', loadLastCommentId);
        data.append('visibleCommentIds', getVisibleCommentIds());
        getAjaxObj(isNativeAjaxEnabled, false, data)
            .done(function (r) {
                if (!addingComment) {
                    if (typeof r === 'object') {
                        if (r.success) {
                            liveUpdateImmediately(r);
                            r.data.wc_all_comments_count_new = parseInt(r.data.wc_all_comments_count_new, 10);
                            $('.wpd-thread-info').html(r.data.wc_all_comments_count_before_threads_html);
                            $('.wpd-thread-info').attr('data-comments-count', r.data.wc_all_comments_count_new);
                            $('#wpd-bubble-all-comments-count').replaceWith(r.data.wc_all_comments_count_bubble_html);
                            loadLastCommentId = r.data.loadLastCommentId;
                        }
                    }
                }
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
            });
    }

    function liveUpdateImmediately(r) {
        if (r.data.message !== undefined) {
            var commentObject;
            var message = r.data.message;
            for (var i = 0; i < message.length; i++) {
                commentObject = message[i];
                addCommentToTree(commentObject.comment_parent, commentObject.comment_html);
            }
        }
    }

//============================== /LIVE UPDATE ============================== //
//============================== READ MORE ============================== //
    $('body').on('click', '.wpdiscuz-readmore', function () {
        var uniqueId = getUniqueID($(this));
        var commentId = getCommentID(uniqueId);
        var data = new FormData();
        data.append('action', 'wpdReadMore');
        data.append('commentId', commentId);
        getAjaxObj(isNativeAjaxEnabled, true, data)
            .done(function (r) {
                if (typeof r === 'object') {
                    if (r.success) {
                        $('#comment-' + commentId + ' .wpd-comment-text').replaceWith(' ' + r.data.message);
                        $('#wpdiscuz-readmore-' + uniqueId).remove();
                    } else {
                        console.log(r.data);
                    }
                    runCallbacks(r);
                } else {
                    console.log(r);
                }
                $('#wpdiscuz-loading-bar').fadeOut(250);
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
                $('#wpdiscuz-loading-bar').fadeOut(250);
            });
    });
//============================== /READ MORE ============================== //
//============================== FUNCTIONS ============================== //

    function cloneSecondaryForm(field) {
        var uniqueId = getUniqueID(field, 0);
        if (!uniqueId) {
            return;
        }
        $('#wpdiscuz_form_anchor-' + uniqueId).before(replaceUniqueId(uniqueId));
        var secondaryFormWrapper = $('#wpd-secondary-form-wrapper-' + uniqueId);
        if (!isUserLoggedIn) {
            var commentAuthorCookies = {
                comment_author: Cookies.get('comment_author_' + wpdiscuzCookiehash),
                comment_author_email: Cookies.get('comment_author_email_' + wpdiscuzCookiehash),
                comment_author_url: Cookies.get('comment_author_url_' + wpdiscuzCookiehash)
            };
            setCookieInForm(commentAuthorCookies);
        }
        if (wpdiscuzLoadRichEditor) {
            setTimeout(function () {
                wpDiscuzEditor.createEditor('#wpd-editor-' + uniqueId).focus();
                wpdRestoreDraft(uniqueId);
            }, enableDropAnimation);
        } else {
            setTimeout(function () {
                $('#wc-textarea-' + uniqueId).trigger('focus');
                wpdRestoreDraft(uniqueId);
            }, enableDropAnimation);
        }
        secondaryFormWrapper.slideToggle(enableDropAnimation, function () {
            field.addClass('wpdiscuz-clonned');
        });
    }

    function replaceUniqueId(uniqueId) {
        var secondaryFormTemplate = $('#wpdiscuz_hidden_secondary_form');
        // Anti-spam plugins change hidden fields with JavaScript once the page loads, such as
        // clearing a honeypot or counting a timer. html() serializes attributes, not those live
        // values, so write them back first; otherwise every reply form is built with the values
        // the page was served with and its comment is rejected as spam.
        $('input', secondaryFormTemplate).not(':checkbox, :radio, :file').each(function () {
            this.setAttribute('value', this.value);
        });
        var secondaryForm = secondaryFormTemplate.html();
        return secondaryForm.replace(/wpdiscuzuniqueid/g, uniqueId);
    }

//============================== COMMENT DRAFTS ============================== //
    /**
     * Comment text is kept in session storage while it is being written, so
     * that sorting, filtering, a reload or a stray back button do not throw it
     * away. Session storage rather than local storage: a draft belongs to the
     * tab it was written in and goes away with it, which keeps drafts off
     * shared computers and keeps them from ever going stale.
     *
     * Text only. Names, e-mail addresses and the other author fields stay out
     * of storage, and edit forms are left alone because their content belongs
     * to a comment that is already published.
     *
     * Sites that would rather not store anything can set storeCommentDrafts to
     * 0 through the wpdiscuz_js_options filter.
     */
    var wpdDraftsEnabled = (function () {
        if (typeof wpdiscuzAjaxObj.storeCommentDrafts !== 'undefined' && !parseInt(wpdiscuzAjaxObj.storeCommentDrafts, 10)) {
            return false;
        }
        try {
            // Storage can exist and still throw, as in Safari's private mode.
            window.sessionStorage.setItem('wpd-draft-probe', '1');
            window.sessionStorage.removeItem('wpd-draft-probe');
            return true;
        } catch (e) {
            return false;
        }
    })();

    var wpdDraftTimers = {};

    function wpdDraftKey(uniqueId) {
        var blogId = parseInt(wpdiscuzAjaxObj.wc_blog_id, 10) || 1;
        return 'wpd-draft-' + blogId + '-' + wpdiscuzPostId + '-' + uniqueId;
    }

    /**
     * Unique id of the form a field belongs to, or an empty string for the edit
     * forms and anything else that is not a comment form.
     */
    function wpdDraftUniqueId(field) {
        var form = field.closest('.wpd-form'),
            uniqueId = $('.wpdiscuz_unique_id', form).val();
        return uniqueId && uniqueId.indexOf('edit_') !== 0 ? uniqueId : '';
    }

    /**
     * The text a form currently holds, or null when that form is no longer on
     * the page. The two have to stay apart: an empty form means the draft is
     * finished with and can go, whereas a form that is gone says nothing about
     * what the visitor wanted and must not be read as an instruction to throw
     * anything away.
     */
    function wpdReadFormText(uniqueId) {
        if (wpdiscuzLoadRichEditor) {
            var editor = wpDiscuzEditor.getEditor('#wpd-editor-' + uniqueId);
            if (!editor || !document.body.contains(editor.root)) {
                return null;
            }
            // Read the markup, not the editor's model. This runs on the input
            // event, and the model is only brought up to date when the editor's
            // own observer next runs, so asking it here can answer for the
            // keystroke before last, or for none at all on the first one.
            var root = $(editor.root);
            return $.trim(root.text()).length || $('img', root).length ? editor.root.innerHTML : '';
        }
        var textarea = $('#wc-textarea-' + uniqueId);
        return textarea.length ? $.trim(textarea.val() || '') : null;
    }

    function wpdWriteDraft(uniqueId, text) {
        if (!wpdDraftsEnabled || !uniqueId) {
            return;
        }
        try {
            if (text) {
                window.sessionStorage.setItem(wpdDraftKey(uniqueId), text);
            } else {
                window.sessionStorage.removeItem(wpdDraftKey(uniqueId));
            }
        } catch (e) {
            // Out of quota or storage denied mid-session. The draft simply is
            // not kept; nothing on the page depends on it having worked.
        }
    }

    /**
     * Writes out what was captured while the visitor was typing. The text is
     * taken at keystroke time rather than read back when the timer fires, so a
     * form that disappears inside the debounce window, to a sort or a filter,
     * cannot cost the visitor the keystrokes the timer was holding.
     */
    function wpdFlushDraft(uniqueId) {
        var pending = wpdDraftTimers[uniqueId];
        if (!pending) {
            return;
        }
        clearTimeout(pending.timer);
        delete wpdDraftTimers[uniqueId];
        wpdWriteDraft(uniqueId, pending.text);
    }

    function wpdDropPendingDraft(uniqueId) {
        if (wpdDraftTimers[uniqueId]) {
            clearTimeout(wpdDraftTimers[uniqueId].timer);
            delete wpdDraftTimers[uniqueId];
        }
    }

    function wpdClearDraft(uniqueId) {
        if (!wpdDraftsEnabled || !uniqueId) {
            return;
        }
        wpdDropPendingDraft(uniqueId);
        wpdWriteDraft(uniqueId, '');
    }

    /**
     * Puts a stored draft back into a form that has just been opened. A form
     * the visitor has already typed into is never overwritten.
     */
    function wpdRestoreDraft(uniqueId) {
        if (!wpdDraftsEnabled || !uniqueId || wpdReadFormText(uniqueId)) {
            return;
        }
        var draft;
        try {
            draft = window.sessionStorage.getItem(wpdDraftKey(uniqueId));
        } catch (e) {
            return;
        }
        if (!draft) {
            return;
        }
        var editor = wpdiscuzLoadRichEditor ? wpDiscuzEditor.getEditor('#wpd-editor-' + uniqueId) : null;
        if (editor) {
            editor.clipboard.dangerouslyPasteHTML(0, draft);
            editor.update();
            editor.setSelection(editor.getLength(), 0);
        } else {
            var textarea = $('#wc-textarea-' + uniqueId);
            if (!textarea.length) {
                return;
            }
            textarea.val(draft);
            setTextareaCharCount(textarea);
        }
        $(document.body).trigger('wpdiscuz_draft_restored', [uniqueId, draft]);
    }

    if (wpdDraftsEnabled) {
        $('body').on('input', '#wpdcom .ql-editor, #wpdcom textarea.wc_comment', function () {
            var uniqueId = wpdDraftUniqueId($(this)),
                text;
            if (!uniqueId) {
                return;
            }
            text = wpdReadFormText(uniqueId);
            if (text === null) {
                return;
            }
            wpdDropPendingDraft(uniqueId);
            wpdDraftTimers[uniqueId] = {
                text: text,
                timer: setTimeout(function () {
                    wpdFlushDraft(uniqueId);
                }, 400)
            };
        });

        // Write out whatever the debounce has not got to yet.
        window.addEventListener('beforeunload', function () {
            for (var uniqueId in wpdDraftTimers) {
                if (wpdDraftTimers.hasOwnProperty(uniqueId)) {
                    wpdFlushDraft(uniqueId);
                }
            }
        });

        // The main form is on the page from the start, so it is filled here
        // rather than when a form is opened. Reply forms are filled by
        // cloneSecondaryForm().
        if ($('#wpd-editor-0_0, #wc-textarea-0_0').length) {
            wpdRestoreDraft('0_0');
        }
    }
//============================== /COMMENT DRAFTS ============================== //

    /**
     * Drops the rich editor instances living inside the given nodes, right
     * before those nodes leave the document. wpDiscuzEditor keeps its editors
     * in a registry keyed by comment unique id, so an instance left pointing at
     * removed markup makes the next form opened for that comment come up empty.
     */
    function wpdReleaseEditors($nodes) {
        if (!wpdiscuzLoadRichEditor || !$nodes || !$nodes.length) {
            return;
        }
        $nodes.each(function () {
            wpDiscuzEditor.removeEditorsIn(this);
        });
    }

    /**
     * Removes comment markup from the list without leaving stale editors behind.
     */
    function wpdRemoveComments($nodes) {
        wpdReleaseEditors($nodes);
        $nodes.remove();
    }

    /**
     * Returns the nodes matching the selector inside the given set, the set
     * itself included when it matches.
     */
    function wpdFindIn($nodes, selector) {
        return $nodes.filter(selector).add($nodes.find(selector));
    }

    /**
     * Appends a freshly loaded batch to the list, reconciling it with the
     * threads pinned to the top of the list for a #comment-N link or for the
     * single/hottest comment options.
     *
     * A pinned thread is rendered outside the pagination order, so its root
     * eventually arrives again inside a normal batch and one of the two copies
     * has to go. Until that happens the pinned copy has to stay: dropping it on
     * every batch made the comment the visitor followed a link to disappear
     * from the page, and took any reply or edit form they had already typed
     * into along with it.
     */
    function wpdInsertLoadedComments(commentList) {
        var pinnedThreads = $('.wpd-thread-list').children('.wpdiscuz_single').get();
        $('.wpdiscuz-comment-pagination').before(commentList);
        for (var i = 0; i < pinnedThreads.length; i++) {
            wpdMergePinnedThread(pinnedThreads[i]);
        }
    }

    /**
     * Decides what happens to one pinned thread now that a new batch is in the
     * list. Three outcomes:
     *  - the batch does not carry this thread, so it is left alone;
     *  - the batch carries it and every form holding unsaved text has somewhere
     *    to land, so the forms move over and the pinned copy goes;
     *  - the batch carries it but some form holding unsaved text has nowhere to
     *    land, because the comment it belongs to was trashed or unapproved in
     *    the meantime. The pinned copy is kept and the batch's copy dropped
     *    instead, so that nothing is lost and the thread is still shown once.
     */
    function wpdMergePinnedThread(pinnedThread) {
        var loadedThread = $('[id="' + pinnedThread.id + '"]').not(pinnedThread);
        if (!loadedThread.length) {
            return;
        }
        var openForms = wpdCollectOpenForms(pinnedThread, loadedThread);
        if (wpdHasHomelessContent(openForms)) {
            wpdRemoveComments(loadedThread);
            return;
        }
        var movedForm = openForms.length ? openForms[0].form.get(0) : null,
            anchor = movedForm ? movedForm : pinnedThread,
            position = wpdSnapshotPosition(anchor),
            focus = wpdSaveFormFocus(openForms);
        wpdCarryHighlight(pinnedThread, loadedThread);
        for (var i = 0; i < openForms.length; i++) {
            wpdMoveOpenForm(openForms[i]);
        }
        wpdRemoveComments($(pinnedThread));
        wpdKeepScrollPosition(movedForm ? movedForm : loadedThread.get(0), position);
        wpdRestoreFormFocus(focus);
    }

    /**
     * Finds the reply and edit forms open inside a pinned thread, each with the
     * place it would move to in the copy that arrived with the new batch.
     */
    function wpdCollectOpenForms(pinnedThread, loadedThread) {
        var openForms = [];
        // The <form> inside a reply wrapper repeats the wrapper class, so the
        // wrapper is matched by its id to keep the two from being torn apart.
        $('[id^="wpd-secondary-form-wrapper-"], .wpdiscuz-edit-form-wrap', pinnedThread).each(function () {
            var form = $(this),
                isEdit = form.hasClass('wpdiscuz-edit-form-wrap'),
                uniqueId = getUniqueID(form, 0),
                host = wpdFindIn(loadedThread, '[id="wpd-comm-' + uniqueId + '"]'),
                commentText = host.children('.wpd-comment-wrap').find('.wpd-comment-right .wpd-comment-text').first(),
                formAnchor = host.children('[id="wpdiscuz_form_anchor-' + uniqueId + '"]');
            openForms.push({
                uniqueId: uniqueId,
                form: form,
                host: host,
                isEdit: isEdit,
                target: isEdit ? commentText : formAnchor,
                hasContent: wpdFormHasContent(form)
            });
        });
        return openForms;
    }

    /**
     * Tells whether any form holds text that has nowhere to go.
     */
    function wpdHasHomelessContent(openForms) {
        for (var i = 0; i < openForms.length; i++) {
            if (openForms[i].hasContent && !openForms[i].target.length) {
                return true;
            }
        }
        return false;
    }

    /**
     * Tells whether a form holds work the visitor would notice losing. Add-ons
     * that put content of their own in the form, such as uploads, stickers or
     * recordings, can report it by setting state.hasContent to true on the
     * wpdiscuz_form_has_content event.
     *
     * Add-ons can only ever add to what is found here, never take away: a
     * handler that answered "no" for a form the visitor had typed into would
     * hand back exactly the data loss this is here to prevent. The flag latches
     * for the same reason, so that an add-on which has nothing to report cannot
     * put out the one raised by an add-on that has.
     */
    function wpdFormHasContent(form) {
        var editor = $('.ql-editor', form),
            hasContent,
            flagged = false,
            state = {};
        if (editor.length) {
            hasContent = $.trim(editor.text()).length > 0 || $('img', editor).length > 0;
        } else {
            hasContent = $.trim($('.wc_comment', form).val() || '').length > 0;
        }
        Object.defineProperty(state, 'hasContent', {
            enumerable: true,
            get: function () {
                return flagged;
            },
            set: function (value) {
                flagged = flagged || value === true;
            }
        });
        $(document.body).trigger('wpdiscuz_form_has_content', [form, state, hasContent]);
        return hasContent || flagged;
    }

    /**
     * Moves one open form onto the comment that replaces its current host. The
     * form node itself travels, so the rich editor instance bound to it, the
     * author fields, the custom fields and anything an add-on put inside all
     * come along untouched.
     */
    function wpdMoveOpenForm(openForm) {
        if (!openForm.target.length) {
            return;
        }
        if (openForm.isEdit) {
            openForm.target.replaceWith(openForm.form);
            openForm.host.children('.wpd-comment-wrap').find('.wpd-comment-right .wpd_editable_comment').hide();
            openForm.host.children('.wpd-comment-wrap').find('.wpd-comment-last-edited').hide();
        } else {
            openForm.target.before(openForm.form);
            openForm.host.children('.wpd-comment-wrap').find('.wpd-reply-button').addClass('wpdiscuz-clonned');
        }
    }

    /**
     * Keeps the "this is the comment you followed a link to" highlight on the
     * copy that survives, so the visitor does not lose their place.
     */
    function wpdCarryHighlight(pinnedThread, loadedThread) {
        $(pinnedThread).find('.wpd-new-loaded-comment').addBack('.wpd-new-loaded-comment').each(function () {
            wpdFindIn(loadedThread, '[id="' + this.id + '"]').addClass('wpd-new-loaded-comment');
        });
    }

    /**
     * Records where the caret is before the forms are moved. Moving a rich
     * editor or a textarea in the document blurs it and drops the selection,
     * which is very noticeable when infinite scroll pulls in a batch while the
     * visitor is still typing.
     */
    function wpdSaveFormFocus(openForms) {
        for (var i = 0; i < openForms.length; i++) {
            var form = openForms[i].form.get(0),
                active = document.activeElement,
                editorId,
                editor;
            if (!active || (active !== form && !$.contains(form, active))) {
                continue;
            }
            editorId = openForms[i].isEdit ? '#wpd-editor-edit_' + openForms[i].uniqueId : '#wpd-editor-' + openForms[i].uniqueId;
            editor = wpdiscuzLoadRichEditor ? wpDiscuzEditor.getEditor(editorId) : null;
            if (editor) {
                return {editor: editor, range: editor.getSelection()};
            }
            return {
                element: active,
                start: typeof active.selectionStart === 'number' ? active.selectionStart : null,
                end: active.selectionEnd
            };
        }
        return null;
    }

    function wpdRestoreFormFocus(focus) {
        if (!focus) {
            return;
        }
        if (focus.editor) {
            focus.editor.focus();
            if (focus.range) {
                focus.editor.setSelection(focus.range.index, focus.range.length);
            }
        } else if (focus.element) {
            focus.element.focus();
            if (focus.start !== null) {
                focus.element.setSelectionRange(focus.start, focus.end);
            }
        }
    }

    function wpdSnapshotPosition(element) {
        var rect = element.getBoundingClientRect();
        return {
            top: rect.top,
            visible: rect.top < $(window).height() && rect.bottom > 0
        };
    }

    /**
     * Holds a thread the visitor is looking at still in the viewport. Without
     * this the page jumps by however far the thread travelled from the top of
     * the list down to its real place in the batch. Threads that were off
     * screen are left alone, otherwise clicking load more at the bottom of the
     * page would drag the visitor along with them.
     */
    function wpdKeepScrollPosition(element, position) {
        if (!element || !position.visible) {
            return;
        }
        var delta = element.getBoundingClientRect().top - position.top;
        if (!delta) {
            return;
        }
        unsetHtmlAndBodyScrollBehaviors();
        window.scrollBy(0, delta);
        restoreHtmlAndBodyScrollBehaviors();
    }

    function getUniqueID(field, isMain) {
        var fieldID = '';
        if (isMain) {
            fieldID = field.parents('.wpd-main-form-wrapper').attr('id');
        } else {
            fieldID = field.parents('.wpd-comment').attr('id');
        }
        fieldID = fieldID ? fieldID.substring(fieldID.lastIndexOf('-') + 1) : '';
        // A unique id is always "<comment id>_<parent id>". Anything else comes from markup
        // that is not wpDiscuz's own, such as a stored comment with a crafted id, and must
        // never reach the selectors and the reply form template that are built from it.
        return /^\d+_\d+$/.test(fieldID) ? fieldID : '';
    }

    function getCommentID(uniqueID) {
        return uniqueID.substring(0, uniqueID.indexOf('_'));
    }

    function getLastParentID() {
        return $('.wpd-load-more-submit').attr("data-lastparentid");
    }

    function setLastParentID(lastParentID) {
        $('.wpd-load-more-submit').attr("data-lastparentid", lastParentID);
        if (commentListLoadType !== 2) {
            $('.wpdiscuz-comment-pagination').show();
        }
    }

    function getCommentDepth(field) {
        var fieldClasses = field.attr('class');
        var classesArray = fieldClasses.split(' ');
        var depth = '';
        $.each(classesArray, function (index, value) {
            if ('wpd_comment_level' === getParentDepth(value, false)) {
                depth = getParentDepth(value, true);
            }
        });
        return parseInt(depth, 10) + 1;
    }

    function getParentDepth(depthValue, isNumberPart) {
        var depth = '';
        if (isNumberPart) {
            depth = depthValue.substring(depthValue.indexOf('-') + 1);
        } else {
            depth = depthValue.substring(0, depthValue.indexOf('-'));
        }
        return depth;
    }

    function addCommentToTree(parentId, comment) {
        if (parentId == 0) {
            addCommentsAfterSticky(comment);
        } else {
            var parentUniqueId = getUniqueID($('#comment-' + parentId), 0);
            $('#wpdiscuz_form_anchor-' + parentUniqueId).after(comment);
        }
    }

    function getVisibleCommentIds() {
        var visibleCommentIds = [];
        $('.wpd-comment-right').each(function () {
            visibleCommentIds.push(getCommentID(getUniqueID($(this), 0)));
        });
        return visibleCommentIds.join(',');
    }

    function loginButtonsClone() {
        if ($('.wc_social_plugin_wrapper .wp-social-login-provider-list').length) {
            $('.wc_social_plugin_wrapper .wp-social-login-provider-list').clone().prependTo('#wpdiscuz_hidden_secondary_form > .wpd-form-wrapper >  .wpd-secondary-forms-social-content');
        } else if ($('.wc_social_plugin_wrapper .the_champ_login_container').length) {
            $('.wc_social_plugin_wrapper .the_champ_login_container').clone().prependTo('#wpdiscuz_hidden_secondary_form > .wpd-form-wrapper >  .wpd-secondary-forms-social-content');
        } else if ($('.wc_social_plugin_wrapper .social_connect_form').length) {
            $('.wc_social_plugin_wrapper .social_connect_form').clone().prependTo('#wpdiscuz_hidden_secondary_form > .wpd-form-wrapper >  .wpd-secondary-forms-social-content');
        } else if ($('.wc_social_plugin_wrapper .oneall_social_login_providers').length) {
            $('.wc_social_plugin_wrapper .oneall_social_login .oneall_social_login_providers').clone().prependTo('#wpdiscuz_hidden_secondary_form > .wpd-form-wrapper >  .wpd-secondary-forms-social-content');
        }
    }

    function wpdiscuzReset() {
        $('.wpdiscuz_reset').val("");
    }

    function wpdValidateFieldRequired(form, editorId) {
        var fieldsGroup = form.find('.wpd-required-group');
        if (wpdiscuzLoadRichEditor) {
            form.find('.wc_comment').val($(editorId + '>.ql-editor').html());
        }
        wpdSanitizeCommentText(form);
        $.each(fieldsGroup, function () {
            $('input', this).prop('required', false);
            var checkedFields = $('input:checked', this);
            if (checkedFields.length === 0) {
                $('input', $(this)).prop('required', true);
            } else {
                $('.wpd-field-invalid', this).remove();
            }
        });
    }

    function wpdSanitizeCommentText(form) {
        if (form.attr('id') == 'wpdiscuz-subscribe-form') {
            return;
        }
        var textarea = form.find('.wc_comment');
        var commentText = textarea.val().trim();
        var replacedText = commentText.replace(/<p><br><\/p>/g, "\n").replace(/<p>(.*?)<\/p>/g, "$1\n");
        replacedText = replacedText.replace(/<img src=["|']https\:\/\/s\.w\.org\/images\/core\/emoji\/([^"|']+)["|'](.*?)alt=["|']([^"|']+)["|'](.*?)[^>]*>/g, " $3 ");
        replacedText = replacedText.replace(/<img[^>]+alt=["|']([^"|']+)["|'][^>]+src=["|']https\:\/\/s\.w\.org\/images\/core\/emoji\/([^"|']+)["|'][^>]?>/g, " $1 ");
        replacedText = replacedText.replace(/<img\s+([^>]*)class=["|']wpdem\-sticker["|'](.*?)alt=["|']([^"|']+)["|'](.*?)[^>]*>/g, " $3 ");
        replacedText = replacedText.replace(/<img\s+([^>]*)src=["|']([^"|']+)["|'](.*?)[^>]*>/g, " $2 ");
        textarea.val(replacedText);
    }

    function unsetHtmlAndBodyScrollBehaviors() {
        $('html, body').css('scroll-behavior', 'unset');
    }

    function restoreHtmlAndBodyScrollBehaviors() {
        $('html').css('scroll-behavior', htmlScrollBehavior);
        $('body').css('scroll-behavior', bodyScrollBehavior);
    }

    $('body').on('change', '.wpd-required-group', function () {
        if ($('input:checked', this).length !== 0) {
            $('input', $(this)).prop('required', false);
        } else {
            $('input', $(this)).prop('required', true);
        }
    });

    /* SPOILER */
    $('body').on('click', '.wpdiscuz-spoiler', function () {
        $(this).next().slideToggle();
        if ($(this).hasClass('wpdiscuz-spoiler-closed')) {
            $(this).parents('.wpdiscuz-spoiler-wrap').find('.fa-plus').removeClass('fa-plus').addClass('fa-minus');
        } else {
            $(this).parents('.wpdiscuz-spoiler-wrap').find('.fa-minus').removeClass('fa-minus').addClass('fa-plus');
        }
        $(this).toggleClass('wpdiscuz-spoiler-closed');
    });

    function wpdiscuzShowReplies(uniqueId, btn) {
        var commentId = getCommentID(uniqueId);
        var data = new FormData();
        data.append('action', 'wpdShowReplies');
        data.append('commentId', commentId);
        getAjaxObj(isNativeAjaxEnabled, true, data)
            .done(function (r) {
                btn.addClass('wpd_not_clicked');
                if (typeof r === 'object') {
                    if (r.success) {
                        var thread = $('#wpd-comm-' + uniqueId);
                        wpdReleaseEditors(thread);
                        thread.replaceWith(r.data.comment_list);
                        $('#wpd-comm-' + uniqueId + ' .wpd-toggle .fas').removeClass('fa-chevron-down').addClass('fa-chevron-up');
                        $('#wpd-comm-' + uniqueId + ' .wpd-toggle .wpd-view-replies .wpd-view-replies-text').text(wpdiscuzAjaxObj.wc_hide_replies_text);
                        $('#wpd-comm-' + uniqueId + ' .wpd-toggle').attr('wpd-tooltip', wpdiscuzAjaxObj.wc_hide_replies_text);

                        runCallbacks(r);
                    }
                }
                $('#wpdiscuz-loading-bar').fadeOut(250);
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
                btn.addClass('wpd_not_clicked');
                $('#wpdiscuz-loading-bar').fadeOut(250);
            });
    }

    $('body').on('click', '.wpd-tools', function () {
        var sibling = $('.wpd-tools-actions', $(this));
        if (!sibling.is(':visible') && $(this).parents('.wpd-comment-right').attr('id') === $('[id^=comment-]', '#wpdcom').last().attr('id')) {
            $('#comments').css({paddingBottom: '160px'});
        }
        sibling.css({display: sibling.is(':visible') ? 'none' : 'flex'});
    });
    $('body').on('mouseleave', '.wpd-comment-right', function () {
        $(this).find('.wpd-tools-actions').hide();
        $('#comments').css({paddingBottom: '0'});
    });

    $('body').on('click', '.wpd_stick_btn', function () {
        var uniqueId = getUniqueID($(this), 0);
        var commentId = getCommentID(uniqueId);
        var data = new FormData();
        data.append('action', 'wpdStickComment');
        data.append('commentId', commentId);
        getAjaxObj(isNativeAjaxEnabled, true, data)
            .done(function (r) {
                if (typeof r === 'object') {
                    if (r.success) {
                        location.reload(true);
                    }
                }
                $('#wpdiscuz-loading-bar').fadeOut(250);
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
                $('#wpdiscuz-loading-bar').fadeOut(250);
            });
    });

    $('body').on('click', '.wpd_close_btn', function () {
        var uniqueId = getUniqueID($(this), 0);
        var commentId = getCommentID(uniqueId);
        var data = new FormData();
        data.append('action', 'wpdCloseThread');
        data.append('commentId', commentId);
        getAjaxObj(isNativeAjaxEnabled, true, data)
            .done(function (r) {
                if (typeof r === 'object') {
                    if (r.success) {
                        location.reload(true);
                    }
                }
                $('#wpdiscuz-loading-bar').fadeOut(250);
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
                $('#wpdiscuz-loading-bar').fadeOut(250);
            });
    });


    $('body').on('click', '.wpd-filter.wpd_not_clicked[data-filter-type]', function () {
        const btn = $(this);
        const type = btn.attr('data-filter-type');
        wpdiscuzAjaxObj.resetActiveFilters(btn);

        btn.toggleClass('wpdf-active wpd_not_clicked');
        const icon = btn.find('i');
        const iconHasClassFas = icon.hasClass('fas');
        const iconClasses = icon.attr('class').match(/fa-[\w-]+/g) || [];
        iconClasses.forEach(className => {
            icon.removeClass(className);
        })
        $(icon).addClass('fa-pulse fa-spinner');
        if (!iconHasClassFas) {
            $(icon).addClass('fas');
        }
        wpdiscuzLoadCount = 1;

        const data = new FormData();
        data.append('action', 'wpdLoadMoreComments');
        data.append('lastParentId', 0);
        data.append('offset', 0);
        data.append('wpdType', btn.hasClass('wpdf-active') ? type : '');
        data.append('isFirstLoad', 1);

        const sorting = $('.wpdiscuz-sort-button-active').attr('data-sorting');
        if (sorting) {
            data.append('sorting', sorting);
        }

        const btnIsActive = btn.hasClass('wpdf-active');

        getAjaxObj(isNativeAjaxEnabled, false, data).done(function (r) {
            if (typeof r === 'object' && r.success) {
                $('.wpd-load-comments').remove();
                wpdRemoveComments($('.wpd-comment'));
                $('.wpd-thread-list').prepend(r.data.comment_list);
                setLoadMoreVisibility(r);
                loadLastCommentId = r.data.loadLastCommentId;
                $('.wpd-load-more-submit').blur();
                runCallbacks(r);
                $(document.body).trigger('wpdiscuz_filtering_success', [btn, type, btnIsActive]);
            } else {
                $(document.body).trigger('wpdiscuz_filtering_fail', [btn, type, btnIsActive]);
            }
        }).fail(function (jqXHR, textStatus, errorThrown) {
            console.log(errorThrown);
        }).always(function () {
            $('#wpdiscuz-loading-bar').fadeOut(250);
            btn.addClass('wpd_not_clicked')
            icon.removeClass('fa-pulse fa-spinner');
            icon.addClass(iconClasses.join(' '));
            if (!iconHasClassFas) {
                icon.removeClass('fas');
            }
            $(document.body).trigger('wpdiscuz_filtering_done', [btn, type, btnIsActive]);
        });
    });

    $('body').on('wpdiscuz_filtering_success', function (e, btn, type, isActive) {

        if (type !== 'inline') {
            if (isActive) {
                $('.wpd-inline-filter-cta').remove();
            }
            return;
        }
        if (isActive) {
            buildInlineFilterCta(btn);
        } else {
            $('.wpd-inline-filter-cta').remove();
        }


    })

    function buildInlineFilterCta(btn) {
        const data = new FormData();
        data.append('action', 'wpdGetInlineFilterCta');

        getAjaxObj(isNativeAjaxEnabled, false, data).done(function (response) {
            if (typeof response !== 'object' || !response.success || !response.data.html) {
                return;
            }
            $('.wpd-filter-container').empty().append($(response.data.html)).removeClass('wpdiscuz-hidden');
        });

    }

    $('body').on('wpdiscuz_filtering_done', function (e, btn, type, isActive) {
        if ($('.wpd-filter.wpdf-active').length === 0) {
            $('.wpd-filter-container').addClass('wpdiscuz-hidden').empty();
        } else if ($('.wpd-filter-container').children().length) {
            $('.wpd-filter-container').removeClass('wpdiscuz-hidden');
        }
    })

    wpdiscuzAjaxObj.resetActiveFilters = function (currentItem) {
        var $active = $('.wpd-filter.wpdf-active');
        if (currentItem) {
            $active = $active.not(currentItem);
        }
        $active.removeClass('wpdf-active');
    };


    $('body').on('click', '.wpd-filter-view-all', function () {
        $('.wpdf-inline.wpdf-active.wpd_not_clicked').trigger('click');
    });

    function addAgreementInCookie(wcForm) {
        $('.wpd-agreement-checkbox', wcForm).each(function () {
            if ($(this).hasClass('wpd_agreement_hide') && isCookiesEnabled && $(this).prop('checked')) {
                Cookies.set($(this).attr('name') + '_' + wpdiscuzCookiehash, 1, {expires: 30, path: '/'});
                $('input[name=' + $(this).attr('name') + ']').each(function () {
                    wpdiscuzAgreementFields.push($(this));
                });
            }
        });
    }

    function deleteAgreementFields() {
        if (wpdiscuzAgreementFields.length) {
            wpdiscuzAgreementFields.forEach(function (item) {
                item.parents('.wpd-field-checkbox').remove();
            });
            wpdiscuzAgreementFields = [];
        }
    }

    $('body').on('click', '.wpd-follow-link.wpd_not_clicked', function () {
        var btn = $(this);
        btn.removeClass('wpd_not_clicked');
        $('.fas', btn).addClass('fa-pulse fa-spinner');
        var uniqueId = getUniqueID(btn, 0);
        var commentId = getCommentID(uniqueId);
        var data = new FormData();
        data.append('action', 'wpdFollowUser');
        data.append('commentId', commentId);
        getAjaxObj(isNativeAjaxEnabled, true, data)
            .done(function (r) {
                btn.addClass('wpd_not_clicked');
                if (typeof r === 'object') {
                    if (r.success) {
                        wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj[r.data.code], r.data.code, btn), 'success');
                        btn.removeClass('wpd-follow-active');
                        if (r.data.followTip) {
                            btn.attr('wpd-tooltip', r.data.followTip)
                        }
                        if (r.data.followClass) {
                            btn.addClass(r.data.followClass);
                        }
                        runCallbacks(r);
                    } else {
                        wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj[r.data], r.data, btn), 'error');
                    }
                } else {
                    console.log(r);
                }
                $('.fas', btn).removeClass('fa-pulse fa-spinner');
                $('#wpdiscuz-loading-bar').fadeOut(250);
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
                $('.fas', btn).removeClass('fa-pulse fa-spinner');
                $('#wpdiscuz-loading-bar').fadeOut(250);
            });
    });

    function addCommentsAfterSticky(comment) {
        if ($('.wpd-sticky-comment').last()[0]) {
            $(comment).insertAfter($('.wpd-sticky-comment').last()[0]);
        } else {
            $('.wpd-thread-list').prepend(comment);
        }
    }

    function showHideNotificationType(current) {
        if (current) {
            if (!current.prop('required')) {
                if (current.val()) {
                    current.parents('form').find('[name=wpdiscuz_notification_type]').parent().css('display', 'inline-block');
                } else {
                    current.parents('form').find('[name=wpdiscuz_notification_type]').parent().css('display', 'none');
                }
            }
        } else {
            $.each($('.wc_email'), function (i, val) {
                var obj = $(val);
                if (!obj.prop('required')) {
                    if (obj.val()) {
                        obj.parents('form').find('[name=wpdiscuz_notification_type]').parent().css('display', 'inline-block');
                    } else {
                        obj.parents('form').find('[name=wpdiscuz_notification_type]').parent().css('display', 'none');
                    }
                }
            });
        }
    }

    showHideNotificationType();

    $('body').on('keyup', '.wc_email', function () {
        showHideNotificationType($(this));
    });

//========================= BUBBLE =====================//
    if (bubbleEnabled && $('#wpdcom').length) {
        $('#wpd-bubble-wrapper').hover(function () {
            $(this).addClass('wpd-bubble-hover');
        }, function () {
            $(this).removeClass('wpd-bubble-hover');
        });
        if (bubbleHintTimeout && !Cookies.get(wpdiscuzAjaxObj.cookieHideBubbleHint)) {
            setTimeout(function () {
                $('#wpd-bubble-wrapper').addClass('wpd-bubble-hover');
                const ckePath = wpdiscuzAjaxObj.bubbleHintShowOnce ? '/' : location.href;
                const ckeExpires = wpdiscuzAjaxObj.bubbleHintCookieExpires ? parseInt(wpdiscuzAjaxObj.bubbleHintCookieExpires, 10) : '';
                Cookies.set(wpdiscuzAjaxObj.cookieHideBubbleHint, '1', {expires: parseInt(wpdiscuzAjaxObj.bubbleHintCookieExpires, 10), path: ckePath});
                setTimeout(function () {
                    $('#wpd-bubble-wrapper').removeClass('wpd-bubble-hover');
                }, bubbleHintHideTimeout * 1000);
            }, bubbleHintTimeout * 1000);
        }
        if ('content_left' === bubbleLocation) {
            if ($('.entry-content').length) {
                var left = Math.min($('.entry-content').offset().left, $('#wpdcom').offset().left) - 120;
                var bubbleLeft = left > 25 ? left : 25;
                $('#wpd-bubble-wrapper').css({left: bubbleLeft + 'px'});
                $('#wpd-bubble-wrapper').addClass('wpd-left-content');
            } else if ($('.post-entry').length) {
                var left = Math.min($('.post-entry').offset().left, $('#wpdcom').offset().left) - 120;
                var bubbleLeft = left > 25 ? left : 25;
                $('#wpd-bubble-wrapper').css({left: bubbleLeft + 'px'});
                $('#wpd-bubble-wrapper').addClass('wpd-left-content');
            } else if ($('.container').length) {
                var left = Math.min($('.container').offset().left, $('#wpdcom').offset().left) - 120;
                var bubbleLeft = left > 25 ? left : 25;
                $('#wpd-bubble-wrapper').css({left: bubbleLeft + 'px'});
                $('#wpd-bubble-wrapper').addClass('wpd-left-content');
            } else {
                $('#wpd-bubble-wrapper').css({left: '25px'});
                $('#wpd-bubble-wrapper').addClass('wpd-left-corner');
            }
        } else if ('left_corner' === bubbleLocation) {
            $('#wpd-bubble-wrapper').css({left: '25px'});
            $('#wpd-bubble-wrapper').addClass('wpd-left-corner');
        } else if ('right_corner' === bubbleLocation) {
            $('#wpd-bubble-wrapper').css({right: '25px'});
            $('#wpd-bubble-wrapper').addClass('wpd-right-corner');
        }

        $('#wpd-bubble-wrapper').show();

        $('body').on('click', '#wpd-bubble-add-message-close', function (e) {
            e.preventDefault();
            e.stopPropagation();
            $('#wpd-bubble-wrapper').removeClass('wpd-bubble-hover');
        });

        $('body').on('click', '#wpd-bubble', function () {
            unsetHtmlAndBodyScrollBehaviors();
            if ($('#tab-title-reviews').length) {
                $('#tab-title-reviews a').trigger('click');
            }
            $('html, body').animate({
                scrollTop: $('#wpdcom').offset().top - (scrollSize + 28)
            }, 1000, function () {
                restoreHtmlAndBodyScrollBehaviors();
                $('#wpd-bubble-wrapper').removeClass('wpd-bubble-hover');
                if (wpdiscuzLoadRichEditor) {
                    if ($('#wpd-editor-0_0').length) {
                        wpDiscuzEditor.createEditor('#wpd-editor-0_0').focus();
                    }
                } else if ($('#wc-textarea-0_0').length) {
                    $('#wc-textarea-0_0').trigger('focus');
                }
            });
        });

        $('body').on('click', '#wpd-bubble-comment-close', function (e) {
            e.preventDefault();
            $('#wpd-bubble-notification-message').hide();
            $('#wpd-bubble-wrapper').removeClass('wpd-new-comment-added');
        });

        $('body').on('click', '#wpd-bubble-comment-reply-link a', function () {
            var href = $(this).attr('href');
            setTimeout(function () {
                $('#wpd-bubble-notification-message').hide();
                $('#wpd-bubble-wrapper').removeClass('wpd-new-comment-added');
                getSingleComment(true);
                var commentId = href.match(/#comment\-(\d+)/);
                bubbleNewCommentIds = bubbleNewCommentIds.filter(function (val) {
                    return val != commentId[1];
                });
                $('#wpd-bubble-count .wpd-new-comments-count').text(bubbleNewCommentIds.length);
                if (bubbleNewCommentIds.length == 0) {
                    $('#wpd-bubble-count').removeClass('wpd-new-comments');
                }
            }, 100);
        });

        $('body').on('click', '#wpd-bubble-count', function () {
            if (bubbleNewCommentIds.length) {
                var data = new FormData();
                data.append('action', 'wpdBubbleUpdate');
                data.append('newCommentIds', bubbleNewCommentIds.join());
                getAjaxObj(isNativeAjaxEnabled, true, data)
                    .done(function (r) {
                        if (typeof r === 'object') {
                            if (r.success) {
                                r.data.message = r.data.message.filter(function (comment) {
                                    if (!$('#comment-' + comment.comment_id).length) {
                                        return comment;
                                    }
                                });
                                liveUpdateImmediately(r);
                                $('#wpd-bubble-count').removeClass('wpd-new-comments');
                                $('#wpd-bubble-count .wpd-new-comments-count').text('0');
                                bubbleNewCommentIds = [];
                                if ($('.wpd-new-loaded-comment').length) {
                                    unsetHtmlAndBodyScrollBehaviors();
                                    $('html, body').animate({
                                        scrollTop: $($('.wpd-new-loaded-comment')[0]).offset().top - (scrollSize + 28)
                                    }, 1000, restoreHtmlAndBodyScrollBehaviors);
                                }
                                runCallbacks(r);
                            }
                        }
                        $('#wpdiscuz-loading-bar').fadeOut(250);
                    })
                    .fail(function (jqXHR, textStatus, errorThrown) {
                        console.log(errorThrown);
                    });
            }
        });

    }

    function bubbleAjax() {

        if (userInteractionCheck) {
            const now = Math.ceil(Date.now() / 1000);
            const difference = (now - userInteractedAt);
            const halfTimer = Math.floor((commentListUpdateTimer / 1000) / 2);

            if (difference > halfTimer) {
                setTimeout(bubbleAjax, commentListUpdateTimer);
                console.log('You are not interacted with the website, the request has been blocked!');
                return false;
            }
        }

        $.ajax({
            type: 'GET',
            url: wpdiscuzAjaxObj.bubbleUpdateUrl,
            beforeSend: function (xhr) {
                xhr.setRequestHeader('X-WP-Nonce', wpdiscuzAjaxObj.restNonce);
            },
            data: {
                postId: wpdiscuzPostId,
                lastId: bubbleLastCommentId,
                visibleCommentIds: getVisibleCommentIds(),
            }
        }).done(function (r) {
            if (!addingComment) {
                if (typeof r === 'object') {
                    r.commentIDsToRemove.forEach(function (id) {
                        // The trailing separator matters: without it comment 12
                        // also matches the wrappers of 120, 121 and so on.
                        wpdRemoveComments($('[id^="wpd-comm-' + id + '_"]'));
                    });
                    if (r.ids.length) {
                        if (commentListUpdateType) {
                            liveUpdate();
                        }
                        r.ids = r.ids.filter(function (id) {
                            if (!$('#comment-' + id).length) {
                                return id;
                            }
                        });
                        var timeout = 5000;
                        bubbleLastCommentId = parseInt(r.ids[r.ids.length - 1], 10);
                        bubbleNewCommentIds = bubbleNewCommentIds.concat(r.ids);
                        if (bubbleShowNewCommentMessage && r.commentText) {
                            $('#wpd-bubble-author-avatar').html(r.avatar);
                            $('#wpd-bubble-author-name').html(r.authorName);
                            $('#wpd-bubble-comment-date span').html(r.commentDate);
                            $('#wpd-bubble-comment-text').html(r.commentText);
                            $('#wpd-bubble-comment-reply-link a').attr('href', r.commentLink);
                            $('#wpd-bubble-notification-message').show();
                            timeout = 10000;
                        }
                        var count = parseInt($('.wpd-new-comments-count').text(), 10);
                        count += r.ids.length;
                        $('#wpd-bubble-wrapper').removeClass('wpd-new-comment-added');
                        $('#wpd-bubble-wrapper').addClass('wpd-new-comment-added');
                        setTimeout(function () {
                            $('#wpd-bubble-notification-message').hide();
                            $('#wpd-bubble-wrapper').removeClass('wpd-new-comment-added');
                        }, timeout);
                        $('.wpd-new-comments-count').text(count);
                        $('#wpd-bubble-count').addClass('wpd-new-comments');
                    }
                    r.all_comments_count = parseInt(r.all_comments_count, 10);
                    $('#wpd-bubble-all-comments-count').replaceWith(r.all_comments_count_bubble_html);
                    if (!$('.wpd-reviews-tab').length) {
                        $('.wpd-thread-info').html(r.all_comments_count_before_threads_html);
                        $('.wpd-thread-info').attr('data-comments-count', r.all_comments_count);
                    }
                } else {
                    console.log(r);
                }
            }
            setTimeout(bubbleAjax, commentListUpdateTimer);
        }).fail(function (jqXHR, textStatus, errorThrown) {
            console.log(errorThrown);
            setTimeout(bubbleAjax, commentListUpdateTimer);
        });
    }

    if (((bubbleEnabled && bubbleLiveUpdate) || commentListUpdateType) && (isUserLoggedIn || (!isUserLoggedIn && enableGuestsLiveUpdate))) {
        setTimeout(bubbleAjax, commentListUpdateTimer);
    }
//========================= /BUBBLE =====================//
//========================= INLINE COMMENTS =====================//
    if ($('.wpd-inline-form-wrapper').length) {
        var data = new FormData();
        data.append('action', 'wpdGetInlineCommentForm');
        getAjaxObj(isNativeAjaxEnabled, false, data)
            .done(function (r) {
                if (typeof r === 'object') {
                    if (r.success) {
                        $('.wpd-inline-form-wrapper').append(r.data);
                        $.each($('[name=_wpd_inline_nonce]'), function () {
                            var id = $(this).attr('id');
                            var parentId = $(this).parents('.wpd-inline-shortcode').attr('id');
                            $(this).attr('id', id + '-' + parentId.substring(parentId.lastIndexOf('-') + 1));
                        });
                        $('.wpd-inline-opened').addClass('wpd-active');
                        $('.wpd-inline-opened').find('.wpd-inline-form-wrapper').show();
                        $('.wpd-inline-opened').find('.wpd-inline-icon').addClass('wpd-open');
                        $('.wpd-inline-opened').find('.wpd-inline-icon').removeClass('wpd-ignored');
                        fixInlineFormsPosition();
                    } else {
                        wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj[r.data]), r.data, 'error');
                    }
                } else {
                    console.log(r);
                }
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
            });
    }
    $(document).on('click', 'body', function (e) {
        if ($(e.target).hasClass('wpd-inline-form-close') || $(e.target).parents('.wpd-inline-form-close').length) {
            e.preventDefault();
            $(e.target).parents('.wpd-inline-form-wrapper').hide();
            $(e.target).parents('.wpd-inline-shortcode').removeClass('wpd-active');
            $(e.target).parents('.wpd-inline-form-wrapper').siblings('.wpd-inline-icon').removeClass('wpd-open');
        } else if (!$(e.target).hasClass('wpd-inline-form-wrapper') && !$(e.target).parents('.wpd-inline-form-wrapper').length) {
            hideInlineForms();
            var currentEl = '';
            if ($(e.target).hasClass('wpd-inline-icon')) {
                currentEl = $(e.target);
            } else if ($(e.target).parents('.wpd-inline-icon').length) {
                currentEl = $(e.target).parents('.wpd-inline-icon');
            }
            if (currentEl.length && currentEl.parents('.wpd-inline-shortcode').find('.wpd-inline-form').length) {
                currentEl.parents('.wpd-inline-shortcode').addClass('wpd-active');
                currentEl.siblings('.wpd-inline-form-wrapper').show();
                currentEl.addClass('wpd-open');
                currentEl.removeClass('wpd-ignored');
                fixInlineFormsPosition(currentEl.siblings('.wpd-inline-form-wrapper'));
            }
        }
        if ((!$(e.target).hasClass('wpd-last-inline-comments-wrapper') && !$(e.target).parents('.wpd-last-inline-comments-wrapper').length) || ($(e.target).parents('.wpd-last-inline-comments-wrapper').length && $(e.target).hasClass('wpd-load-inline-comment'))) {
            $('.wpd-last-inline-comments-wrapper').remove();
        }
    });

    /**
     * Whether a field belongs to an anti-spam plugin, told by the start of its name: the
     * antispamFieldPrefixes list that the wpdiscuz_antispam_field_prefixes filter builds.
     */
    function isAntispamField(name) {
        var prefixes = wpdiscuzAjaxObj.antispamFieldPrefixes;
        if (!name || !Array.isArray(prefixes)) {
            return false;
        }
        for (var i = 0; i < prefixes.length; i++) {
            if (name.indexOf(prefixes[i]) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Anti-spam plugins print their fields into comment forms through the comment_form
     * action and fill them in with JavaScript once the page loads. The feedback form is
     * loaded later without them, so a feedback comment is sent with the anti-spam fields
     * of the reply form template, which those scripts have already processed. Nothing
     * else printed into the comment form reaches a feedback comment.
     */
    function appendFeedbackFormAntispamFields(form, data) {
        $('input, textarea', '#wpdiscuz_hidden_secondary_form').not(':checkbox, :radio, :file, :submit, :button').each(function () {
            if (isAntispamField(this.name) && !form[0].elements.namedItem(this.name)) {
                data.append(this.name, this.value);
            }
        });
    }

    $('body').on('click', '.wpd-inline-submit.wpd_not_clicked', function (e) {
        e.preventDefault();
        var clickedButton = $(this);
        var form = $(this).parents('.wpd_inline_comm_form');
        if (form[0].checkValidity()) {
            $(this).removeClass('wpd_not_clicked');
            var data = new FormData();
            data.append('action', 'wpdAddInlineComment');
            data.append('inline_form_id', getInlineFormId(form));
            $.each($('input, textarea', form), function (i, val) {
                if (this.type === 'checkbox') {
                    if ($(this).is(':checked')) {
                        data.append($(val).attr('name'), $(val).val());
                    }
                } else {
                    data.append($(val).attr('name'), $(val).val());
                }
            });
            appendFeedbackFormAntispamFields(form, data);
            getAjaxObj(isNativeAjaxEnabled, true, data)
                .done(function (r) {
                    clickedButton.addClass('wpd_not_clicked');
                    if (typeof r === 'object') {
                        if (r.success) {
                            form[0].reset();
                            hideInlineForms();
                            var newCount = parseInt(r.data.newCount, 10);
                            var countEl = clickedButton.parents('.wpd-inline-icon-wrapper').find('.wpd-inline-icon-count');
                            countEl.text(newCount);
                            if (newCount) {
                                countEl.addClass('wpd-has-comments');
                            } else {
                                countEl.removeClass('wpd-has-comments');
                            }
                            r.data.allCommentsCountNew = parseInt(r.data.allCommentsCountNew, 10);
                            $('.wpd-thread-info').html(r.data.allCommentsCountBeforeThreadsHtml);
                            $('.wpd-thread-info').attr('data-comments-count', r.data.allCommentsCountNew);
                            $('#wpd-bubble-all-comments-count').replaceWith(r.data.allCommentsCountBubbleHtml);
                            if (r.data.message) {
                                addCommentsAfterSticky(r.data.message);
                            }
                            wpdiscuzAjaxObj.setCommentMessage(r.data.notification, 'success');
                        } else if (r.data) {
                            var errMsg = typeof r.data === 'object' && r.data.error
                                ? r.data.error
                                : wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj[r.data], r.data, clickedButton);
                            wpdiscuzAjaxObj.setCommentMessage(errMsg, 'error');
                        }
                    } else {
                        wpdiscuzAjaxObj.setCommentMessage(r, 'error');
                    }
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                })
                .fail(function (jqXHR, textStatus, errorThrown) {
                    console.log(errorThrown);
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                });
        }
    });
    $('body').on('keydown', '.wpd-form', function (e) {
        if (e.ctrlKey && e.keyCode == 13) {
            $(this).find('.wc_comm_submit').trigger('click');
        }
    });
    $('body').on('keydown', '#wpdiscuz-edit-form', function (e) {
        if (e.ctrlKey && e.keyCode == 13) {
            $(this).find('.wc_save_edited_comment').trigger('click');
        }
    });
    $('body').on('keydown', '.wpd-inline-comment-content', function (e) {
        if (e.ctrlKey && e.keyCode == 13) {
            $(this).parents('.wpd_inline_comm_form').find('.wpd-inline-submit.wpd_not_clicked').trigger('click');
        }
    });
    $('body').on('click', '.wpd-inline-icon-count.wpd-has-comments', function () {
        var clickedButton = $(this);
        var data = new FormData();
        data.append('action', 'wpdGetLastInlineComments');
        data.append('inline_form_id', getInlineFormId(clickedButton));
        getAjaxObj(isNativeAjaxEnabled, true, data)
            .done(function (r) {
                if (typeof r === 'object') {
                    if (r.success) {
                        $(r.data).insertAfter(clickedButton);
                    } else {
                        wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj[r.data], r.data, clickedButton), 'error');
                    }
                } else {
                    console.log(r);
                }
                $('#wpdiscuz-loading-bar').fadeOut(250);
            })
            .fail(function (jqXHR, textStatus, errorThrown) {
                console.log(errorThrown);
                $('#wpdiscuz-loading-bar').fadeOut(250);
            });
    });
    $('body').on('click', '.wpd-view-all-inline-comments', function (e) {
        e.preventDefault();
        $(this).parents('.wpd-last-inline-comments-wrapper').remove();
        if (!$('.wpdf-inline').hasClass('wpdf-active')) {
            $('.wpdf-inline').trigger('click');
        }
        unsetHtmlAndBodyScrollBehaviors();
        $('html, body').animate({
            scrollTop: $('.wpdf-inline').offset().top - scrollSize
        }, 1000, restoreHtmlAndBodyScrollBehaviors);
    });
    $('body').on('click', '.wpd-feedback-content-link', function (e) {
        e.preventDefault();
        var feedbackId = $(this).data('feedback-content-id');
        unsetHtmlAndBodyScrollBehaviors();
        $('html, body').animate({
            scrollTop: $('#wpd-inline-' + feedbackId).offset().top - (scrollSize + 6)
        }, 1000, function () {
            restoreHtmlAndBodyScrollBehaviors();
            $('#wpd-inline-' + feedbackId).addClass('wpd-active');
        });
    });
    if (inlineFeedbackAttractionType === 'scroll_open' || inlineFeedbackAttractionType === 'blink') {
        inlineAttraction();
        $(window).on('scroll', inlineAttraction);
    }

    function getInlineFormId(el) {
        if ($(el).hasClass('wpd-inline-shortcode')) {
            var elId = $(el).attr('id');
        } else {
            var elId = $(el).parents('.wpd-inline-shortcode').attr('id');
        }
        return elId.substring(elId.lastIndexOf('-') + 1);
    }

    function hideInlineForms() {
        $('.wpd-inline-form-wrapper').hide();
        $('.wpd-inline-shortcode').removeClass('wpd-active');
        $('.wpd-inline-icon').removeClass('wpd-open');
    }

    function inlineAttraction() {
        $.each($('.wpd-inline-shortcode:not(.wpd-inline-opened) .wpd-inline-icon'), function () {
            var el = $(this);
            var diff = el.offset().top - window.pageYOffset;
            if (el.parents('.wpd-inline-shortcode').find('.wpd-inline-form').length && diff > 0 && diff < 300) {
                if (inlineFeedbackAttractionType === 'blink') {
                    el.addClass('wpd-blink');
                    setTimeout(function () {
                        el.removeClass('wpd-blink');
                    }, 3000);
                } else {
                    el.parents('.wpd-inline-shortcode').addClass('wpd-active');
                    el.siblings('.wpd-inline-form-wrapper').show();
                    el.addClass('wpd-open');
                    fixInlineFormsPosition(el.siblings('.wpd-inline-form-wrapper'));
                }
            }
        });
    }

    function fixInlineFormsPosition(form) {
        if (form) {
            if (form.offset().left <= 10) {
                form.css('left', Math.ceil(parseInt(form.css('left'), 10) - form.offset().left + 10));
                var beforeLeft = Math.ceil(form.siblings('.wpd-inline-icon.wpd-open').offset().left - form.offset().left + 2);
                if (beforeLeft < 3) {
                    beforeLeft = 3;
                }
                document.styleSheets[0].addRule('#' + form.parents('.wpd-inline-shortcode').attr('id') + ' .wpd-inline-form-wrapper::before', 'left: ' + beforeLeft + 'px;');
            } else if (form.offset().left + form.width() > document.body.clientWidth - 10) {
                form.css('left', Math.ceil(parseInt(form.css('left'), 10) + (document.body.clientWidth - (form.offset().left + form.width())) - 10));
                var beforeLeft = Math.ceil(form.siblings('.wpd-inline-icon.wpd-open').offset().left - form.offset().left + 2);
                if (beforeLeft > form.width() - 3) {
                    beforeLeft = form.width() - 3;
                }
                document.styleSheets[0].addRule('#' + form.parents('.wpd-inline-shortcode').attr('id') + ' .wpd-inline-form-wrapper::before', 'left: ' + beforeLeft + 'px;');
            }
        } else {
            $.each($('.wpd-inline-form-wrapper:visible'), function () {
                if ($(this).offset().left <= 10) {
                    $(this).css('left', Math.ceil(parseInt($(this).css('left'), 10) - $(this).offset().left + 10));
                    var beforeLeft = Math.ceil($(this).siblings('.wpd-inline-icon.wpd-open').offset().left - $(this).offset().left + 2);
                    if (beforeLeft < 3) {
                        beforeLeft = 3;
                    }
                    document.styleSheets[0].addRule('#' + $(this).parents('.wpd-inline-shortcode').attr('id') + ' .wpd-inline-form-wrapper::before', 'left: ' + beforeLeft + 'px;');
                } else if ($(this).offset().left + $(this).width() > document.body.clientWidth - 10) {
                    $(this).css('left', Math.ceil(parseInt($(this).css('left'), 10) + (document.body.clientWidth - ($(this).offset().left + $(this).width())) - 10));
                    var beforeLeft = Math.ceil($(this).siblings('.wpd-inline-icon.wpd-open').offset().left - $(this).offset().left + 2);
                    if (beforeLeft > $(this).width() - 3) {
                        beforeLeft = $(this).width() - 3;
                    }
                    document.styleSheets[0].addRule('#' + $(this).parents('.wpd-inline-shortcode').attr('id') + ' .wpd-inline-form-wrapper::before', 'left: ' + beforeLeft + 'px;');
                }
            });
        }
    }

//========================= /INLINE COMMENTS =====================//
//========================= POST RATING =====================//
    $('body').on('click', '.wpd-post-rating.wpd-not-rated .wpd-rate-starts svg', function () {
        // A page can display the rating of more than one post, so the post and
        // its rate editing setting come from the block that was clicked, not
        // from the post of the page.
        var ratingBlock = $(this).closest('.wpd-post-rating');
        var ratedPostId = ratingBlock.data('post-id');
        var rateEditable = ratingBlock.data('rate-editable');
        if (typeof rateEditable === 'undefined') {
            rateEditable = isRateEditable;
        }
        if (parseInt(rateEditable, 10) && !confirm(wpdiscuzAjaxObj.wc_confirm_rate_edit)) {
            return false;
        }
        var data = new FormData();
        var rating = $(this).index();
        if (rating >= 0 && rating < 5) {
            data.append('action', 'wpdUserRate');
            data.append('rating', rating + 1);
            data.append('postId', ratedPostId ? ratedPostId : wpdiscuzPostId);
            getAjaxObj(isNativeAjaxEnabled, true, data)
                .done(function (r) {
                    if (typeof r === 'object') {
                        if (r.success) {
                            location.reload(true);
                        } else {
                            wpdiscuzAjaxObj.setCommentMessage(wpdiscuzAjaxObj.applyFilterOnPhrase(wpdiscuzAjaxObj[r.data], r.data), 'error');
                        }
                        runCallbacks(r);
                    } else {
                        console.log(r);
                    }
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                })
                .fail(function (jqXHR, textStatus, errorThrown) {
                    console.log(errorThrown);
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                });
        }
    });
//========================= /POST RATING =====================//

    $('body').on('submit', '#wpdiscuz-subscribe-form', function (e) {
        e.preventDefault();
        var wcForm = $(this);
        const sbmBtn = $('#wpdiscuz_subscription_button', wcForm);
        if (wcForm[0].checkValidity() && wpdReCaptchaValidateOnSubscribeForm(wcForm) && sbmBtn.hasClass('wpd_not_clicked')) {
            sbmBtn.removeClass('wpd_not_clicked');
            var data = new FormData();
            data.append('action', 'wpdAddSubscription');
            var elements = $("*", wcForm);
            elements.each(function () {
                if (this.name != '' && this.type != 'checkbox' && this.type != 'radio') {
                    data.append(this.name + '', $(this).val());
                }
                if (this.type == 'checkbox' || this.type == 'radio') {
                    if ($(this).is(':checked')) {
                        data.append(this.name + '', $(this).val());
                    }
                }
            });
            getAjaxObj(isNativeAjaxEnabled, true, data)
                .done(function (r) {
                    if (typeof r === 'object') {
                        if (r.success) {
                            wpdiscuzAjaxObj.setCommentMessage(r.data, 'success');
                            setTimeout(function () {
                                location.reload(true);
                            }, 3000);
                        } else {
                            wpdiscuzAjaxObj.setCommentMessage(r.data, 'error');
                        }
                    } else {
                        wpdiscuzAjaxObj.setCommentMessage(r, 'error');
                    }
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                    addingComment = false;
                    sbmBtn.addClass('wpd_not_clicked');
                })
                .fail(function (jqXHR, textStatus, errorThrown) {
                    console.log(errorThrown);
                    sbmBtn.addClass('wpd_not_clicked');
                    $('#wpdiscuz-loading-bar').fadeOut(250);
                });
        }
    });
    $('body').on('click', '.wpd-unsubscribe', function (e) {
        e.preventDefault();
        var data = new FormData();
        data.append('action', 'wpdUnsubscribe');
        data.append('sid', $(this).data('sid'));
        data.append('skey', $(this).data('skey'));
        getAjaxObj(isNativeAjaxEnabled, true, data).done(function (r) {
            if (typeof r === 'object') {
                if (r.success) {
                    wpdiscuzAjaxObj.setCommentMessage(r.data, 'success');
                    setTimeout(function () {
                        location.reload(true);
                    }, 3000);
                } else {
                    wpdiscuzAjaxObj.setCommentMessage(r.data, 'error');
                }
            } else {
                console.log(r);
            }
            $('#wpdiscuz-loading-bar').fadeOut(250);
            addingComment = false;
        }).fail(function (jqXHR, textStatus, errorThrown) {
            console.log(errorThrown);
            $('#wpdiscuz-loading-bar').fadeOut(250);
        });
    });

    function setTextareaCharCount(elem) {
        var commentTextMaxLength = 0;
        var textareaWrap;
        if (elem.parents('.wpd_main_comm_form').length) {
            commentTextMaxLength = parseInt(wpdiscuzAjaxObj.commentTextMaxLength, 10);
            textareaWrap = elem.parents('.wpd_main_comm_form');
        } else if (elem.parents('.wpd-secondary-form-wrapper').length) {
            commentTextMaxLength = parseInt(wpdiscuzAjaxObj.replyTextMaxLength, 10);
            textareaWrap = elem.parents('.wpd-secondary-form-wrapper');
        } else if (elem.parents('#wpdiscuz-edit-form').length) {
            var uniquid = getUniqueID(elem);
            commentTextMaxLength = parseInt(uniquid.substring(uniquid.lastIndexOf('_') + 1), 10) ? parseInt(wpdiscuzAjaxObj.replyTextMaxLength, 10) : parseInt(wpdiscuzAjaxObj.commentTextMaxLength);
            textareaWrap = elem.parents('#wpdiscuz-edit-form');
        }
        if (commentTextMaxLength && textareaWrap) {
            var currLength = elem.val().length;
            var charCountDiv = $('.wpd-editor-char-counter', textareaWrap);
            var left = commentTextMaxLength - currLength;
            charCountDiv.html(left);
            if (left <= 10) {
                charCountDiv.addClass('error');
            } else {
                charCountDiv.removeClass('error');
            }
        }
    }

    function runCallbacks(r, commentID, voteType, wcForm) {
        if (r.data.callbackFunctions) {
            $.each(r.data.callbackFunctions, function (i) {
                if (typeof wpdiscuzAjaxObj[r.data.callbackFunctions[i]] === "function") {
                    wpdiscuzAjaxObj[r.data.callbackFunctions[i]](r, commentID, voteType, wcForm);
                } else if (typeof window[r.data.callbackFunctions[i]] === "function") {
                    window[r.data.callbackFunctions[i]](r, commentID, voteType, wcForm);
                } else {
                    console.log(r.data.callbackFunctions[i] + " is not a function");
                }
            });
        }
    }

    /**
     * @param {int/bool} isNative - use native or custom ajax
     * @param {bool} isShowTopLoading - show loading bar
     * @param {object} data - data for ajax request
     * @returns {jqXHR} - while the nonce is still being fetched, a promise with
     * the same abort() instead, which the request uses once it starts
     */
    function getAjaxObj(isNative, isShowTopLoading, data) {
        if (isShowTopLoading) {
            $('#wpdiscuz-loading-bar').show();
        }
        if (!data.has('postId')) {
            data.append('postId', wpdiscuzPostId);
        }
        var action = data.get('action');
        if (wpdiscuzAjaxObj.dataFilterCallbacks && wpdiscuzAjaxObj.dataFilterCallbacks[action]) {
            $.each(wpdiscuzAjaxObj.dataFilterCallbacks[action], function (i) {
                if (typeof wpdiscuzAjaxObj[wpdiscuzAjaxObj.dataFilterCallbacks[action][i]] === "function") {
                    data = wpdiscuzAjaxObj[wpdiscuzAjaxObj.dataFilterCallbacks[action][i]](data, isNative, isShowTopLoading);
                }
            });
        }
        var url = isNative ? wpdiscuzAjaxObj.url : wpdiscuzAjaxObj.customAjaxUrl;

        function doRequest() {
            return $.ajax({type: 'POST', url: url, data: data, contentType: false, processData: false});
        }

        if (action !== 'wpdGetNonce' && wpdiscuzAjaxObj.nonceName) {
            if (wpdiscuzNonce) {
                data.append(wpdiscuzAjaxObj.nonceName, wpdiscuzNonce);
            } else {
                var deferred = $.Deferred();
                var request = null;
                var aborted = false;
                ensureNonce(isNative).always(function () {
                    if (aborted) {
                        return;
                    }
                    if (wpdiscuzNonce) {
                        data.append(wpdiscuzAjaxObj.nonceName, wpdiscuzNonce);
                    }
                    request = doRequest()
                        .done(function () {
                            deferred.resolve.apply(deferred, arguments);
                        })
                        .fail(function () {
                            deferred.reject.apply(deferred, arguments);
                        });
                });
                // Addons abort the object this function returns, for example a
                // search that restarts on every keystroke. Keep jqXHR's abort():
                // before the request starts it is never sent, and fail() gets
                // "canceled", as from jQuery's abort before sending; once it has
                // started, jQuery's own abort chooses the status.
                var promise = deferred.promise();
                promise.abort = function (statusText) {
                    var finalText = statusText || 'canceled';
                    if (request) {
                        request.abort(statusText);
                    } else if (!aborted) {
                        aborted = true;
                        deferred.reject(promise, finalText, finalText);
                    }
                    return promise;
                };
                return promise;
            }
        }

        return doRequest();
    }

    /* "Powered by wpDiscuz" info toggle. This was an inline onclick in
       comment-form.php, which a Content-Security-Policy without 'unsafe-inline'
       blocks outright and which a keyboard user could never reach. Scoped to the
       closest .by-wpdiscuz so several comment forms on one page each toggle their
       own. */
    $(document).on('click keydown', '.wpd-by-toggle', function (e) {
        if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ' && e.key !== 'Spacebar') {
            return;
        }
        e.preventDefault();
        var $toggle = $(this);
        var $link = $toggle.closest('.by-wpdiscuz').find('.wpd-by-link');
        // the control hides itself, so hand focus to what it revealed instead of
        // dropping a keyboard user back at the top of the document
        var hadFocus = $toggle.is(document.activeElement);
        $link.css('display', 'inline');
        $toggle.css('display', 'none');
        if (hadFocus && $link.length) {
            $link[0].focus();
        }
    });

    wpdiscuzAjaxObj.getAjaxObj = getAjaxObj;
});
//========================= reCAPTCHA =====================//
var onloadCallback = function () {
    if (document.getElementById('wpdiscuz-recaptcha-0_0') && wpdiscuzAjaxObj.wpDiscuzReCaptchaVersion === '2.0' && ((wpdiscuzAjaxObj.wc_captcha_show_for_guest == 1 && !wpdiscuzAjaxObj.is_user_logged_in) || (wpdiscuzAjaxObj.wc_captcha_show_for_members == 1 && wpdiscuzAjaxObj.is_user_logged_in))) {
        try {
            grecaptcha.render('wpdiscuz-recaptcha-0_0', {
                'sitekey': wpdiscuzAjaxObj.wpDiscuzReCaptchaSK,
                'theme': wpdiscuzAjaxObj.wpDiscuzReCaptchaTheme,
                'callback': function (response) {
                    jQuery('#wpdiscuz-recaptcha-field-0_0').val('key');
                },
                'expired-callback': function () {
                    jQuery('#wpdiscuz-recaptcha-field-0_0').val("");
                }
            });
        } catch (e) {
            console.log(e);
            wpdiscuzAjaxObj.setCommentMessage('reCaptcha Error: ' + e.message, 'error');
        }
    }
};
//========================= /reCAPTCHA =====================//