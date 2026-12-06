const wooLineCopyTimers = new WeakMap();

document.addEventListener('DOMContentLoaded', function() {
    const l10n = (typeof wooLineAdminData !== 'undefined' && wooLineAdminData && wooLineAdminData.l10n)
        ? wooLineAdminData.l10n
        : {};

    // --- Group ID Clear Button Logic ---
    const clearGroupIdButton = document.getElementById('clear_group_id_button');
    const groupIdSelect = document.getElementById('woo_line_group_id_select');
    const clearGroupIdFlag = document.getElementById('clear_group_id_flag');

    if (clearGroupIdButton && groupIdSelect && clearGroupIdFlag) {
        clearGroupIdButton.addEventListener('click', function() {
            const confirmMsg = l10n.confirmClearGroupId || '您確定要清除已選擇的 LINE 群組 ID 嗎？';
            if (confirm(confirmMsg)) {
                groupIdSelect.value = '';
                clearGroupIdFlag.value = '1';
                this.disabled = true;
                if (l10n.groupIdCleared) {
                    alert(l10n.groupIdCleared);
                }
            }
        });

        groupIdSelect.addEventListener('change', function() {
            const shouldDisableButton = (this.value === '');
            clearGroupIdButton.disabled = shouldDisableButton;
            if (this.value !== '') {
                clearGroupIdFlag.value = '0';
            }
        });
    }

    // --- Shortcode List Toggle and Copy Logic ---
    const shortcodeCategories = document.querySelectorAll('.shortcode-category .category-title');
    shortcodeCategories.forEach(title => {
        title.addEventListener('click', function() {
            const categoryId = this.dataset.categoryId;
            if (categoryId) {
                toggleCategory(categoryId);
            }
        });
    });

    const shortcodeCodes = document.querySelectorAll('.shortcode-code');
    shortcodeCodes.forEach(codeElement => {
        codeElement.addEventListener('click', function() {
            const shortcode = this.dataset.shortcode;
            if (shortcode) {
                copyShortcode(this, shortcode, l10n);
            }
        });
    });

    // --- Webhook URL Copy Logic ---
    const webhookUrlElement = document.getElementById('webhook-url');
    if (webhookUrlElement) {
        webhookUrlElement.addEventListener('click', function() {
            copyWebhookUrl(this, l10n);
        });
    }

});

function toggleCategory(categoryId) {
    const content = document.getElementById(categoryId + '-content');
    const icon = document.getElementById(categoryId + '-icon');
    if (content && icon) {
        if (content.style.display === 'none') {
            content.style.display = 'grid';
            icon.textContent = '-';
        } else {
            content.style.display = 'none';
            icon.textContent = '+';
        }
    }
}

function copyTextToClipboard(text) {
    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
        return navigator.clipboard.writeText(text).catch(() => fallbackCopyText(text));
    }
    return fallbackCopyText(text);
}

function fallbackCopyText(text) {
    return new Promise((resolve, reject) => {
        const textarea = document.createElement('textarea');
        textarea.value = text;
        textarea.setAttribute('readonly', '');
        textarea.style.position = 'fixed';
        textarea.style.top = '-9999px';
        textarea.style.left = '-9999px';
        document.body.appendChild(textarea);
        textarea.select();

        try {
            const succeeded = document.execCommand('copy');
            document.body.removeChild(textarea);
            if (succeeded) {
                resolve();
            } else {
                reject(new Error('execCommand copy failed'));
            }
        } catch (err) {
            document.body.removeChild(textarea);
            reject(err);
        }
    });
}

function copyShortcode(element, shortcode, l10n) {
    const copiedLabel = (l10n && l10n.copied) ? l10n.copied : '已複製！';

    copyTextToClipboard(shortcode).then(() => {
        const previousTimer = wooLineCopyTimers.get(element);
        if (previousTimer) {
            clearTimeout(previousTimer);
        }

        element.textContent = copiedLabel;
        element.style.backgroundColor = '#d1e7dd';
        element.style.color = '#0f5132';

        const timerId = setTimeout(() => {
            element.textContent = element.dataset.shortcode || shortcode;
            element.style.backgroundColor = '';
            element.style.color = '';
            wooLineCopyTimers.delete(element);
        }, 1500);
        wooLineCopyTimers.set(element, timerId);
    }).catch(err => {
        console.error('無法複製簡碼: ', err);
    });
}

function copyWebhookUrl(element, l10n) {
    const url = element.textContent.trim();
    const tooltip = document.getElementById('webhook-copy-tooltip');
    const copiedLabel = (l10n && l10n.copied) ? l10n.copied : '已複製！';
    const copyFailedLabel = (l10n && l10n.copyFailed) ? l10n.copyFailed : '複製失敗！';

    copyTextToClipboard(url).then(() => {
        const previousTimer = wooLineCopyTimers.get(element);
        if (previousTimer) {
            clearTimeout(previousTimer);
        }

        element.style.backgroundColor = '#e2e4e7';

        if (tooltip) {
            tooltip.textContent = copiedLabel;
            tooltip.style.backgroundColor = '';
            tooltip.style.color = '';
            tooltip.style.display = 'block';
        }

        const timerId = setTimeout(() => {
            element.style.backgroundColor = '';
            if (tooltip) {
                tooltip.style.display = 'none';
            }
            wooLineCopyTimers.delete(element);
        }, 2000);
        wooLineCopyTimers.set(element, timerId);
    }).catch(err => {
        console.error('無法複製 Webhook URL: ', err);
        const previousTimer = wooLineCopyTimers.get(element);
        if (previousTimer) {
            clearTimeout(previousTimer);
        }

        if (tooltip) {
            tooltip.textContent = copyFailedLabel;
            tooltip.style.display = 'block';
            tooltip.style.backgroundColor = '#f8d7da';
            tooltip.style.color = '#842029';

            const timerId = setTimeout(() => {
                tooltip.style.display = 'none';
                tooltip.style.backgroundColor = '';
                tooltip.style.color = '';
                wooLineCopyTimers.delete(element);
            }, 3000);
            wooLineCopyTimers.set(element, timerId);
        }
    });
} 