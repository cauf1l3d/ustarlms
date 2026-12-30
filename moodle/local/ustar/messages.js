(function () {
    'use strict';

    function setupComposerSize(form, text) {
        const expand = form.querySelector('[data-chat-expand]');
        let preferred = 0;
        let applied = 0;
        let frame = 0;
        function fit() {
            if (frame) return;
            frame = requestAnimationFrame(() => {
                frame = 0;
                if (!text.getClientRects().length) return;
                const expanded = expand.getAttribute('aria-expanded') === 'true';
                const height = window.visualViewport?.height || window.innerHeight;
                const limit = Math.max(44, Math.min(360, height * (expanded ? .55 : .32)));
                const scroll = text.scrollTop;
                text.style.height = '44px';
                const borders = text.offsetHeight - text.clientHeight;
                applied = Math.ceil(expanded ? limit : Math.min(limit, Math.max(44, preferred, text.scrollHeight + borders)));
                text.style.height = applied + 'px';
                text.scrollTop = scroll;
            });
        }
        function setExpanded(expanded) {
            expand.setAttribute('aria-expanded', String(expanded));
            expand.title = expanded ? 'Свернуть поле' : 'Развернуть поле';
            expand.setAttribute('aria-label', expand.title);
        }
        if (window.ResizeObserver && window.matchMedia('(pointer: fine)').matches) {
            new ResizeObserver(() => {
                if (applied && text.offsetHeight && Math.abs(text.offsetHeight - applied) > 2) {
                    preferred = text.offsetHeight;
                    fit();
                }
            }).observe(text);
        }
        expand.hidden = false;
        expand.addEventListener('click', () => {
            preferred = 0;
            setExpanded(expand.getAttribute('aria-expanded') !== 'true');
            fit();
            text.focus({preventScroll: true});
        });
        text.addEventListener('input', () => {
            if (!text.value) preferred = 0;
            fit();
        });
        window.addEventListener('resize', fit);
        window.visualViewport?.addEventListener('resize', fit);
        fit();
        return function resizeComposer(reset = false) {
            if (reset) {
                preferred = 0;
                setExpanded(false);
            }
            fit();
        };
    }

    function setupReplySwipe(thread, reply) {
        let touch = null;
        thread.addEventListener('pointerdown', event => {
            if (event.pointerType !== 'touch' || !event.isPrimary || event.clientX < 24
                    || event.clientX > innerWidth - 24 || event.target.closest('a, button, summary, input, video, audio')) return;
            const message = event.target.closest('[data-message-id]');
            touch = message ? {id: event.pointerId, x: event.clientX, y: event.clientY, message} : null;
        });
        thread.addEventListener('pointercancel', () => { touch = null; });
        thread.addEventListener('pointerup', event => {
            if (!touch || touch.id !== event.pointerId) return;
            const dx = event.clientX - touch.x;
            const dy = Math.abs(event.clientY - touch.y);
            const message = touch.message;
            touch = null;
            if (dx >= 56 && dx > dy * 1.6 && message.isConnected && !window.getSelection()?.toString()) reply(message);
        });
    }

    function setupEmoji(form, text, status) {
        const emoji = form.querySelector('[data-chat-emoji]');
        if (!emoji) return;
        const toggle = emoji.querySelector('[data-chat-emoji-toggle]');
        const picker = emoji.querySelector('[data-chat-emoji-picker]');
        const choices = [
            ['🙂', 'Улыбка'], ['😀', 'Радость'], ['😂', 'Смех'], ['😉', 'Подмигивание'], ['😊', 'Довольная улыбка'],
            ['👍', 'Палец вверх'], ['👎', 'Палец вниз'], ['👌', 'Хорошо'], ['👏', 'Аплодисменты'], ['🙌', 'Ура'],
            ['✅', 'Готово'], ['⚠️', 'Внимание'], ['❗', 'Важно'], ['❓', 'Вопрос'], ['📌', 'Булавка'],
            ['❤️', 'Сердце'], ['🔥', 'Огонь'], ['🎉', 'Праздник'], ['🙏', 'Спасибо'], ['💪', 'Сила'],
            ['🤝', 'Рукопожатие'], ['👀', 'Глаза'], ['🤔', 'Размышление'], ['😕', 'Недоумение'], ['😢', 'Грусть'],
        ];
        function close() {
            picker.hidden = true;
            toggle.setAttribute('aria-expanded', 'false');
        }
        toggle.addEventListener('click', () => {
            if (!picker.hidden) {
                close();
                return;
            }
            if (text.readOnly || text.disabled) return;
            if (!picker.firstElementChild) {
                choices.forEach(([value, name]) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.textContent = value;
                    button.setAttribute('aria-label', name);
                    button.title = name;
                    picker.append(button);
                });
            }
            picker.hidden = false;
            toggle.setAttribute('aria-expanded', 'true');
            picker.firstElementChild.focus({preventScroll: true});
        });
        picker.addEventListener('click', event => {
            const choice = event.target.closest('button');
            if (!choice || text.readOnly || text.disabled) return;
            const value = choice.textContent;
            const start = text.selectionStart;
            const end = text.selectionEnd;
            if (text.value.length - (end - start) + value.length > text.maxLength) {
                status.textContent = 'В сообщении достигнут предел длины. Сократите текст или выделите часть для замены.';
            } else {
                text.setRangeText(value, start, end, 'end');
                text.dispatchEvent(new Event('input', {bubbles: true}));
            }
            close();
            text.focus({preventScroll: true});
        });
        emoji.addEventListener('keydown', event => {
            if (event.key === 'Escape' && !picker.hidden) {
                event.preventDefault();
                close();
                toggle.focus({preventScroll: true});
            }
        });
        emoji.addEventListener('focusout', event => {
            if (!emoji.contains(event.relatedTarget)) close();
        });
        document.addEventListener('pointerdown', event => {
            if (!picker.hidden && !emoji.contains(event.target)) close();
        });
        form.addEventListener('submit', close);
        emoji.hidden = false;
    }

    function setupAvatar(form) {
        const input = form.querySelector('input[name=avatar]');
        const crop = form.querySelector('[data-avatar-crop]');
        const canvas = crop.querySelector('canvas');
        const ctx = canvas.getContext('2d');
        if (!ctx || !canvas.toBlob || !window.FormDataEvent) return;
        const zoom = crop.querySelector('[data-avatar-zoom]');
        const horizontal = crop.querySelector('[data-avatar-x]');
        const vertical = crop.querySelector('[data-avatar-y]');
        const status = form.querySelector('[data-avatar-status]');
        const save = form.querySelector('[value=avatar]');
        let source = null;
        let cropped = null;
        let selection = 0;

        function draw() {
            if (!source) return;
            const side = Math.min(source.naturalWidth, source.naturalHeight) * 100 / zoom.value;
            const x = (source.naturalWidth - side) * horizontal.value / 100;
            const y = (source.naturalHeight - side) * vertical.value / 100;
            ctx.clearRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(source, x, y, side, side, 0, 0, canvas.width, canvas.height);
        }
        input.addEventListener('change', () => {
            const file = input.files[0];
            const revision = ++selection;
            crop.hidden = true;
            source = cropped = null;
            status.textContent = '';
            save.disabled = false;
            if (!file) return;
            if (file.size > 2 * 1024 * 1024) {
                status.textContent = 'Выберите изображение до 2 МБ.';
                input.value = '';
                return;
            }
            save.disabled = true;
            const image = new Image();
            const url = URL.createObjectURL(file);
            image.onload = image.onerror = event => {
                URL.revokeObjectURL(url);
                if (revision !== selection) return;
                save.disabled = false;
                if (event.type === 'error') {
                    status.textContent = 'Изображение не открывается.';
                    input.value = '';
                    return;
                }
                source = image;
                zoom.value = 100;
                horizontal.value = vertical.value = 50;
                crop.hidden = false;
                draw();
            };
            image.src = url;
        });
        crop.addEventListener('input', draw);
        form.addEventListener('submit', event => {
            if (event.submitter && event.submitter !== save || !source || cropped) return;
            event.preventDefault();
            save.disabled = true;
            const revision = selection;
            canvas.toBlob(blob => {
                if (revision !== selection) return;
                save.disabled = false;
                if (!blob) {
                    status.textContent = 'Не удалось сохранить выбранный фрагмент.';
                    return;
                }
                cropped = blob;
                form.requestSubmit(save);
                cropped = null;
            }, 'image/png');
        });
        form.addEventListener('formdata', event => {
            if (cropped && event.formData.get('action') === 'avatar') {
                event.formData.set('avatar', cropped, 'avatar.png');
            }
        });
    }

    function setupMessageDetails(root, params) {
        const popup = document.createElement('dialog');
        if (typeof popup.showModal !== 'function') return () => {};
        popup.className = 'u-chat-detail-dialog';
        popup.setAttribute('aria-label', 'Сведения о сообщении');
        const heading = document.createElement('h2');
        const close = document.createElement('button');
        close.className = 'u-btn u-btn--small';
        close.type = 'button';
        close.textContent = 'Закрыть';
        close.addEventListener('click', () => popup.close());
        const header = document.createElement('header');
        header.append(heading, close);
        const content = document.createElement('div');
        content.className = 'u-chat-detail-content';
        popup.append(header, content);
        root.append(popup);

        const hint = document.createElement('div');
        hint.className = 'u-chat-receipt-hover';
        hint.setAttribute('aria-hidden', 'true');
        hint.hidden = true;
        root.append(hint);
        const receiptSelector = '[data-chat-receipt], [data-chat-message-time]';
        let trigger = null;
        let hoverTarget = null;
        let hoverTimer = 0;
        let modalRequest = null;
        let hoverRequest = null;

        function describe(button) {
            const state = button.matches('[data-chat-receipt]') ? (button.classList.contains('is-read') ? 'Прочитано' : 'Отправлено') : '';
            return [state, button.dataset.time, button.hasAttribute('data-edited') ? 'изменено' : ''].filter(Boolean).join(' · ');
        }
        async function readers(button, controller) {
            const messageid = button.closest('[data-message-id]').dataset.messageId;
            const body = new URLSearchParams({...params, action: 'receipt', messageid, sesskey: root.dataset.sesskey});
            const response = await fetch(root.dataset.api, {method: 'POST', body, credentials: 'same-origin',
                headers: {Accept: 'application/json'}, signal: controller.signal});
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'Не удалось загрузить сведения о прочтении.');
            return data;
        }
        function appendReaders(target, data, limit) {
            const list = document.createElement('ul');
            data.readers.slice(0, limit).forEach(reader => {
                const item = document.createElement('li');
                item.textContent = reader.name + ' · ' + reader.time;
                list.append(item);
            });
            if (list.children.length) target.append(list);
            if (data.readers.length > limit || data.limited) {
                const note = document.createElement('small');
                note.textContent = target === hint ? 'Нажмите, чтобы открыть список' : 'Показаны последние отметившие прочтение';
                target.append(note);
            }
        }
        function hideHover() {
            clearTimeout(hoverTimer);
            hoverRequest?.abort();
            hoverTarget = null;
            hint.hidden = true;
        }
        function positionHint(button) {
            const box = button.getBoundingClientRect();
            hint.style.left = Math.max(8, Math.min(box.right - hint.offsetWidth, window.innerWidth - hint.offsetWidth - 8)) + 'px';
            const before = box.top - hint.offsetHeight - 6;
            hint.style.top = (before >= 8 ? before : box.bottom + 6) + 'px';
        }
        root.addEventListener('pointerover', event => {
            const button = event.target.closest(receiptSelector);
            if (!button || button === hoverTarget || event.pointerType === 'touch' || popup.open) return;
            hideHover();
            hoverTarget = button;
            hoverTimer = setTimeout(async () => {
                if (hoverTarget !== button || !button.isConnected) return;
                hint.textContent = describe(button);
                hint.hidden = false;
                positionHint(button);
                if (!button.classList.contains('is-read')) return;
                const request = new AbortController();
                hoverRequest = request;
                try {
                    const data = await readers(button, request);
                    if (hoverTarget === button && !request.signal.aborted) {
                        appendReaders(hint, data, 5);
                        positionHint(button);
                    }
                } catch (error) { /* The timestamp is already visible. */ }
            }, 220);
        });
        root.addEventListener('pointerout', event => {
            if (hoverTarget && !hoverTarget.contains(event.relatedTarget)) hideHover();
        });
        root.addEventListener('scroll', hideHover, true);
        root.addEventListener('click', async event => {
            const button = event.target.closest('[data-chat-media], ' + receiptSelector);
            if (!button || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            hideHover();
            trigger = button;
            content.replaceChildren();
            if (button.matches('[data-chat-media]')) {
                heading.textContent = button.dataset.name;
                popup.setAttribute('aria-label', 'Просмотр вложения');
                if (button.hasAttribute('data-photo')) {
                    const image = document.createElement('img');
                    image.alt = button.dataset.name;
                    image.onerror = () => {
                        const notice = document.createElement('p');
                        notice.textContent = 'Изображение не загрузилось. Файл можно скачать.';
                        image.replaceWith(notice);
                    };
                    image.src = button.href;
                    content.append(image);
                }
                const meta = document.createElement('p');
                meta.textContent = [button.dataset.size, button.dataset.date].filter(Boolean).join(' · ');
                const link = document.createElement('a');
                link.className = 'u-btn u-btn--small';
                link.href = button.dataset.download;
                link.textContent = 'Скачать';
                content.append(meta, link);
                popup.showModal();
                return;
            }
            heading.textContent = 'Сведения о сообщении';
            popup.setAttribute('aria-label', heading.textContent);
            const timestamp = document.createElement('p');
            timestamp.textContent = describe(button);
            content.append(timestamp);
            popup.showModal();
            if (!button.classList.contains('is-read')) return;
            const request = new AbortController();
            modalRequest = request;
            const loading = document.createElement('p');
            loading.setAttribute('role', 'status');
            loading.textContent = 'Загружаем сведения о прочтении…';
            content.append(loading);
            try {
                const data = await readers(button, request);
                if (request.signal.aborted) return;
                if (data.readers.length || data.limited) {
                    loading.remove();
                    appendReaders(content, data, data.readers.length);
                } else {
                    loading.textContent = 'Сведения о читателях недоступны.';
                }
            } catch (error) {
                if (!request.signal.aborted) loading.textContent = error.message;
            }
        });
        popup.addEventListener('click', event => { if (event.target === popup) popup.close(); });
        popup.addEventListener('close', () => {
            modalRequest?.abort();
            content.replaceChildren();
            if (trigger?.isConnected) trigger.focus({preventScroll: true});
        });
        return () => {
            hideHover();
            if (popup.open) popup.close();
        };
    }

    function init(root) {
        root.addEventListener('submit', event => {
            if (event.target.matches('[data-chat-delete]') &&
                    !window.confirm('Удалить историю диалога у себя? У остальных участников сообщения сохранятся.')) {
                event.preventDefault();
            }
        });
        const thread = root.querySelector('[data-chat-messages]');
        const items = thread && thread.querySelector('[data-chat-items]');
        const older = thread && thread.querySelector('[data-chat-older]');
        const empty = thread && thread.querySelector('[data-chat-empty]');
        const form = root.querySelector('[data-chat-compose]');
        const search = root.querySelector('[data-chat-search-panel]');
        const toggle = root.querySelector('[data-chat-search-toggle]');
        if (search && toggle) {
            toggle.hidden = false;
            const setSearch = (open, focus = true) => {
                search.hidden = !open;
                toggle.setAttribute('aria-expanded', String(open));
                if (focus) (open ? search.querySelector('input[type=search]') : toggle).focus({preventScroll: true});
            };
            setSearch(toggle.getAttribute('aria-expanded') === 'true', false);
            toggle.addEventListener('click', () => setSearch(search.hidden));
            search.addEventListener('keydown', event => {
                if (event.key === 'Escape') setSearch(false);
            });
        }
        const panel = root.querySelector('.u-messenger');
        const params = root.dataset.taskid && root.dataset.taskid !== '0'
            ? {taskid: root.dataset.taskid} : {conversationid: root.dataset.conversation};
        const clearDetails = items ? setupMessageDetails(root, params) : () => {};
        root.querySelectorAll('[data-chat-avatar-editor]').forEach(setupAvatar);
        const canpoll = !!items && !thread.dataset.older && !thread.dataset.search;
        const connection = document.createElement('p');
        if (canpoll) {
            connection.className = 'u-chat-connection';
            connection.hidden = true;
            connection.setAttribute('role', 'status');
            thread.before(connection);
        }
        function showConnectionIssue() {
            connection.textContent = 'Обновление переписки приостановлено. Пробуем подключиться…';
            connection.hidden = false;
        }
        const liveInterval = 1800;
        let refresh = null, tick = 0, delay = liveInterval, onscreen = !!panel, busy = false, stopped = false, frame = 0;
        let maySend = !!form;
        const pin = root.querySelector('[data-chat-pin]');
        const threadPin = root.querySelector('[data-chat-thread-pin]');
        const unpin = pin && pin.querySelector('[data-chat-unpin]');
        if (threadPin) {
            const button = threadPin.querySelector('button[name=action]');
            const feedback = document.createElement('span');
            feedback.setAttribute('role', 'status');
            threadPin.append(feedback);
            threadPin.addEventListener('submit', async event => {
                event.preventDefault();
                if (button.disabled) return;
                button.disabled = true;
                const body = new FormData(threadPin);
                body.set('action', button.value);
                body.set('fragment', '1');
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 15000);
                try {
                    const response = await fetch(threadPin.getAttribute('action') || location.href, {method: 'POST', credentials: 'same-origin',
                        body, signal: controller.signal});
                    if (response.redirected) throw new Error();
                    const data = await response.json();
                    if (!response.ok && data.error) {
                        feedback.textContent = data.error;
                        return;
                    }
                    if (!data.ok || typeof data.pinned !== 'boolean') throw new Error();
                    button.value = data.pinned ? 'listunpin' : 'listpin';
                    button.setAttribute('aria-pressed', String(data.pinned));
                    button.title = data.pinned ? 'Открепить чат' : 'Закрепить чат в списке';
                    button.setAttribute('aria-label', button.title);
                    feedback.textContent = '';
                    root.dispatchEvent(new Event('ustar-chat-list-changed'));
                } catch {
                    feedback.textContent = 'Не удалось подтвердить закрепление. Проверьте подключение.';
                } finally {
                    clearTimeout(timeout);
                    button.disabled = false;
                }
            });
        }
        const draftContext = form && form.querySelector('[data-chat-draft-context]');
        let edit = null;
        const composerText = form && form.querySelector('textarea');
        const reply = form && form.querySelector('[name=replyto]');
        const draftLabel = draftContext && draftContext.querySelector('[data-chat-draft-label]');
        function enhance() {
            if (items) {
                items.querySelectorAll('[data-chat-enhanced], [data-chat-jump]').forEach(node => {
                    node.hidden = node.hasAttribute('data-chat-enhanced') && !maySend;
                });
                items.querySelectorAll('[data-reaction-picker]').forEach(picker => { picker.hidden = false; });
            }
            if (unpin) unpin.hidden = !maySend;
        }
        enhance();
        function showPin(value) {
            if (!pin) return;
            const label = pin.querySelector('[data-chat-pin-text]');
            label.textContent = value ? value.text : '';
            label.dataset.chatJump = value ? value.id : '';
            pin.hidden = !value;
        }
        const inbox = root.querySelector('[data-chat-inbox]');
        const presence = root.querySelector('[data-chat-presence]');
        const muteForm = root.querySelector('[data-chat-mute]');
        const chatFeedback = connection;
        let nextPresence = 0;
        const reacting = new Set();
        async function updateChatSetting(values) {
            const body = new URLSearchParams({...params, sesskey: root.dataset.sesskey, ...values});
            const response = await fetch(root.dataset.api, {method: 'POST', credentials: 'same-origin', body,
                signal: AbortSignal.timeout(12000)});
            if (response.redirected || [401, 403].includes(response.status)) {
                revoke();
                throw new Error('Действие недоступно.');
            }
            const data = await response.json();
            if (!response.ok || !data.ok) throw new Error(data.error || 'Действие не сохранено.');
            return data;
        }
        function settingNotice(text) {
            if (!chatFeedback) return;
            chatFeedback.textContent = text;
            chatFeedback.hidden = !text;
        }
        function renderReactions(message, reactions) {
            const container = message.querySelector('[data-chat-reactions]');
            if (!container) return;
            const key = JSON.stringify(reactions);
            if (container.dataset.state === key) return;
            const focused = container.contains(document.activeElement) ? document.activeElement.dataset.reaction : null;
            container.dataset.state = key;
            container.replaceChildren(...reactions.map(reaction => {
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.reaction = reaction.emoji;
                button.textContent = reaction.emoji + ' ' + reaction.count;
                button.setAttribute('aria-pressed', String(reaction.mine));
                button.setAttribute('aria-label', reaction.label + ', ' + reaction.count);
                return button;
            }));
            if (focused) (Array.from(container.children).find(button => button.dataset.reaction === focused)
                || message.querySelector('[data-reaction-picker] summary'))?.focus({preventScroll: true});
        }
        if (items) {
            let hold = 0;
            let origin = null;
            const cancelHold = () => { clearTimeout(hold); origin = null; };
            items.addEventListener('pointerdown', event => {
                if (event.pointerType !== 'touch' || event.target.closest('a, button, summary')) return;
                origin = [event.clientX, event.clientY];
                const picker = event.target.closest('[data-message-id]')?.querySelector('[data-reaction-picker]');
                hold = setTimeout(() => { if (picker) picker.open = true; }, 450);
            });
            items.addEventListener('pointermove', event => {
                if (origin && Math.hypot(event.clientX - origin[0], event.clientY - origin[1]) > 10) cancelHold();
            });
            items.addEventListener('pointercancel', cancelHold);
            items.addEventListener('pointerup', cancelHold);
            items.addEventListener('click', async event => {
                const button = event.target.closest('[data-reaction]');
                const message = button?.closest('[data-message-id]');
                if (!message) return;
                const id = message.dataset.messageId;
                if (reacting.has(id)) return;
                const current = message.querySelector('[data-chat-reactions] [aria-pressed="true"]');
                const reaction = current?.dataset.reaction === button.dataset.reaction ? '' : button.dataset.reaction;
                const picker = button.closest('details');
                reacting.add(id);
                try {
                    const data = await updateChatSetting({action: 'react', messageid: id, reaction});
                    const active = Array.from(items.children).find(node => node.dataset.messageId === id);
                    if (active) renderReactions(active, data.reactions);
                    if (picker) {
                        picker.open = false;
                        picker.querySelector('summary').focus({preventScroll: true});
                    }
                } catch {
                    settingNotice('Не удалось сохранить реакцию.');
                } finally {
                    reacting.delete(id);
                }
            });
        }
        muteForm?.addEventListener('submit', async event => {
            event.preventDefault();
            const button = muteForm.querySelector('button');
            const input = muteForm.elements.namedItem('muted');
            button.disabled = true;
            try {
                const data = await updateChatSetting({action: 'chatmute', muted: input.value});
                input.value = data.muted ? '0' : '1';
                button.setAttribute('aria-pressed', String(!data.muted));
                const label = data.muted ? 'Включить уведомления чата' : 'Выключить уведомления чата';
                button.title = label;
                button.setAttribute('aria-label', label);
            } catch {
                settingNotice('Не удалось изменить уведомления чата.');
            } finally {
                button.disabled = false;
            }
        });
        function highlightCurrent(container = inbox) {
            if (!container) return;
            const selector = params.taskid ? '[data-chat-task-id="' + params.taskid + '"]'
                : '[data-conversation-id="' + params.conversationid + '"]';
            container.querySelector(selector)?.setAttribute('aria-current', 'page');
        }
        highlightCurrent();
        if (inbox) {
            const inboxDelay = () => items ? 30000 + Math.random() * 3000 : 5000 + Math.random() * 1000;
            const inboxUrl = new URL(location.href);
            if (inboxUrl.searchParams.has('q')) {
                inboxUrl.searchParams.delete('q');
                inboxUrl.searchParams.delete('listoffset');
            }
            let timer;
            let loading = false;
            let changedWhileLoading = false;
            async function refreshInbox() {
                clearTimeout(timer);
                if (loading || document.hidden) return;
                try {
                    if (!inbox.getClientRects().length) return;
                    loading = true;
                    const body = new URLSearchParams({action: 'inbox', sesskey: root.dataset.sesskey,
                        version: inbox.dataset.chatInbox});
                    const controller = new AbortController();
                    const timeout = setTimeout(() => controller.abort(), 10000);
                    let response;
                    try {
                        response = await fetch(inboxUrl, {method: 'POST', body, credentials: 'same-origin', cache: 'no-store', signal: controller.signal});
                    } finally { clearTimeout(timeout); }
                    if ([401, 403].includes(response.status) || response.redirected) {
                        inbox.replaceChildren();
                        inbox.dataset.chatInbox = '';
                        return;
                    }
                    if (!response.ok) return;
                    const data = await response.json();
                    if (!changedWhileLoading && data.ok && typeof data.html === 'string') {
                        const focus = inbox.contains(document.activeElement) ? document.activeElement.href : null;
                        const scroll = inbox.scrollTop;
                        inbox.innerHTML = data.html;
                        inbox.dataset.chatInbox = data.version;
                        highlightCurrent();
                        if (focus) Array.from(inbox.querySelectorAll('a')).find(link => link.href === focus)?.focus({preventScroll: true});
                        inbox.scrollTop = scroll;
                    }
                } catch (e) { /* Keep the list while the connection recovers. */ }
                finally {
                    loading = false;
                    if (!document.hidden) timer = setTimeout(refreshInbox, changedWhileLoading ? 0 : inboxDelay());
                    changedWhileLoading = false;
                }
            }
            timer = setTimeout(refreshInbox, inboxDelay());
            document.addEventListener('visibilitychange', refreshInbox);
            root.addEventListener('ustar-chat-list-changed', () => {
                if (loading) changedWhileLoading = true;
                else refreshInbox();
            });
            root.querySelector('[data-chat-sidebar-toggle]')?.addEventListener('click', () => {
                queueMicrotask(() => { if (inbox.getClientRects().length) refreshInbox(); });
            });

            const listSearch = root.querySelector('[data-chat-list-search]');
            const listToggle = root.querySelector('[data-chat-list-search-toggle]');
            if (listSearch && listToggle) {
                const input = listSearch.querySelector('input[type=search]');
                const results = root.querySelector('[data-chat-search-results]');
                const status = root.querySelector('[data-chat-search-status]');
                const fallback = listSearch.querySelector('[data-search-fallback]');
                let pending, request;
                let composing = false;
                const setStatus = message => {
                    status.textContent = message;
                    status.hidden = !message;
                };
                const update = (delay = 225) => {
                    clearTimeout(pending);
                    request?.abort();
                    fallback.hidden = true;
                    const query = input.value.trim();
                    const searching = !listSearch.hidden && Array.from(query).length >= 2;
                    results.hidden = !searching;
                    inbox.hidden = searching;
                    results.replaceChildren();
                    if (!searching) {
                        results.removeAttribute('aria-busy');
                        setStatus(query ? 'Введите хотя бы два символа.' : '');
                        if (!inbox.dataset.chatInbox) refreshInbox();
                        return;
                    }
                    results.setAttribute('aria-busy', 'true');
                    setStatus('Ищем…');
                    pending = setTimeout(async () => {
                        const current = new AbortController();
                        request = current;
                        const timeout = setTimeout(() => current.abort(), 10000);
                        const body = new URLSearchParams({action: 'inboxsearch', q: query, listoffset: '0',
                            sesskey: root.dataset.sesskey});
                        try {
                            const response = await fetch(inboxUrl, {method: 'POST', body, cache: 'no-store',
                                credentials: 'same-origin', signal: current.signal});
                            if (!response.ok || response.redirected) throw new Error();
                            const data = await response.json();
                            if (!data.ok || typeof data.html !== 'string') throw new Error();
                            if (request !== current || current.signal.aborted) return;
                            results.innerHTML = data.html;
                            highlightCurrent(results);
                            setStatus('');
                        } catch (error) {
                            if (request === current) {
                                setStatus('Поиск недоступен. Повторите попытку.');
                                fallback.hidden = false;
                            }
                        } finally {
                            clearTimeout(timeout);
                            if (request === current) results.removeAttribute('aria-busy');
                        }
                    }, delay);
                    request = null;
                };
                const setOpen = open => {
                    listSearch.hidden = !open;
                    listToggle.setAttribute('aria-expanded', String(open));
                    if (open) {
                        input.focus({preventScroll: true});
                    } else {
                        input.value = '';
                        update();
                        listToggle.focus({preventScroll: true});
                    }
                };
                listToggle.hidden = false;
                listSearch.hidden = listToggle.getAttribute('aria-expanded') !== 'true';
                fallback.hidden = true;
                highlightCurrent(results);
                listToggle.addEventListener('click', () => {
                    listToggle.parentElement.querySelectorAll('details[open]').forEach(details => { details.open = false; });
                    setOpen(listSearch.hidden);
                });
                listSearch.addEventListener('input', () => { if (!composing) update(); });
                input.addEventListener('compositionstart', () => { composing = true; });
                input.addEventListener('compositionend', () => { composing = false; update(); });
                listSearch.addEventListener('submit', event => {
                    if (event.submitter === fallback && !fallback.hidden) return;
                    event.preventDefault();
                    if (!composing) update(0);
                });
                root.querySelector('.u-messenger-list').addEventListener('keydown', event => {
                    if (event.key === 'Escape' && !listSearch.hidden) {
                        event.preventDefault();
                        setOpen(false);
                    }
                });
            }
        }
        root.addEventListener('toggle', event => {
            const menu = event.target;
            if (!menu.matches('.u-chat-message-menu')) return;
            const previous = menu.querySelector('[data-chat-menu-items]');
            if (previous) previous.remove();
            if (!menu.open) return;
            const actions = document.createElement('div');
            actions.dataset.chatMenuItems = '';
            const options = [['reply', 'Ответить'], ['pin', 'Закрепить']];
            if (menu.hasAttribute('data-chat-edit')) options.splice(1, 0, ['edit', 'Изменить']);
            options.forEach(([action, label]) => {
                const button = document.createElement('button');
                button.type = 'button';
                button.dataset.chatMessageAction = action;
                button.textContent = label;
                actions.append(button);
            });
            menu.append(actions);
        }, true);
        root.addEventListener('click', event => {
            const jump = event.target.closest('[data-chat-jump]');
            if (!jump || !jump.dataset.chatJump || !items) return;
            const target = Array.from(items.children).find(node => node.dataset.messageId === jump.dataset.chatJump);
            if (target) {
                target.tabIndex = -1;
                target.focus({preventScroll: true});
                target.scrollIntoView({block: 'nearest'});
            } else if (root.dataset.chatOpen) {
                const address = new URL(root.dataset.chatOpen, location.href);
                address.searchParams.set('focus', jump.dataset.chatJump);
                location.assign(address);
            }
        });
        function sizePanel() {
            if (!panel || frame) return;
            frame = requestAnimationFrame(() => {
                const viewport = window.visualViewport;
                const height = viewport ? viewport.height : window.innerHeight;
                const bottom = document.querySelector('.u-bottomnav');
                const active = document.activeElement;
                const keyboard = viewport && panel.classList.contains('has-current')
                    && active && root.contains(active) && active.matches('input,textarea')
                    && matchMedia('(max-width: 767px), (pointer: coarse)').matches
                    && viewport.scale < 1.15 && innerHeight - viewport.height > 70;
                document.body.classList.toggle('u-chat-keyboard', Boolean(keyboard));
                const reserve = !keyboard && bottom && getComputedStyle(bottom).display !== 'none'
                    ? bottom.getBoundingClientRect().height : 0;
                const available = keyboard ? height
                    : height + (viewport?.offsetTop || 0) - Math.max(0, panel.getBoundingClientRect().top) - reserve;
                if (keyboard) {
                    panel.style.setProperty('--chat-visible-top', viewport.offsetTop + 'px');
                    panel.style.setProperty('--chat-visible-left', viewport.offsetLeft + 'px');
                    panel.style.setProperty('--chat-visible-width', viewport.width + 'px');
                }
                panel.style.setProperty('--chat-height', Math.max(0, available) + 'px');
                frame = 0;
            });
        }
        if (panel) {
            sizePanel();
            window.addEventListener('resize', sizePanel);
            window.addEventListener('scroll', sizePanel, {passive: true});
            if (window.visualViewport) {
                window.visualViewport.addEventListener('resize', sizePanel);
                window.visualViewport.addEventListener('scroll', sizePanel, {passive: true});
            }
            root.addEventListener('focusin', sizePanel);
            root.addEventListener('focusout', sizePanel);
            const topbar = document.querySelector('.u-topbar');
            if (topbar && window.ResizeObserver) new ResizeObserver(sizePanel).observe(topbar);
        }
        const atEnd = () => thread.scrollHeight - thread.scrollTop - thread.clientHeight < 85;
        const jumpToLatest = root.querySelector('[data-chat-latest]');
        let following = canpoll;
        let pendingIncoming = false;
        let historyHeight = 0;
        let viewportHeight = 0;
        const syncLatestButton = () => {
            if (!jumpToLatest) return;
            jumpToLatest.hidden = following || stopped;
            jumpToLatest.textContent = pendingIncoming ? 'Новые сообщения ↓' : 'К последним ↓';
        };
        function latest() {
            following = true;
            pendingIncoming = false;
            historyHeight = thread.scrollHeight;
            viewportHeight = thread.clientHeight;
            thread.scrollTop = historyHeight;
            syncLatestButton();
        }
        function syncHistorySize() {
            if (following) latest();
            else {
                historyHeight = thread.scrollHeight;
                viewportHeight = thread.clientHeight;
            }
        }
        const ids = () => Array.from(items.children, item => item.dataset.messageId);
        const sidebarToggle = root.querySelector('[data-chat-sidebar-toggle]');
        if (sidebarToggle && panel && thread) {
            const key = 'ustar.chat.sidebar.' + location.pathname + '.' + root.dataset.chatViewer;
            const setSidebar = collapsed => {
                const label = collapsed ? 'Показать список чатов' : 'Свернуть список чатов';
                panel.classList.toggle('is-sidebar-collapsed', collapsed);
                sidebarToggle.setAttribute('aria-expanded', String(!collapsed));
                sidebarToggle.setAttribute('aria-label', label);
                sidebarToggle.title = label;
            };
            try { setSidebar(localStorage.getItem(key) === '1'); } catch (e) { /* View still works without storage. */ }
            sidebarToggle.hidden = false;
            sidebarToggle.addEventListener('click', () => {
                const collapsed = !panel.classList.contains('is-sidebar-collapsed');
                const follow = canpoll && following;
                setSidebar(collapsed);
                if (follow) latest();
                try { localStorage.setItem(key, collapsed ? '1' : '0'); } catch (e) { /* View still works without storage. */ }
            });
        }
        const create = root.querySelector('[data-chat-create]');
        if (create) {
            create.addEventListener('keydown', event => {
                if (event.key === 'Escape' && create.open) {
                    event.preventDefault();
                    create.open = false;
                    create.querySelector('summary').focus({preventScroll: true});
                }
            });
        }
        if (items) {
            const replaceThumbnail = image => {
                const label = document.createElement('span');
                label.className = 'u-chat-download';
                label.textContent = 'Открыть изображение';
                image.replaceWith(label);
            };
            items.addEventListener('error', event => {
                if (event.target.matches('[data-chat-thumbnail]')) replaceThumbnail(event.target);
            }, true);
            items.querySelectorAll('[data-chat-thumbnail]').forEach(image => {
                if (image.complete && !image.naturalWidth) replaceThumbnail(image);
            });
        }
        if (canpoll) {
            latest();
            thread.addEventListener('scroll', () => {
                // Layout changes can emit a scroll event before ResizeObserver delivers its entry.
                if (historyHeight !== thread.scrollHeight || viewportHeight !== thread.clientHeight) {
                    syncHistorySize();
                    return;
                }
                following = atEnd();
                if (following) pendingIncoming = false;
                syncLatestButton();
            }, {passive: true});
            if (window.ResizeObserver) {
                const historyResize = new ResizeObserver(syncHistorySize);
                historyResize.observe(thread);
                historyResize.observe(items);
            }
            jumpToLatest?.addEventListener('click', () => {
                latest();
                thread.focus({preventScroll: true});
                schedule(0);
            });
        }
        function addWindow(body) {
            body.append('delta', '1');
            if (presence && Date.now() >= nextPresence) {
                body.append('presence', '1');
                nextPresence = Date.now() + 30000;
            }
            Array.from(items.children).forEach(node => {
                const id = node.dataset.messageId;
                body.append('known[]', id);
                if (node.dataset.quoteVersion) body.append('quotes[' + id + ']', node.dataset.quoteVersion);
                if (Number(node.dataset.messageRevision)) body.append('revisions[' + id + ']', node.dataset.messageRevision);
            });
        }
        function updateSendPermission(cansend) {
            if (!form || cansend === undefined) return;
            const send = form.querySelector('button[type=submit]');
            const permissionChanged = maySend !== cansend;
            maySend = cansend;
            if (permissionChanged) enhance();
            send.disabled = busy || !maySend;
            if (!cansend) form.querySelector('[data-chat-status]').textContent = 'Отправка в этот чат недоступна.';
        }
        function updateReceipts(receipts) {
            if (!receipts) return;
            for (const message of items.children) {
                const button = message.querySelector('[data-chat-receipt]');
                const seen = receipts[message.dataset.messageId];
                if (button && typeof seen === 'boolean') {
                    button.classList.toggle('is-read', seen);
                    button.setAttribute('aria-label', (seen ? 'Прочитано' : 'Отправлено') + '. Сведения о сообщении');
                }
            }
        }
        function updateFeedCard(message, card) {
            const holder = message.querySelector('[data-chat-feed-card]');
            if (!holder) return;
            const key = JSON.stringify(card);
            if (holder.dataset.card === key) return;
            holder.dataset.card = key;
            holder.hidden = !card;
            holder.replaceChildren();
            if (!card) return;
            const label = document.createElement(card.url ? 'a' : 'span');
            label.className = 'u-chat-feed-card';
            if (card.url) label.href = card.url;
            const title = document.createElement('strong');
            title.textContent = card.title;
            label.append(title);
            if (card.text) {
                const text = document.createElement('span');
                text.textContent = card.text;
                label.append(text);
            }
            holder.append(label);
        }
        function updateConversationStatus(data) {
            if (presence && typeof data.presence === 'string') {
                presence.textContent = data.presence;
                presence.hidden = !data.presence;
            }
            for (const message of items.children) {
                const id = message.dataset.messageId;
                if (data.reactions && !reacting.has(id)) renderReactions(message, data.reactions[id] || []);
                if (data.feedcards) updateFeedCard(message, data.feedcards[id] || null);
            }
        }
        function apply(data, sent) {
            if (!items || !data.delta) return false;
            const wanted = data.ids.map(String), existing = ids();
            if (Object.prototype.hasOwnProperty.call(data, 'pin')) showPin(data.pin);
            if (threadPin && params.taskid) threadPin.hidden = !wanted.length;
            const changed = wanted.join(',') !== existing.join(',') || !!data.html;
            updateSendPermission(data.cansend);
            older.hidden = !data.olderurl;
            if (data.olderurl) older.href = data.olderurl;
            if (!changed) {
                updateReceipts(data.receipts);
                updateConversationStatus(data);
                return false;
            }
            const follow = sent || following;
            const top = thread.getBoundingClientRect().top;
            const anchor = follow ? null : Array.from(items.children).find(node =>
                wanted.includes(node.dataset.messageId) && node.getBoundingClientRect().bottom > top);
            const anchorTop = anchor && anchor.getBoundingClientRect().top;
            const nodes = new Map(Array.from(items.children, node => [node.dataset.messageId, node]));
            const added = document.createElement('template');
            added.innerHTML = data.html;
            added.content.querySelectorAll('[data-message-id]').forEach(node => {
                const previous = nodes.get(node.dataset.messageId);
                if (previous && previous.isConnected) previous.replaceWith(node);
                nodes.set(node.dataset.messageId, node);
            });
            const kept = new Set(wanted);
            Array.from(items.children).forEach(node => { if (!kept.has(node.dataset.messageId)) node.remove(); });
            let next = items.firstElementChild;
            wanted.forEach(id => {
                const node = nodes.get(id);
                if (!node) return;
                if (node !== next) items.insertBefore(node, next);
                next = node.nextElementSibling;
            });
            empty.hidden = !!wanted.length;
            updateReceipts(data.receipts);
            updateConversationStatus(data);
            enhance();
            if (follow) {
                latest();
            } else {
                if (anchor && anchor.isConnected) thread.scrollTop += anchor.getBoundingClientRect().top - anchorTop;
                syncHistorySize();
                const displayed = new Set(existing);
                if (wanted.some(id => !displayed.has(id))) pendingIncoming = true;
                syncLatestButton();
            }
            return true;
        }
        function schedule(ms) {
            clearTimeout(tick);
            if (canpoll && onscreen && !document.hidden && !stopped) tick = setTimeout(poll, ms);
        }
        function revoke() {
            stopped = true;
            connection.hidden = true;
            clearDetails();
            syncLatestButton();
            // Remove the already displayed conversation when the server reports it is no longer available.
            items.replaceChildren();
            showPin(null);
            if (threadPin) threadPin.hidden = true;
            older.hidden = true;
            empty.hidden = false;
            empty.textContent = 'Чат недоступен. Откройте список диалогов, чтобы обновить доступ.';
            if (form) {
                updateSendPermission(false);
                form.querySelector('textarea').disabled = true;
                form.hidden = true;
            }
        }
        async function poll() {
            if (busy || refresh) {
                schedule(delay);
                return;
            }
            const controller = new AbortController();
            refresh = controller;
            let timedOut = false;
            const timer = setTimeout(() => { timedOut = true; controller.abort(); }, 10000);
            const body = new URLSearchParams({...params, action: 'poll', sesskey: root.dataset.sesskey, read: Number(following && atEnd())});
            addWindow(body);
            try {
                const response = await fetch(root.dataset.api, {method: 'POST', credentials: 'same-origin', signal: controller.signal,
                    cache: 'no-store', headers: {Accept: 'application/json'}, body});
                if (busy || controller.signal.aborted) return;
                if (response.status === 403 || response.status === 401 || response.redirected) {
                    revoke();
                    return;
                }
                const data = await response.json();
                if (response.ok && data.ok && !busy && !controller.signal.aborted) {
                    connection.hidden = true;
                    apply(data, false);
                    delay = liveInterval + Math.random() * 400;
                } else {
                    showConnectionIssue();
                    delay = Math.min(8000, delay * 2);
                }
            } catch (e) {
                if (timedOut || !controller.signal.aborted) {
                    showConnectionIssue();
                    delay = Math.min(8000, delay * 2);
                }
            } finally {
                clearTimeout(timer);
                refresh = null;
                schedule(delay);
            }
        }
        if (canpoll) {
            if (!panel && window.IntersectionObserver) {
                new IntersectionObserver(entries => {
                    onscreen = entries.some(entry => entry.isIntersecting);
                    if (!onscreen && refresh) refresh.abort();
                    schedule(onscreen ? 0 : delay);
                }).observe(root);
            } else {
                onscreen = true;
                schedule(0);
            }
            const resume = () => {
                delay = liveInterval;
                if (!refresh) schedule(0);
            };
            window.addEventListener('online', resume);
            window.addEventListener('pageshow', resume);
            window.addEventListener('focus', resume);
            document.addEventListener('visibilitychange', () => {
                if (document.hidden && refresh) refresh.abort();
                schedule(document.hidden ? delay : 0);
            });
        }
        if (form) {
            function requestId() { return Array.from(crypto.getRandomValues(new Uint8Array(16)),function(n){return n.toString(16).padStart(2,'0');}).join(''); }
            function resetContext(restoreEdit) {
                if (edit) {
                    composerText.value = restoreEdit ? edit.draft : '';
                    edit = null;
                }
                files.disabled = false;
                reply.value = '0';
                draftContext.hidden = true;
                form.querySelector('[name=requestid]').value = requestId();
            }
            async function mutate(action, messageId, text = '', revision = 0) {
                if (busy || !maySend) return false;
                const send = form.querySelector('button[type=submit]');
                const body = new URLSearchParams({...params, action, sesskey: root.dataset.sesskey,
                    messageid: messageId, message: text, revision});
                addWindow(body);
                busy = true;
                send.disabled = true;
                const controller = new AbortController();
                const timeout = setTimeout(() => controller.abort(), 15000);
                if (refresh) refresh.abort();
                try {
                    const response = await fetch(root.dataset.api, {method: 'POST', credentials: 'same-origin', body,
                        signal: controller.signal});
                    if (response.status === 401 || response.status === 403 || response.redirected) {
                        revoke();
                        return false;
                    }
                    const data = await response.json();
                    if (!response.ok || !data.ok) throw new Error(data.error || 'Действие не выполнено.');
                    apply(data, false);
                    status.textContent = action === 'edit' ? 'Изменение сохранено.' :
                        action === 'pin' ? 'Сообщение закреплено.' : 'Сообщение откреплено.';
                    return true;
                } catch (e) {
                    status.textContent = controller.signal.aborted
                        ? 'Ответ сервера не получен. Проверьте состояние сообщения перед повтором.'
                        : 'Не удалось сохранить изменение. ' + (e instanceof TypeError || e instanceof SyntaxError
                            ? 'Проверьте подключение.' : e.message);
                    return false;
                } finally {
                    clearTimeout(timeout);
                    busy = false;
                    send.disabled = !maySend;
                    schedule(delay);
                }
            }
            var files = form.querySelector('input[type=file]'), status = form.querySelector('[data-chat-status]');
            var previews = form.querySelector('[data-chat-uploads]'), progress = form.querySelector('progress');
            var objects = [];
            setupEmoji(form, composerText, status);
            const resizeComposer = setupComposerSize(form, composerText);
            function startReply(message) {
                if (busy || !maySend) return;
                resetContext(true);
                draftContext.hidden = false;
                reply.value = message.dataset.messageId;
                const text = message.querySelector('[data-message-text]')?.textContent.trim().slice(0, 100) || 'Вложения';
                draftLabel.textContent = 'Ответ · ' + message.querySelector('[data-message-author]').textContent + ' · ' + text;
                resizeComposer();
                composerText.focus({preventScroll: true});
            }
            setupReplySwipe(thread, startReply);
            draftContext.querySelector('[data-chat-cancel]').addEventListener('click', () => {
                if (busy) return;
                resetContext(true);
                resizeComposer();
                composerText.focus({preventScroll: true});
            });
            root.addEventListener('click', event => {
                const button = event.target.closest('[data-chat-message-action], [data-chat-unpin]');
                if (!button || busy) return;
                if (!maySend) return;
                if (button.hasAttribute('data-chat-unpin')) {
                    mutate('unpin', pin.querySelector('[data-chat-pin-text]').dataset.chatJump);
                    return;
                }
                const message = button.closest('[data-message-id]');
                const menu = button.closest('details');
                menu.open = false;
                const action = button.dataset.chatMessageAction;
                if (action === 'pin') {
                    mutate('pin', message.dataset.messageId);
                    return;
                }
                if (action === 'reply') {
                    startReply(message);
                    return;
                }
                resetContext(true);
                draftContext.hidden = false;
                edit = {id: message.dataset.messageId, revision: message.dataset.messageRevision, draft: composerText.value};
                composerText.value = menu.dataset.chatEdit;
                files.disabled = true;
                draftLabel.textContent = 'Редактирование сообщения';
                resizeComposer();
                composerText.focus({preventScroll: true});
            });
            let attachments = [];
            const imageExtensions = {'image/jpeg': 'jpg', 'image/png': 'png', 'image/gif': 'gif', 'image/webp': 'webp'};
            const sendId = form.querySelector('[name=requestid]');
            function fileError(list) {
                const total = list.reduce((sum, file) => sum + file.size, 0);
                if (list.length > 5) return 'Выберите не более 5 файлов.';
                if (list.some(function (file) { return file.size > Number(form.dataset.maxbytes) || file.size === 0; })) return 'Файл пустой или превышает допустимый размер.';
                if (total > 50 * 1024 * 1024 || Number(form.dataset.maxpostbytes) > 0 && total + 8192 > Number(form.dataset.maxpostbytes)) return 'Вложения слишком велики для одной отправки. Отправьте их отдельными сообщениями.';
                return '';
            }
            function showFiles() {
                objects.forEach(URL.revokeObjectURL); objects = []; previews.replaceChildren();
                attachments.forEach(function (file, index) {
                    var chip = document.createElement('div'); chip.className = 'u-chat-upload';
                    if (Object.hasOwn(imageExtensions, file.type)) {
                        var img = document.createElement('img'); img.alt = ''; img.src = URL.createObjectURL(file); objects.push(img.src); chip.append(img);
                    }
                    var label = document.createElement('span'); label.textContent = file.name; chip.append(label);
                    var remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '×'; remove.setAttribute('aria-label', 'Убрать ' + file.name);
                    remove.addEventListener('click', function () {
                        if (busy || edit) return;
                        attachments.splice(index, 1);
                        sendId.value = requestId();
                        showFiles();
                    }); chip.append(remove); previews.append(chip);
                });
                status.textContent = '';
                sizePanel();
            }
            function appendFiles(list, pasted = false) {
                if (busy || !maySend || !list.length) return;
                if (edit) {
                    status.textContent = 'Завершите редактирование, чтобы добавить вложение.';
                    return;
                }
                const problem = fileError(attachments.concat(list));
                if (problem) {
                    status.textContent = problem;
                    return;
                }
                const names = new Set(attachments.map(file => file.name));
                const additions = list.map(file => {
                    const ending = file.name.lastIndexOf('.');
                    const base = pasted ? 'Из буфера' : (ending > 0 ? file.name.slice(0, ending) : file.name);
                    const extension = pasted ? '.' + imageExtensions[file.type] : (ending > 0 ? file.name.slice(ending) : '');
                    let name = base + extension;
                    for (let count = 2; names.has(name); count++) name = base + ' (' + count + ')' + extension;
                    names.add(name);
                    return name === file.name ? file : new File([file], name, {type: file.type, lastModified: file.lastModified});
                });
                attachments = attachments.concat(additions);
                sendId.value = requestId();
                showFiles();
            }
            files.addEventListener('change', () => {
                const list = Array.from(files.files);
                files.value = '';
                appendFiles(list);
            });
            composerText.addEventListener('paste', event => {
                const clipboard = event.clipboardData;
                if (!clipboard) return;
                const pictures = Array.from(clipboard.files || []).filter(file => Object.hasOwn(imageExtensions, file.type));
                if (!pictures.length) {
                    for (const item of clipboard.items || []) {
                        if (item.kind === 'file' && Object.hasOwn(imageExtensions, item.type)) {
                            const file = item.getAsFile();
                            if (file) pictures.push(file);
                        }
                    }
                }
                if (!pictures.length) return;
                event.preventDefault();
                appendFiles(pictures, true);
            });
            form.querySelector('textarea').addEventListener('input', function () { if (!busy) form.querySelector('[name=requestid]').value = requestId(); });
            form.querySelector('textarea').addEventListener('keydown', function (event) {
                if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229
                        || window.matchMedia('(pointer: coarse)').matches) return;
                event.preventDefault();
                if (!busy && !event.repeat && maySend) form.requestSubmit();
            });
            form.addEventListener('submit', function (event) {
                event.preventDefault(); if (busy || !maySend) return;
                var text = form.querySelector('textarea');
                if (edit) {
                    if (!text.value.trim()) {
                        status.textContent = 'Напишите сообщение.';
                        return;
                    }
                    text.readOnly = true;
                    mutate('edit', edit.id, text.value, edit.revision).then(saved => {
                        if (saved) { resetContext(true); resizeComposer(); }
                        text.readOnly = false;
                    });
                    return;
                }
                var problem = fileError(attachments);
                if (!text.value.trim() && !attachments.length) problem = 'Напишите сообщение или приложите файл.';
                if (problem) { status.textContent = problem; return; }
                busy = true; status.textContent = 'Отправляем…'; progress.hidden = !attachments.length; progress.value = 0;
                if (refresh) refresh.abort();
                var body = new FormData(form), xhr = new XMLHttpRequest();
                body.delete(files.name);
                attachments.forEach(file => body.append(files.name, file));
                addWindow(body);
                var send = form.querySelector('button[type=submit]'); send.disabled = true; files.disabled = true; text.readOnly = true;
                xhr.open('POST', root.dataset.api); xhr.timeout = 120000; xhr.setRequestHeader('Accept', 'application/json');
                xhr.upload.addEventListener('progress', function (e) { if (e.lengthComputable) progress.value = Math.round(100 * e.loaded / e.total); });
                xhr.onload = function () {
                    try {
                        if (xhr.status === 401 || xhr.status === 403 || xhr.responseURL && new URL(xhr.responseURL).pathname !== new URL(root.dataset.api, location.href).pathname) {
                            revoke();
                            return;
                        }
                        var data = JSON.parse(xhr.responseText);
                        if (xhr.status < 200 || xhr.status >= 300 || !data.ok) throw new Error(data.error || 'Не удалось отправить сообщение.');
                        text.value = '';
                        attachments = [];
                        resetContext(false);
                        resizeComposer(true);
                        showFiles(); apply(data, true); status.textContent = 'Сообщение отправлено.';
                    } catch (e) { status.textContent = e instanceof SyntaxError
                        ? 'Ответ сервера не распознан. Текст и файлы сохранены в этой вкладке.' : e.message; }
                };
                xhr.onerror = xhr.ontimeout = function () { status.textContent = 'Ответ сервера не получен. Текст и файлы остаются в этой вкладке. Повторите отправку.'; };
                xhr.onloadend = function () {
                    busy = false;
                    if (!stopped) { send.disabled = !maySend; files.disabled = false; text.readOnly = false; }
                    progress.hidden = true; sizePanel(); schedule(liveInterval);
                };
                xhr.send(body);
            });
        }
        function initPicker(picker) {
            if (picker.dataset.pickerBound) return;
            picker.dataset.pickerBound = '1';
            const channel = picker.dataset.channelPicker;
            const add = picker.querySelector('[data-channel-add]');
            const create = picker.querySelector('[data-chat-create-submit]');
            const createStatus = picker.querySelector('[data-chat-create-status]');
            var input = picker.querySelector('[data-chat-person-search]'), results = picker.querySelector('[data-chat-person-results]');
            var selected = picker.querySelector('[data-chat-selected]'), people = new Map(), timer, controller;
            function renderSelected() {
                selected.replaceChildren(); people.forEach(function (person) {
                    var chip = document.createElement('label'); chip.className = 'u-chat-person';
                    var hidden = document.createElement('input'); hidden.type = 'hidden'; hidden.name = 'members[]'; hidden.value = person.id;
                    var name = document.createElement('span'); name.textContent = person.fullname;
                    var remove = document.createElement('button'); remove.type = 'button'; remove.textContent = '×'; remove.setAttribute('aria-label', 'Убрать ' + person.fullname);
                    remove.addEventListener('click', function () { people.delete(person.id); renderSelected(); }); chip.append(hidden, name, remove); selected.append(chip);
                });
                if (add) add.disabled = people.size === 0;
                if (create) {
                    create.disabled = people.size < 2 || people.size > 99;
                    if (createStatus) {
                        createStatus.textContent = people.size < 2 ? 'Выберите не менее двух коллег.'
                            : people.size > 99 ? 'Выберите не более 99 коллег.' : 'Выбрано коллег: ' + people.size;
                    }
                }
                sizePanel();
            }
            if (create) {
                renderSelected();
                // The server still checks the distinct members, their eligibility and the group limit.
                picker.addEventListener('submit', event => {
                    if (people.size < 2 || people.size > 99) event.preventDefault();
                });
            }
            const department = picker.querySelector('[data-chat-department]');
            if (department) department.addEventListener('change', async () => {
                const id = department.value;
                if (!id) return;
                department.disabled = true;
                results.textContent = 'Загружаем отдел…';
                try {
                    const response = await fetch(root.dataset.api, {method: 'POST', credentials: 'same-origin',
                        body: new URLSearchParams({action: 'department', departmentid: id, sesskey: root.dataset.sesskey})});
                    const data = await response.json();
                    if (!response.ok || !data.ok) throw new Error();
                    data.users.forEach(person => people.set(person.id, person));
                    renderSelected();
                    results.textContent = data.users.length ? 'Проверьте участников перед созданием чата.' : 'Доступных коллег в отделе нет.';
                } catch (error) {
                    results.textContent = 'Отдел загрузить не удалось. Попробуйте ещё раз или выберите коллег вручную.';
                } finally {
                    department.disabled = false;
                    department.value = '';
                }
            });
            input.addEventListener('input', function () {
                clearTimeout(timer); if (controller) controller.abort();
                var query = input.value.trim(); results.replaceChildren(); if (query.length < 2) return;
                timer = setTimeout(async function () {
                    const request = new AbortController();
                    controller = request; results.textContent = 'Ищем…';
                    try {
                        const params = {action: 'search', q: query, sesskey: root.dataset.sesskey};
                        if (channel !== undefined) {
                            params.action = 'channelpeople';
                            params.conversationid = channel;
                        }
                        var response = await fetch(root.dataset.api, {method:'POST', credentials:'same-origin', signal:request.signal,
                            body:new URLSearchParams(params)});
                        var data = await response.json(); if (!response.ok || !data.ok) throw new Error();
                        if (controller !== request || input.value.trim() !== query) return;
                        results.replaceChildren();
                        data.users.forEach(function (person) {
                            var button = document.createElement('button'); button.type = 'button'; button.className = 'u-search-person'; button.textContent = person.fullname;
                            button.addEventListener('click', function () { people.set(person.id, person); renderSelected(); input.value = ''; results.replaceChildren(); input.focus(); }); results.append(button);
                        }); if (!data.users.length) results.textContent = 'Доступные коллеги не найдены.';
                    } catch (e) { if (e.name !== 'AbortError' && controller === request) results.textContent = 'Поиск недоступен. Попробуйте ещё раз.'; }
                }, 250);
            });
        }
        root.querySelectorAll('[data-chat-picker]').forEach(initPicker);
        initChannelEditor(root, initPicker);
    }

    function initChannelEditor(root, initPicker) {
        const dialog = root.querySelector('[data-channel-editor]');
        if (!dialog || !dialog.showModal) return;
        const opener = root.querySelector('[data-channel-open]');
        const closer = dialog.querySelector('[data-channel-close]');
        const content = dialog.querySelector('[data-channel-content]');
        const feedback = dialog.querySelector('[data-channel-feedback]');
        let busy = false;
        const viewport = window.visualViewport;
        function fitViewport() {
            if (!dialog.open || !viewport) return;
            dialog.style.setProperty('--channel-visible-height', Math.floor(viewport.height) + 'px');
            dialog.style.setProperty('--channel-visible-top', Math.floor(viewport.offsetTop) + 'px');
        }
        viewport?.addEventListener('resize', fitViewport);
        viewport?.addEventListener('scroll', fitViewport);

        async function update(form = null) {
            if (busy) return;
            busy = true;
            dialog.setAttribute('aria-busy', 'true');
            feedback.textContent = form ? 'Сохраняем…' : 'Загружаем настройки…';
            const body = new URLSearchParams(form ? new FormData(form) : undefined);
            body.set('action', 'channelsettings');
            body.set('conversationid', root.dataset.conversation);
            body.set('sesskey', root.dataset.sesskey);
            const controller = new AbortController();
            const timer = setTimeout(() => controller.abort(), 12000);
            const top = content.scrollTop;
            try {
                const response = await fetch(root.dataset.api, {
                    method: 'POST', credentials: 'same-origin', body, signal: controller.signal,
                });
                const result = await response.json();
                if (!response.ok || !result.ok) {
                    feedback.textContent = result.error || 'Настройки канала недоступны.';
                    return;
                }
                content.innerHTML = result.html;
                content.querySelectorAll('[data-chat-picker]').forEach(initPicker);
                content.scrollTop = top;
                feedback.textContent = result.notice || '';
                const title = root.querySelector('.u-chat-thread-title h2');
                title.textContent = result.title;
                title.title = result.title;
                // Use the canonical title returned by the successful settings request, not the submitted text.
                root.querySelectorAll('[data-chat-inbox] [data-conversation-id], [data-chat-search-results] [data-conversation-id]')
                    .forEach(row => {
                        if (row.dataset.conversationId !== root.dataset.conversation) return;
                        const label = row.querySelector('.u-chat-row-title strong');
                        if (label) label.textContent = result.title;
                    });
                if (form) root.dispatchEvent(new Event('ustar-chat-list-changed'));
                if (form && dialog.open) feedback.focus({preventScroll: true});
            } catch (e) {
                feedback.textContent = 'Связь с сервером прервалась. Откройте настройки снова, чтобы проверить результат.';
            } finally {
                clearTimeout(timer);
                dialog.removeAttribute('aria-busy');
                busy = false;
            }
        }

        if (dialog.open) {
            dialog.removeAttribute('open');
            dialog.showModal();
            fitViewport();
        }
        opener.addEventListener('click', event => {
            if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
            event.preventDefault();
            if (!dialog.open) dialog.showModal();
            fitViewport();
            if (!busy) {
                content.replaceChildren();
                update();
            }
        });
        closer.addEventListener('click', () => dialog.close());
        dialog.addEventListener('close', () => opener.focus());
        dialog.addEventListener('submit', event => {
            if (!event.target.matches('[data-channel-form]')) return;
            event.preventDefault();
            update(event.target);
        });
    }

    function boot() { document.querySelectorAll('[data-chat-root]').forEach(init); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
}());

// Move the existing controls with their handlers and CSRF fields intact.
function initThreadActions() {
    const head = document.querySelector('.u-thread-head');
    const title = head?.querySelector('.u-chat-thread-title');
    if (!title || typeof window.matchMedia !== 'function') return;
    const actions = [];
    for (let node = title.nextElementSibling; node; node = node.nextElementSibling) {
        if (!node.matches('.u-chat-task-link,[data-channel-open]')) actions.push(node);
    }
    const menu = document.createElement('details');
    menu.className = 'u-thread-more';
    menu.innerHTML = '<summary aria-label="Действия чата">•••</summary><div></div>';
    const panel = menu.lastElementChild;
    const close = () => { menu.open = false; };
    const mobile = matchMedia('(max-width: 767px)');
    function layout() {
        close();
        if (mobile.matches) {
            head.append(menu);
            panel.append(...actions);
        } else {
            head.append(...actions);
            menu.remove();
        }
    }
    layout();
    if (mobile.addEventListener) mobile.addEventListener('change', layout);
    else mobile.addListener(layout);
    document.addEventListener('click', e => {
        if (!menu.contains(e.target) || e.target.closest('button,a')) close();
    });
    menu.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            close();
            menu.firstElementChild.focus();
        }
    });
}
if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initThreadActions);
else initThreadActions();
