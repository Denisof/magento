/**
 * Disables the KnockoutJS-rendered coupon form on the locked-proposal checkout page.
 *
 * The banner block only mounts this module when the cart is locked, so its mere presence is the
 * lock signal — no cart lookup here. The discount form (#discount-form) is rendered asynchronously
 * by Knockout after the page loads, and its Apply/Cancel buttons re-render when a coupon is
 * applied or cancelled, so a MutationObserver stays connected and re-disables on every DOM change.
 * This is UX courtesy only: the server-side CartLockGuard is the sole enforcement point.
 */
define([], function () {
    'use strict';

    return function () {
        var disableDiscountForm = function () {
            var form = document.getElementById('discount-form');

            if (!form) {
                return;
            }

            form.querySelectorAll('input, button').forEach(function (control) {
                if (!control.disabled) {
                    control.disabled = true;
                    control.classList.add('disabled');
                }
            });
        };

        disableDiscountForm();

        new MutationObserver(disableDiscountForm).observe(document.body, {
            childList: true,
            subtree: true
        });
    };
});
