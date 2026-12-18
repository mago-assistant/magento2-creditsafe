/**
 * Copyright © Mago Assistant
 *
 * The Magento admin loads its scripts through RequireJS, hence an AMD module rather than an ES module.
 */
define(['mage/translate'], ($t) => {
    'use strict';

    const field = (name) => document.getElementById(`mago_creditsafe_account_${name}`)?.value ?? '';

    // The admin's own message styles, which add an icon, so the outcome does not rest on colour alone
    const show = (status, text, tone = null) => {
        status.className = tone ? `message message-${tone}` : 'note';
        status.textContent = text;
    };

    return (config, element) => {
        const button = element.querySelector('button');
        const status = element.querySelector('[role="status"]');

        button.addEventListener('click', async () => {
            button.disabled = true;
            show(status, $t('Testing the connection...'));

            try {
                const response = await fetch(config.url, {
                    method: 'POST',
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    body: new URLSearchParams({
                        form_key: window.FORM_KEY,
                        environment: field('environment'),
                        username: field('username'),
                        password: field('password'),
                    }),
                });
                const result = await response.json();

                show(status, result.message, result.success ? 'success' : 'error');
            } catch {
                show(status, $t('The connection test failed. Try again.'), 'error');
            } finally {
                button.disabled = false;
            }
        });
    };
});
