/** Small progressive enhancements for the Moodle-native feed. */
(function() {
    'use strict';

    function ready() {
        var publisher = document.getElementById('feed-publisher');
        if (publisher) {
            var updateFields = function() {
                document.querySelectorAll('[data-feed-publisher-field]').forEach(function(field) {
                    field.hidden = field.dataset.feedPublisherField !== publisher.value;
                    field.querySelectorAll('select').forEach(function(select) {
                        select.disabled = field.hidden;
                        select.required = !field.hidden;
                    });
                });
            };
            publisher.addEventListener('change', updateFields);
            updateFields();
        }

        var audience = document.querySelector('[data-feed-audience]');
        if (publisher && audience) {
            var modes = audience.querySelectorAll('input[name="audiencemode"]');
            var panels = audience.querySelectorAll('[data-feed-audience-options]');
            var updateAudience = function() {
                audience.hidden = publisher.value === 'department';
                modes.forEach(function(mode) {
                    var label = mode.closest('[data-feed-mode-for]');
                    var allowed = label.dataset.feedModeFor === 'both' ||
                        label.dataset.feedModeFor === publisher.value;
                    if (publisher.value === 'academy' && mode.value !== 'all' &&
                            audience.dataset.feedCanAcademyAudience !== '1') { allowed = false; }
                    label.hidden = !allowed;
                    mode.disabled = !allowed || audience.hidden;
                    if (!allowed) { mode.checked = false; }
                });
                // Never expand a restricted audience to everyone when the author changes.
                var selected = audience.querySelector('input[name="audiencemode"]:checked');
                panels.forEach(function(panel) {
                    panel.hidden = audience.hidden || !selected ||
                        panel.dataset.feedAudienceOptions !== selected.value;
                    panel.querySelectorAll('input').forEach(function(input) { input.disabled = panel.hidden; });
                });
            };
            publisher.addEventListener('change', updateAudience);
            modes.forEach(function(mode) { mode.addEventListener('change', updateAudience); });
            updateAudience();
            var people = audience.querySelector('[data-feed-audience-options="people"]');
            var search = people.querySelector('input[type="search"]');
            var results = people.querySelector('[data-feed-people-results]');
            var selectedPeople = people.querySelector('[data-feed-people-selected]');
            var timer, requestNumber = 0;
            search.addEventListener('input', function() {
                clearTimeout(timer);
                var query = search.value.trim(), current = ++requestNumber;
                results.replaceChildren();
                if (query.length < 2) { return; }
                timer = setTimeout(function() {
                    fetch(people.dataset.searchUrl + '?q=' + encodeURIComponent(query),
                        {credentials: 'same-origin'}).then(function(response) {
                        if (!response.ok) { throw new Error('Поиск недоступен.'); }
                        return response.json();
                    }).then(function(data) {
                        if (current !== requestNumber) { return; }
                        results.replaceChildren();
                        if (!data.people.length) { results.textContent = 'Сотрудники не найдены.'; }
                        data.people.forEach(function(person) {
                            if (selectedPeople.querySelector('input[value="' + person.id + '"]')) { return; }
                            var button = document.createElement('button');
                            button.type = 'button'; button.className = 'u-feed__person-option';
                            button.textContent = person.name;
                            button.addEventListener('click', function() {
                                if (selectedPeople.querySelectorAll('input').length >= 50) { return; }
                                var chip = document.createElement('span');
                                chip.className = 'u-feed__person-chip'; chip.textContent = person.name + ' ';
                                var input = document.createElement('input');
                                input.type = 'hidden'; input.name = 'people[]'; input.value = person.id;
                                var remove = document.createElement('button');
                                remove.type = 'button'; remove.textContent = '×';
                                remove.setAttribute('aria-label', 'Убрать ' + person.name);
                                remove.addEventListener('click', function() { chip.remove(); });
                                chip.append(input, remove); selectedPeople.appendChild(chip);
                                button.remove();
                            });
                            results.appendChild(button);
                        });
                    }).catch(function(error) {
                        if (current === requestNumber) { results.textContent = error.message; }
                    });
                }, 250);
            });
            search.addEventListener('keydown', function(event) {
                if (event.key === 'Enter') { event.preventDefault(); }
            });
            audience.closest('form').addEventListener('submit', function(event) {
                if (publisher.value === 'department') { return; }
                var mode = audience.querySelector('input[name="audiencemode"]:checked');
                var panel = mode && audience.querySelector('[data-feed-audience-options="' + mode.value + '"]');
                if (panel && !panel.querySelector('input:checked:not(:disabled), input[type="hidden"]:not(:disabled)')) {
                    event.preventDefault();
                    var warning = panel.querySelector('[role="alert"]');
                    if (!warning) {
                        warning = document.createElement('p'); warning.setAttribute('role', 'alert');
                        panel.appendChild(warning);
                    }
                    warning.textContent = 'Выберите хотя бы одного адресата.';
                    panel.querySelector('input:not(:disabled)')?.focus();
                }
            });
        }

        bindCardControls(document);
        var feed = document.querySelector('[data-feed-url]');
        if (feed && window.fetch && window.FormData) {
            bindInlineActions(feed);
        }
        if (window.location.hash) {
            var target = document.getElementById(window.location.hash.slice(1));
            if (target) {
                if (target.tagName.toLowerCase() === 'details') {
                    target.open = true;
                }
                target.scrollIntoView({block: 'nearest'});
            }
        }
    }

    function bindCardControls(root) {
        root.querySelectorAll('[data-feed-like]').forEach(function(form) {
            form.addEventListener('submit', function(event) {
                if (!window.fetch || !window.FormData) {
                    return;
                }
                event.preventDefault();
                var button = form.querySelector('button[name="action"]');
                var previous = button.value;
                var data = new FormData(form);
                data.set('action', previous);
                button.disabled = true;

                fetch(form.dataset.reactionUrl, {
                    method: 'POST', body: data, credentials: 'same-origin',
                    headers: {'Accept': 'application/json'}
                }).then(function(response) {
                    if (!response.ok || response.redirected ||
                            !(response.headers.get('Content-Type') || '').includes('application/json')) {
                        throw new Error('Не удалось обновить реакцию.');
                    }
                    return response.json();
                }).then(function(result) {
                    if (!result.ok || !Number.isSafeInteger(Number(result.count))) {
                        throw new Error(result.message || 'Не удалось обновить реакцию.');
                    }
                    button.value = result.liked ? 'unlike' : 'like';
                    button.setAttribute('aria-pressed', result.liked ? 'true' : 'false');
                    button.querySelector('[aria-hidden]').textContent = result.liked ? '♥' : '♡';
                    button.querySelector('[data-feed-count]').textContent = Number(result.count);
                    var status = form.querySelector('[role="status"]');
                    if (status) {
                        status.remove();
                    }
                }).catch(function(error) {
                    var status = form.querySelector('[role="status"]');
                    if (!status) {
                        status = document.createElement('span');
                        status.className = 'u-feed__action-error';
                        status.setAttribute('role', 'status');
                        form.appendChild(status);
                    }
                    status.textContent = error.message || 'Не удалось обновить реакцию.';
                }).finally(function() {
                    button.disabled = false;
                });
            });
        });
        root.querySelectorAll('[data-feed-external-toggle]').forEach(function(link) {
            link.addEventListener('click', function(event) {
                var panel = document.getElementById(link.dataset.feedExternalToggle);
                if (!panel || !window.fetch || event.button !== 0 ||
                        event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) {
                    return;
                }
                event.preventDefault();

                panel.hidden = !panel.hidden;
                panel.closest('.u-feed__post').querySelectorAll('[data-feed-external-toggle]').forEach(function(control) {
                    control.setAttribute('aria-expanded', String(!panel.hidden));
                    if (control.hasAttribute('data-feed-external-label')) {
                        control.textContent = panel.hidden ? 'Читать далее' : 'Свернуть материал';
                    }
                });
                if (panel.hidden) { return; }

                panel.scrollIntoView({block: 'nearest'});
                if (panel.dataset.feedLoaded === '1' || panel.dataset.feedLoading === '1') {
                    return;
                }

                var body = panel.querySelector('[data-feed-external-body]');
                var url = link.dataset.feedExternalContentUrl;
                if (!body || !url) { return; }

                panel.dataset.feedLoading = '1';
                panel.setAttribute('aria-busy', 'true');
                body.textContent = 'Загрузка полного материала…';

                fetch(url, {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {'Accept': 'application/json'}
                }).then(function(response) {
                    if (!response.ok || response.redirected ||
                            !(response.headers.get('Content-Type') || '').includes('application/json')) {
                        throw new Error('Не удалось открыть полный материал внутри Ленты.');
                    }
                    return response.json();
                }).then(function(result) {
                    if (!result.ok || typeof result.html !== 'string') {
                        throw new Error(result.message || 'Не удалось открыть полный материал внутри Ленты.');
                    }
                    body.innerHTML = result.html;
                    panel.dataset.feedLoaded = '1';
                }).catch(function(error) {
                    body.textContent = error.message || 'Не удалось открыть полный материал внутри Ленты.';
                }).finally(function() {
                    panel.dataset.feedLoading = '0';
                    panel.removeAttribute('aria-busy');
                });
            });
        });

    }

    function bindInlineActions(feed) {
        var pendingPanels = new WeakSet();
        var pendingForms = new WeakSet();
        var uncertainRequests = new WeakMap();
        var endOfFeed = feed.querySelector('[data-feed-more]')?.parentElement;

        feed.querySelectorAll('[data-feed-panel]').forEach(syncPanel);
        feed.addEventListener('toggle', function(event) {
            if (event.target.tagName !== 'DETAILS' || !event.target.id) { return; }
            var post = event.target.closest('.u-feed__post');
            var link = Array.from(post?.querySelectorAll('[data-feed-panel]') || []).find(function(control) {
                return control.dataset.feedPanel === event.target.id;
            });
            if (link) { syncPanel(link); }
        }, true);

        feed.addEventListener('click', function(event) {
            if (event.defaultPrevented || event.button !== 0 ||
                    event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) { return; }
            var link = event.target.closest('[data-feed-panel], [data-feed-more], [data-comments-more]');
            if (!link) { return; }
            event.preventDefault();
            if (link.hasAttribute('data-comments-more')) {
                appendComments(link);
            } else if (link.hasAttribute('data-feed-more')) {
                showMore(link, event.detail === 0);
            } else {
                togglePanel(link);
            }
        });

        feed.addEventListener('submit', function(event) {
            var form = event.target;
            if (!form.hasAttribute('data-feed-action')) { return; }
            event.preventDefault();
            if (!pendingForms.has(form) && form.dataset.feedUncertain !== '1') {
                submitAction(form, event.submitter || form.querySelector('button[type="submit"]'));
            }
        });

        async function appendComments(link) {
            if (pendingPanels.has(link)) return;
            pendingPanels.add(link);
            link.setAttribute('aria-busy', 'true');
            const discussion = link.closest('.u-feed__discussion');
            const list = discussion.querySelector('[data-feed-comments]');
            try {
                const fragment = await fetchFragment(link.href, 'card');
                const page = fragment.querySelector('#' + discussion.id);
                const next = page.querySelector('[data-comments-more]');
                const rows = [...page.querySelectorAll('[data-feed-comments] > .u-feed__comment')];
                const fresh = rows.filter(row => !document.getElementById(row.id));
                const focused = document.activeElement === link;
                list.append(...fresh);
                if (next) link.href = next.href;
                else link.remove();
                if (focused) {
                    const target = fresh[0] || discussion;
                    target.tabIndex = -1;
                    target.focus({preventScroll:true});
                }
                showStatus(discussion, fresh.length ? 'Добавлено комментариев — ' + fresh.length : 'Все комментарии показаны.');
            } catch (error) {
                showStatus(discussion, 'Не удалось загрузить обсуждение. Повторите попытку.', true);
            } finally {
                link.removeAttribute('aria-busy');
                pendingPanels.delete(link);
            }
        }

        async function togglePanel(link) {
            var post = link.closest('.u-feed__post');
            var id = link.dataset.feedPanel;
            if (pendingPanels.has(post)) { return; }
            var panel = document.getElementById(id);
            var wasOpen = panel && (panel.tagName === 'DETAILS' ? panel.open : !panel.hidden);
            var toolbar = link.closest('.u-feed__toolbar');
            if (!panel) {
                pendingPanels.add(post);
                link.setAttribute('aria-busy', 'true');
                showStatus(toolbar, 'Загрузка…');
                try {
                    var fragment = await fetchFragment(link.href, 'card');
                    var incoming = fragment.querySelector('#' + post.id + ' .u-feed__detail');
                    panel = incoming?.querySelector('#' + id);
                    if (!panel) { throw new Error('Панель недоступна.'); }
                    var detail = post.querySelector('.u-feed__detail');
                    if (detail) {
                        detail.appendChild(panel);
                    } else {
                        incoming.querySelector('.u-feed__discussion').hidden = true;
                        post.appendChild(incoming);
                    }
                    post.querySelectorAll('[data-feed-panel]').forEach(syncPanel);
                    showStatus(toolbar, '');
                } catch (error) {
                    showStatus(toolbar, 'Не удалось открыть. Нажмите ещё раз.', true);
                    return;
                } finally {
                    pendingPanels.delete(post);
                    link.removeAttribute('aria-busy');
                }
            }
            if (panel.tagName === 'DETAILS') {
                panel.open = !wasOpen;
            } else {
                panel.hidden = Boolean(wasOpen);
            }
            syncPanel(link);
            if (!wasOpen && document.activeElement === link) {
                (panel.querySelector(':scope > summary') || panel).focus({preventScroll: true});
                panel.scrollIntoView({block: 'nearest'});
            }
        }

        async function showMore(link, keyboard) {
            if (link.getAttribute('aria-busy') === 'true') { return; }
            var label = link.textContent;
            link.setAttribute('aria-busy', 'true');
            link.textContent = 'Загрузка…';
            try {
                var fragment = await fetchFragment(link.href, 'more');
                var posts = Array.from(fragment.querySelectorAll(':scope > article[id]')).filter(function(post) {
                    return !document.getElementById(post.id);
                });
                var scrollTop = window.scrollY;
                posts.forEach(function(post) {
                    bindCardControls(post);
                    endOfFeed.before(post);
                });
                var next = fragment.querySelector('[data-feed-more]');
                var nextUrl = next && new URL(next.getAttribute('href'), link.href).href;
                if (nextUrl && nextUrl !== link.href) {
                    link.href = nextUrl;
                } else {
                    link.hidden = true;
                }
                showStatus(endOfFeed, posts.length ? 'Загружено публикаций: ' + posts.length + '.' : 'Больше публикаций нет.');
                if (document.activeElement === link && (keyboard || link.hidden)) {
                    var focus = posts[0] || endOfFeed.querySelector('[data-feed-status]');
                    focus.tabIndex = -1;
                    focus.focus({preventScroll: true});
                }
                // Inserting above the footer can cause the browser to anchor to it.
                window.scrollTo({top: scrollTop, behavior: 'instant'});
            } catch (error) {
                showStatus(endOfFeed, 'Не удалось загрузить публикации. Нажмите ещё раз.', true);
            } finally {
                link.textContent = label;
                link.removeAttribute('aria-busy');
            }
        }

        async function submitAction(form, button) {
            var revision = form.dataset.feedAction === 'revise';
            var action = revision ? button.value : form.dataset.feedAction;
            if (revision && action === 'commentdelete' && !window.confirm('Удалить комментарий?')) return;
            var post = form.closest('.u-feed__post');
            var current = new FormData(form);
            current.set('ajaxaction', '1');
            current.set('action', action);
            var data = uncertainRequests.get(form) || current;
            var hadFocus = document.activeElement === button;
            var changed = data !== current && Array.from(current).some(function(entry) {
                return data.get(entry[0]) !== entry[1];
            });
            var keepEdits = function() { changed = true; };
            pendingForms.add(form);
            form.addEventListener('input', keepEdits);
            form.addEventListener('change', keepEdits);
            if (button) { button.disabled = true; }
            form.setAttribute('aria-busy', 'true');
            showStatus(form, 'Отправка…');
            try {
                var response = await fetch(feed.dataset.feedUrl, {
                    method: 'POST', body: data, credentials: 'same-origin',
                    headers: {'Accept': 'application/json'}
                });
                if (response.redirected ||
                        !(response.headers.get('Content-Type') || '').includes('application/json')) {
                    throw new Error('Ответ об отправке недоступен.');
                }
                var result = await response.json();
                if (response.status === 400 && result.ok === false) {
                    uncertainRequests.delete(form);
                    showStatus(form, result.message || 'Проверьте заполнение формы.', true);
                    return;
                }
                if (!response.ok || result.ok !== true) { throw new Error('Отправка не подтверждена.'); }
                uncertainRequests.delete(form);
                if (revision) {
                    const row = form.closest('.u-feed__comment');
                    post.querySelectorAll('[data-feed-comment-count]').forEach(node => { node.textContent = result.count; });
                    if (action === 'commentdelete') {
                        const discussion = row.closest('.u-feed__discussion');
                        // Preserve an unfinished reply instead of dropping its text.
                        const reply = row.querySelector('input[name=body]');
                        if (reply?.value) {
                            const draft = document.createElement('label');
                            draft.textContent = 'Неотправленный ответ на удалённый комментарий';
                            const copy = document.createElement('textarea');
                            copy.className = 'form-control';
                            copy.value = reply.value;
                            draft.append(copy);
                            row.before(draft);
                        }
                        row.remove();
                        showStatus(discussion, 'Комментарий удалён.');
                        if (hadFocus) discussion.focus({preventScroll:true});
                    } else {
                        const text = row.querySelector('[data-comment-text]');
                        text.style.whiteSpace = 'pre-line';
                        text.textContent = result.body;
                        form.elements.version.value = result.version;
                        form.elements.body.defaultValue = result.body;
                        if (!changed) form.elements.body.value = result.body;
                        showStatus(form, changed ? 'Сохранена предыдущая версия. Есть новые изменения.' : 'Изменения сохранены.');
                    }
                    return;
                }
                if (!changed) { form.reset(); }
                if (result.requestkey) {
                    form.elements.requestkey.defaultValue = result.requestkey;
                    form.elements.requestkey.value = result.requestkey;
                }
                if (action === 'comment') {
                    showStatus(form, 'Комментарий отправлен.');
                    try {
                        await insertComment(post, data.get('postid'), result.commentid);
                    } catch (error) {
                        showCommentRetry(form, post, data.get('postid'), result.commentid);
                    }
                } else if (action === 'repost' || action === 'sharechat') {
                    var repost = action === 'repost';
                    showStatus(form, repost ? 'Репост опубликован.' : 'Публикация отправлена.', false,
                        result.url, repost ? 'Открыть репост' : 'Открыть диалог');
                } else {
                    showStatus(form, 'Жалоба отправлена.');
                }
            } catch (error) {
                if (action === 'comment') {
                    form.dataset.feedUncertain = '1';
                    var link = post.querySelector('[data-feed-panel^="discussion-"]');
                    var status = showStatus(form, 'Отправка не подтверждена. Текст остался в форме.',
                        true, link.href, 'Проверить обсуждение в новой вкладке');
                    var recovery = status.querySelector('a');
                    if (recovery) {
                        recovery.target = '_blank';
                        recovery.rel = 'noopener';
                    }
                } else {
                    if (revision) {
                        showStatus(form, 'Нет подтверждения. Проверьте обсуждение перед повтором.', true);
                        return;
                    }
                    uncertainRequests.set(form, data);
                    showStatus(form, 'Отправка не подтверждена. Следующее нажатие повторит предыдущую отправку. Новый текст останется в форме.', true);
                }
            } finally {
                pendingForms.delete(form);
                form.removeEventListener('input', keepEdits);
                form.removeEventListener('change', keepEdits);
                form.removeAttribute('aria-busy');
                if (button && form.dataset.feedUncertain !== '1') {
                    button.disabled = false;
                    if (hadFocus && document.activeElement === document.body) {
                        button.focus({preventScroll: true});
                    }
                }
            }
        }

        function showCommentRetry(form, post, postId, commentId) {
            var status = showStatus(form, 'Комментарий отправлен. Обновить список не удалось.');
            var retry = document.createElement('button');
            retry.type = 'button';
            retry.className = 'u-feed__action';
            retry.textContent = 'Обновить список';
            status.append(' ', retry);
            retry.addEventListener('click', async function() {
                retry.disabled = true;
                retry.setAttribute('aria-busy', 'true');
                try {
                    var comment = await insertComment(post, postId, commentId);
                    showStatus(form, 'Комментарий отправлен.');
                    if (document.activeElement === document.body) {
                        comment.tabIndex = -1;
                        comment.focus({preventScroll: true});
                    }
                } catch (error) {
                    retry.disabled = false;
                    retry.removeAttribute('aria-busy');
                    if (document.activeElement === document.body) {
                        retry.focus({preventScroll: true});
                    }
                }
            });
        }

        async function insertComment(post, postId, commentId) {
            if (!Number.isSafeInteger(commentId) || commentId <= 0) { throw new Error('Нет номера комментария.'); }
            var url = new URL(feed.dataset.feedUrl);
            url.searchParams.set('postid', postId);
            url.searchParams.set('feedcommentid', commentId);
            var fragment = await fetchFragment(url, 'card');
            var comment = fragment.querySelector('#feed-comment-item-' + commentId);
            var list = post.querySelector('[data-feed-comments]');
            if (!comment || !list) { throw new Error('Комментарий недоступен.'); }
            var row = document.getElementById(comment.id);
            if (!row) {
                list.querySelector('[data-feed-no-comments]')?.remove();
                list.prepend(comment);
                row = comment;
            }
            var count = fragment.querySelector('[data-feed-comment-count]').textContent;
            post.querySelectorAll('[data-feed-comment-count]').forEach(function(badge) {
                badge.textContent = Math.max(Number(badge.textContent), Number(count));
            });
            return row;
        }
    }

    function syncPanel(link) {
        var panel = document.getElementById(link.dataset.feedPanel);
        if (panel) {
            link.setAttribute('aria-controls', panel.id);
            link.setAttribute('aria-expanded', String(panel.tagName === 'DETAILS' ? panel.open : !panel.hidden));
        }
    }

    async function fetchFragment(address, type) {
        var url = new URL(address);
        url.hash = '';
        url.searchParams.set('feedfragment', type);
        var response = await fetch(url, {credentials: 'same-origin', headers: {'Accept': 'text/html'}});
        if (!response.ok || response.redirected || !(response.headers.get('Content-Type') || '').includes('text/html')) {
            throw new Error('Лента недоступна.');
        }
        var doc = new DOMParser().parseFromString(await response.text(), 'text/html');
        var fragment = doc.querySelector('body > [data-feed-fragment="' + type + '"]');
        if (!fragment) { throw new Error('Часть Ленты недоступна.'); }
        return fragment;
    }

    function showStatus(container, message, error, address, label) {
        var status = container.querySelector(':scope > [data-feed-status]');
        if (!status) {
            status = document.createElement('p');
            status.className = 'u-feed__status';
            status.setAttribute('role', 'status');
            status.setAttribute('data-feed-status', '');
            container.appendChild(status);
        }
        status.classList.toggle('u-feed__status--error', Boolean(error));
        status.textContent = message;
        if (address) {
            var url = new URL(address, window.location.href);
            if (url.origin === window.location.origin) {
                var link = document.createElement('a');
                link.className = 'u-feed__status-link';
                link.href = url.href;
                link.textContent = label;
                status.append(' ', link);
            }
        }
        return status;
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', ready);
    } else {
        ready();
    }
}());
