(() => {
    const chat = document.querySelector('.chat-panel');
    const dialog = chat?.querySelector('[data-engagement-dialog]');
    if (!chat || !dialog) return;

    const title = dialog.querySelector('[data-engagement-title]');
    const giftPanel = dialog.querySelector('[data-engagement-panel="gifts"]');
    const supportPanel = dialog.querySelector('[data-engagement-panel="support"]');
    const selection = dialog.querySelector('[data-engagement-selection]');
    const selectionIcon = dialog.querySelector('[data-selection-icon]');
    const selectionTitle = dialog.querySelector('[data-selection-title]');
    const selectionDescription = dialog.querySelector('[data-selection-description]');
    const previewButton = dialog.querySelector('[data-engagement-preview]');
    const result = dialog.querySelector('[data-engagement-result]');
    const backButton = dialog.querySelector('[data-engagement-back]');
    const reactionFeedback = chat.querySelector('[data-reaction-feedback]');
    let activePanel = 'gifts';
    let selectedItem = null;
    let reactionCount = 0;

    function clearSelection() {
        selectedItem = null;
        selection.hidden = true;
        previewButton.disabled = true;
        previewButton.textContent = 'Xem trước';
        result.textContent = '';
        backButton.hidden = true;
        giftPanel.hidden = activePanel !== 'gifts';
        supportPanel.hidden = activePanel !== 'support';
        dialog.querySelectorAll('.gift-card').forEach((card) => card.setAttribute('aria-pressed', 'false'));
    }

    function openPanel(panel) {
        activePanel = panel;
        title.textContent = panel === 'gifts' ? 'Quà tặng' : 'Ủng hộ chủ livestream';
        clearSelection();
        if (!dialog.open) dialog.showModal();
    }

    chat.querySelectorAll('[data-engagement-open]').forEach((button) => {
        button.addEventListener('click', () => openPanel(button.dataset.engagementOpen));
    });

    dialog.querySelector('[data-engagement-close]')?.addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', (event) => {
        if (event.target === dialog) dialog.close();
    });
    dialog.addEventListener('close', clearSelection);

    const subscriberToggle = chat.querySelector('[data-subscriber-toggle]');
    subscriberToggle?.addEventListener('click', () => {
        const enabled = subscriberToggle.getAttribute('aria-pressed') !== 'true';
        subscriberToggle.setAttribute('aria-pressed', String(enabled));
        chat.querySelector('[data-subscriber-state]').textContent = enabled ? 'Bật' : 'Tắt';
        chat.querySelector('[data-subscriber-note]').textContent = enabled
            ? 'Bản xem trước · chưa giới hạn người gửi thực tế.'
            : 'Đang tắt · Bản xem trước, chưa giới hạn người gửi.';
    });

    dialog.querySelectorAll('[data-gift-name]').forEach((card) => {
        card.addEventListener('click', () => {
            selectedItem = {
                name: card.dataset.giftName,
                description: `${card.dataset.giftPrice} điểm demo · chưa trừ điểm hoặc gửi giao dịch.`,
                icon: card.querySelector('span').textContent,
            };
            dialog.querySelectorAll('.gift-card').forEach((item) => {
                item.setAttribute('aria-pressed', String(item === card));
            });
            selectionIcon.textContent = selectedItem.icon;
            selectionTitle.textContent = selectedItem.name;
            selectionDescription.textContent = selectedItem.description;
            selection.hidden = false;
            previewButton.disabled = false;
            result.textContent = '';
        });
    });

    dialog.querySelectorAll('[data-support-name]').forEach((option) => {
        option.addEventListener('click', () => {
            selectedItem = {
                name: option.dataset.supportName,
                description: option.dataset.supportDescription,
                icon: option.querySelector('span').textContent,
            };
            selectionIcon.textContent = selectedItem.icon;
            selectionTitle.textContent = selectedItem.name;
            selectionDescription.textContent = selectedItem.description;
            selection.hidden = false;
            giftPanel.hidden = true;
            supportPanel.hidden = true;
            backButton.hidden = false;
            previewButton.disabled = false;
            result.textContent = '';
        });
    });

    backButton.addEventListener('click', clearSelection);
    previewButton.addEventListener('click', () => {
        if (!selectedItem) return;
        result.textContent = `Đã xem trước “${selectedItem.name}”. Chưa có giao dịch nào được thực hiện.`;
        previewButton.textContent = 'Đã xem trước';
        previewButton.disabled = true;
    });

    chat.querySelectorAll('[data-reaction]').forEach((button) => {
        button.addEventListener('click', () => {
            const reaction = document.createElement('span');
            reaction.className = 'chat-reaction-float';
            reaction.setAttribute('aria-hidden', 'true');
            reaction.textContent = button.dataset.reaction;
            reaction.style.setProperty('--reaction-drift', `${(reactionCount % 5 - 2) * 18}px`);
            reactionCount += 1;
            chat.append(reaction);
            window.setTimeout(() => reaction.remove(), 1300);
            reactionFeedback.textContent = `Đã thả cảm xúc ${button.getAttribute('aria-label')}.`;
        });
    });
})();
