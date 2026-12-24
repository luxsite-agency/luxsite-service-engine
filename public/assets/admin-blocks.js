/* Умовні поля додаткових полів (app.custom_fields): show_if і вибір типу блока в blocks; картки блоків (тип і вміст
 * вгорі, службові поля в згортці «Налаштування блока», порядок перетягуванням) і вибір записів поля records.
 *
 * Рядок форми з data-show-if='{"field":"kind","equals":["a","b"]}' видно, коли сусіднє поле (рядок із data-field="kind"
 * в тому ж контейнері) має одне з значень; без equals - коли воно заповнене. Значення не стираються: сервер при показі
 * сайту все одно пропускає приховані підполя (CustomFields::resolve).
 */
(function () {
    'use strict';

    function valueOf(row) {
        // перший непорожній елемент: для мовних полів і груп прапорців достатньо, щоб було заповнене хоч одне
        var found = '';
        row.querySelectorAll('select, textarea, input:not([type=hidden]):not([type=file])').forEach(function (ctl) {
            if (found !== '') {
                return;
            }
            if (ctl.type === 'checkbox' || ctl.type === 'radio') {
                found = ctl.checked ? (ctl.value || '1') : '';
            } else {
                found = (ctl.value || '').trim();
            }
        });
        return found;
    }

    function refresh(scope) {
        (scope || document).querySelectorAll('[data-show-if]').forEach(function (el) {
            var cond;
            try {
                cond = JSON.parse(el.getAttribute('data-show-if'));
            } catch (e) {
                return;
            }
            // сусід — рядок data-field у найближчому спільному контейнері (EasyAdmin обгортає кожен рядок у свій div)
            var sibling = null;
            for (var anc = el.parentElement, depth = 0; anc && depth < 4 && !sibling; anc = anc.parentElement, depth++) {
                var found = anc.querySelectorAll(':scope > [data-field="' + cond.field + '"], :scope > * > [data-field="' + cond.field + '"]');
                if (found.length) {
                    sibling = found[0];
                }
            }
            if (!sibling) {
                return;
            }
            var v = valueOf(sibling);
            var show = cond.empty ? v === '' : ((cond.equals && cond.equals.length) ? cond.equals.indexOf(v) !== -1 : v !== '');
            el.classList.toggle('d-none', !show);
        });
    }

    /* Картки блоків: у згорнутому заголовку видно тип, назву, глобальний/вимкнений і мови. Рядок blocks розпізнається за
       службовими полями type і disabled (ExtraBlockType); заголовок і колір смужки читаються з уже введених значень.
       Стилі — в assets/admin.css. */
    function field(item, name) {
        return item.querySelector('[data-field="' + name + '"]');
    }

    function textOf(row) {
        if (!row) {
            return '';
        }
        var sel = row.querySelector('select');
        if (sel) {
            return sel.selectedIndex > 0 || sel.value ? (sel.options[sel.selectedIndex] || {}).text || '' : '';
        }
        var inp = row.querySelector('input:not([type=checkbox]):not([type=hidden])');
        return inp ? inp.value.trim() : '';
    }

    function hue(str) {
        var h = 0;
        for (var i = 0; i < str.length; i++) {
            h = (h * 31 + str.charCodeAt(i)) % 360;
        }
        return h;
    }

    function badge(text, cls) {
        var b = document.createElement('span');
        b.className = 'badge badge-' + (cls || 'secondary');
        b.textContent = text;
        return b;
    }

    /* Скільки записів посилається на глобальний блок: карта {назва: кількість} лежить в data-usage рядка «Назва». */
    function usedBy(item) {
        var row = field(item, 'name');
        var name = textOf(row);
        if (!row || !name) {
            return {name: name, count: 0};
        }
        var map = {};
        try {
            map = JSON.parse(row.getAttribute('data-usage') || '{}');
        } catch (e) {
            map = {};
        }
        return {name: name, count: parseInt(map[name], 10) || 0};
    }

    /* Службові поля блока (вимкнути, мови, назва, глобальний) — у згортці під вмістом. Вгорі лишаються тип і вміст,
     * у посилання на глобальний блок — його вибір; на службовій сторінці — назва (data-keep-visible). */
    function settings(item, shared) {
        var typeRow = field(item, 'type');
        var box = typeRow.parentElement.parentElement;
        var details = box.querySelector(':scope > .blk-settings');
        if (!details) {
            details = document.createElement('details');
            details.className = 'blk-settings mt-3 pt-2 border-top w-100';
            var summary = document.createElement('summary');
            summary.className = 'mb-2 small text-body-secondary';
            summary.textContent = 'Налаштування блока';
            details.appendChild(summary);
            box.appendChild(details);
        }
        ['disabled', 'langs', 'name', 'shared', 'make_shared', 'make_own'].forEach(function (key) {
            var row = field(item, key);
            if (!row) {
                return;
            }
            var wrap = row.parentElement;
            var top = row.hasAttribute('data-keep-visible') || (key === 'shared' && shared);
            if (top && wrap.parentElement !== box) {
                box.insertBefore(wrap, details);
            } else if (!top && wrap.parentElement !== details) {
                // у порядку списку, щоб поле, яке повернулось згори, стало на своє місце
                details.appendChild(wrap);
            }
        });
        var link = item.querySelector('.blk-edit-shared');
        if (link) {
            link.classList.toggle('d-none', !shared);
            var chosen = field(item, 'shared').querySelector('select, input');
            var base = link.getAttribute('data-base') || link.getAttribute('href');
            link.setAttribute('data-base', base);
            if (chosen && chosen.value) {
                // ?blk=<назва>: службова сторінка відкриє й покаже саме цей блок
                var url = new URL(base, window.location.href);
                url.searchParams.set('blk', chosen.value);
                link.setAttribute('href', url.toString());
            } else {
                link.setAttribute('href', base);
            }
        }
        // поле з помилкою не має ховатись у згорнутому блоці
        if (details.querySelector('.is-invalid, .invalid-feedback')) {
            details.open = true;
        }
    }

    /* Сервер малює блокові підполя лише його типу (ExtraBlockType). Коли тип міняють, підполя нового беруться з
     * прототипу колекції — там є всі типи — з індексом цього блока замість заповнювача. */
    function loadType(item, type) {
        var selector = '[data-field="f_' + CSS.escape(type) + '"]';
        var present = Array.prototype.some.call(item.querySelectorAll(selector), function (row) {
            return row.closest('.field-collection-item') === item;
        });
        var typeRow = field(item, 'type');
        var collection = item.parentElement.closest('[data-prototype]');
        if (!type || present || !typeRow || !collection) {
            return;
        }
        var placeholder = collection.getAttribute('data-form-type-name-placeholder');
        var index = /\[(\d+)\]\[type\]\[data\]$/.exec(typeRow.querySelector('select').name);
        if (!placeholder || !index) {
            return;
        }
        var template = document.createElement('template');
        template.innerHTML = collection.getAttribute('data-prototype')
            .split(placeholder + 'label__').join(index[1])
            .split(placeholder).join(index[1]);
        var row = template.content.querySelector(selector);
        if (!row) {
            return;
        }
        var node = row.parentElement;
        var box = typeRow.parentElement.parentElement;
        box.insertBefore(node, box.querySelector(':scope > .blk-settings'));
        document.dispatchEvent(new CustomEvent('ea.collection.item-added', {detail: {newElement: node, collection: collection}}));
        node.querySelectorAll('select[data-records-picker]').forEach(records);
    }

    /* Поле records: <select multiple>, порядок option = порядок показу. Замість нього — обрані зі стрілками й пошук. */
    function records(select) {
        if (select.getAttribute('data-records-ready')) {
            return;
        }
        select.setAttribute('data-records-ready', '1');
        select.classList.add('d-none');
        var root = document.createElement('div');
        var list = document.createElement('ol');
        list.className = 'list-group mb-2';
        var search = document.createElement('input');
        search.type = 'search';
        search.className = 'form-control';
        search.placeholder = 'Додати: почніть вводити імʼя чи назву…';
        search.setAttribute('aria-label', 'Пошук запису, який додати');
        var found = document.createElement('div');
        found.className = 'rec-found list-group mt-1';
        root.appendChild(list);
        root.appendChild(search);
        root.appendChild(found);
        select.parentNode.insertBefore(root, select.nextSibling);

        function chosen() {
            return Array.prototype.filter.call(select.options, function (o) { return o.selected; });
        }
        // клік по знайденому не забирає фокус із пошуку (Safari не фокусує кнопки, і список зник би до click)
        found.addEventListener('mousedown', function (e) {
            e.preventDefault();
        });
        function changed() {
            draw();
            select.dispatchEvent(new Event('change', {bubbles: true}));
        }
        function button(text, title, action, off, cls) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = cls || 'btn btn-sm btn-link';
            b.textContent = text;
            b.title = title;
            b.setAttribute('aria-label', title);
            b.disabled = !!off;
            b.addEventListener('click', action);
            return b;
        }
        function draw() {
            var picked = chosen();
            list.textContent = '';
            picked.forEach(function (option, i) {
                var li = document.createElement('li');
                li.className = 'list-group-item d-flex align-items-center gap-1';
                var label = document.createElement('span');
                label.className = 'flex-grow-1';
                label.textContent = (i + 1) + '. ' + option.text;
                li.appendChild(label);
                li.appendChild(button('↑', 'Вище', function () { select.insertBefore(option, picked[i - 1]); changed(); }, i === 0));
                li.appendChild(button('↓', 'Нижче', function () { select.insertBefore(picked[i + 1], option); changed(); }, i === picked.length - 1));
                li.appendChild(button('✕', 'Прибрати', function () { option.selected = false; changed(); }));
                list.appendChild(li);
            });
            if (!picked.length) {
                var empty = document.createElement('li');
                empty.className = 'list-group-item small text-body-secondary';
                empty.textContent = select.options.length ? 'Нікого не обрано.' : 'Записів цього типу на сайті ще нема.';
                list.appendChild(empty);
            }
            offer();
        }
        function offer() {
            var q = search.value.trim().toLowerCase();
            found.textContent = '';
            if (!q && document.activeElement !== search) {
                return;
            }
            Array.prototype.forEach.call(select.options, function (option) {
                if (option.selected || option.text.toLowerCase().indexOf(q) === -1) {
                    return;
                }
                found.appendChild(button('+ ' + option.text, 'Додати ' + option.text, function () {
                    // доданий стає останнім
                    select.appendChild(option);
                    option.selected = true;
                    search.value = '';
                    changed();
                    // список лишається відкритим: людей зазвичай додають кількох поспіль
                    search.focus();
                    offer();
                }, false, 'list-group-item list-group-item-action'));
            });
        }
        search.addEventListener('input', offer);
        search.addEventListener('focus', offer);
        search.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                var first = found.querySelector('button');
                if (first) {
                    first.click();
                }
            } else if (e.key === 'Escape') {
                search.value = '';
                search.blur();
                found.textContent = '';
            }
        });
        root.addEventListener('focusout', function (e) {
            if (!root.contains(e.relatedTarget)) {
                search.value = '';
                found.textContent = '';
            }
        });
        draw();
    }

    /* Власний заголовок картки замість дампа EasyAdmin («Array (2 items)»). */
    function headOf(btn) {
        Array.prototype.slice.call(btn.childNodes).forEach(function (n) {
            if (n.nodeType === 3 && n.textContent.trim() !== '') {
                btn.removeChild(n);
            }
        });
        var holder = btn.querySelector('.blk-head');
        if (!holder) {
            holder = document.createElement('span');
            holder.className = 'blk-head d-flex flex-wrap align-items-center gap-2';
            btn.appendChild(holder);
        }
        holder.textContent = '';
        return holder;
    }

    /* Перший заповнений текст елемента списку чи галереї. */
    function firstText(item) {
        var controls = item.querySelectorAll('textarea, input:not([type]), input[type=text], input[type=url], input[type=number]');
        for (var i = 0; i < controls.length; i++) {
            var v = controls[i].value.replace(/<[^>]*>|&nbsp;/g, ' ').replace(/\s+/g, ' ').trim();
            if (v) {
                if (/^(\/|https?:\/\/)\S+$/.test(v)) {
                    v = v.replace(/\/+$/, '').split('/').pop() || v;
                }
                return v.length > 70 ? v.slice(0, 70) + '…' : v;
            }
        }
        return '';
    }

    function decorateElement(item, btn) {
        var number = Array.prototype.filter.call(item.parentNode.children, function (c) {
            return c.classList.contains('field-collection-item');
        }).indexOf(item) + 1;
        var title = document.createElement('span');
        title.className = 'blk-title fw-semibold';
        title.textContent = number + '. ' + (firstText(item) || 'порожній елемент');
        headOf(btn).appendChild(title);
    }

    function decorate(item) {
        var typeRow = field(item, 'type');
        var offRow = field(item, 'disabled');
        var btn = item.querySelector('.accordion-button');
        if (!btn) {
            return;
        }
        if (!typeRow || !offRow || typeRow.closest('.field-collection-item') !== item) {
            if (item.closest('[data-extra-fields]')) {
                decorateElement(item, btn);
            }
            return;
        }
        item.classList.add('blk-item');
        var type = textOf(typeRow);
        var shared = textOf(field(item, 'shared'));
        var name = textOf(field(item, 'name'));
        var off = !!(offRow.querySelector('input[type=checkbox]') || {}).checked;
        var langs = Array.prototype.map.call(
            (field(item, 'langs') || document.createElement('div')).querySelectorAll('input[type=checkbox]:checked'),
            function (c) { return c.value; }
        );
        item.style.setProperty('--blk-color', 'hsl(' + hue(shared ? 'shared' : type || 'new') + ',55%,48%)');
        item.classList.toggle('is-off', off);

        var head = btn.parentNode;
        if (!head.querySelector(':scope > .blk-grip')) {
            var grip = document.createElement('span');
            grip.className = 'blk-grip';
            grip.title = 'Перетягніть, щоб змінити порядок';
            grip.textContent = '⠿';
            head.insertBefore(grip, btn);
        }
        var holder = headOf(btn);
        var title = document.createElement('span');
        title.className = 'blk-title fw-semibold';
        title.textContent = shared ? 'Глобальний блок' : (type || 'Новий блок (оберіть тип)');
        holder.appendChild(title);
        var label = shared || name;
        if (label) {
            var n = document.createElement('span');
            n.className = 'blk-name text-body-secondary';
            n.textContent = '· ' + label;
            holder.appendChild(n);
        }
        if (shared) {
            holder.appendChild(badge('глобальний', 'primary'));
        }
        var used = shared ? {count: 0} : usedBy(item);
        item.setAttribute('data-used', used.count);
        if (used.count > 0) {
            holder.appendChild(badge('глобальний, використано: ' + used.count, 'primary'));
        }
        if (off) {
            holder.appendChild(badge('вимкнений', 'danger'));
        }
        if (langs.length) {
            holder.appendChild(badge(langs.join(', ')));
        }
        settings(item, shared);
        // глобальний блок бере тип і дані з службової сторінки: власні поля не потрібні
        Array.prototype.forEach.call(item.querySelectorAll('[data-field]'), function (row) {
            var k = row.getAttribute('data-field');
            if (k === 'type' || k.indexOf('f_') === 0) {
                row.setAttribute('data-shared-hide', shared ? '1' : '');
                if (shared) {
                    row.classList.add('d-none');
                } else if (k === 'type') {
                    row.classList.remove('d-none');
                }
            }
        });
    }

    function decorateAll() {
        document.querySelectorAll('.field-collection-item').forEach(decorate);
        document.querySelectorAll('select[data-records-picker]').forEach(records);
    }

    /* Видалення блока чи елемента в ньому: завжди підтвердження; для глобального блока, що використовується, — з кількістю
     * записів. */
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.field-collection-delete-button') : null;
        // найближчий елемент, а не блок: кошик вкладеного рядка питає про рядок
        var item = btn ? btn.closest('.field-collection-item') : null;
        if (!item || !item.closest('[data-extra-fields]')) {
            return;
        }
        var n = parseInt(item.getAttribute('data-used'), 10) || 0;
        var title = Array.prototype.map.call((item.querySelector('.blk-head') || {children: []}).children, function (part) { return part.textContent; }).join(' ') || 'блок';
        var msg = n > 0
            ? 'Глобальний блок «' + usedBy(item).name + '» використовується на записах: ' + n + '. Після видалення вони перестануть його показувати. Видалити?'
            : 'Видалити ' + (item.classList.contains('blk-item') ? 'блок' : 'елемент') + ' «' + title.trim() + '»?';
        if (!window.confirm(msg)) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);


    /* Перетягування блоків за ручку. Переставляються лише картки: імена полів не міняються, порядок сервер бере з
     * порядку, в якому браузер надсилає поля (ExtraNodeType::keepSentOrder). */
    var dragged = null;

    document.addEventListener('mousedown', function (e) {
        var grip = e.target.closest ? e.target.closest('.blk-grip') : null;
        if (grip) {
            grip.closest('.field-collection-item').draggable = true;
        }
    });
    document.addEventListener('mouseup', function () {
        if (!dragged) {
            document.querySelectorAll('.field-collection-item[draggable=true]').forEach(function (el) { el.draggable = false; });
        }
    });
    document.addEventListener('dragstart', function (e) {
        var item = e.target.closest ? e.target.closest('.field-collection-item') : null;
        if (item && item.draggable) {
            dragged = item;
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', 'block');
            item.classList.add('is-dragging');
            document.body.classList.add('blk-dragging');
        }
    });
    function clearMarks() {
        document.querySelectorAll('.drop-before, .drop-after').forEach(function (el) {
            el.classList.remove('drop-before', 'drop-after');
        });
    }

    function dropPlace(e) {
        var over = e.target.closest ? e.target.closest('.field-collection-item') : null;
        if (!dragged || !over || over === dragged || over.parentNode !== dragged.parentNode) {
            return null;
        }
        var r = over.getBoundingClientRect();
        return {over: over, after: e.clientY >= r.top + r.height / 2};
    }

    document.addEventListener('dragover', function (e) {
        var pl = dropPlace(e);
        clearMarks();
        if (pl) {
            e.preventDefault();
            pl.over.classList.add(pl.after ? 'drop-after' : 'drop-before');
        }
    });
    document.addEventListener('drop', function (e) {
        var pl = dropPlace(e);
        clearMarks();
        if (pl) {
            e.preventDefault();
            var editors = dragged.querySelectorAll('textarea[data-html-editor]');
            var tell = function (name) {
                editors.forEach(function (area) { area.dispatchEvent(new CustomEvent(name)); });
            };
            tell('admin.html.before-move');
            pl.over.parentNode.insertBefore(dragged, pl.after ? pl.over.nextSibling : pl.over);
            tell('admin.html.after-move');
        }
    });
    document.addEventListener('dragend', function () {
        if (!dragged) {
            return;
        }
        var item = dragged;
        dragged = null;
        item.draggable = false;
        item.classList.remove('is-dragging');
        document.body.classList.remove('blk-dragging');
        clearMarks();
    });

    function init() {
        var watch = {childList: true, subtree: true};
        // повний обхід — лише коли зʼявились чи зникли картки або поля (редактор коду міняє DOM на кожну літеру)
        var parts = '.field-collection-item, [data-field], [data-show-if], select[data-records-picker]';
        var relevant = function (node) {
            return node.nodeType === 1 && (node.matches(parts) || node.querySelector(parts) !== null);
        };
        var obs = new MutationObserver(function (changes) {
            if (changes.some(function (c) {
                return Array.prototype.some.call(c.addedNodes, relevant) || Array.prototype.some.call(c.removedNodes, relevant);
            })) {
                run();
            }
        });
        // run сам змінює DOM (заголовки карток): на час запуску спостерігач вимкнено, інакше нескінченний цикл
        var run = function () { obs.disconnect(); refresh(document); decorateAll(); obs.observe(document.body, watch); };
        // набір тексту й вибір оновлюють лише свій блок: повний обхід сторінки з сотнями полів гальмував кожну літеру
        var local = function (e) {
            var t = e.target;
            if (!t.closest || t.type === 'search' || !t.closest('[data-extra-fields]')) {
                return;
            }
            var items = [];
            for (var it = t.closest('.field-collection-item'); it; it = it.parentElement.closest('.field-collection-item')) {
                items.push(it);
            }
            obs.disconnect();
            if (items.length && t.matches('select') && t.closest('[data-field="type"]')) {
                loadType(items[0], t.value);
            }
            refresh(items.length ? items[items.length - 1] : t.closest('[data-extra-fields]'));
            items.forEach(decorate);
            obs.observe(document.body, watch);
        };
        run();
        // службову сторінку глобальних блоків відкривають заради блоків: одразу їхня вкладка
        var shared = document.querySelector('[data-extra-fields="shared"]');
        var pane = shared ? shared.closest('.tab-pane') : null;
        if (pane && pane.id && !window.location.hash) {
            var tab = document.querySelector('[data-bs-toggle="tab"][href="#' + pane.id + '"], [data-bs-toggle="tab"][data-bs-target="#' + pane.id + '"]');
            if (tab) {
                tab.click();
            }
            // ?blk=<назва> — прийшли з «Редагувати глобальний блок»: показуємо саме його; інакше сторінка з початку
            var wanted = new URLSearchParams(window.location.search).get('blk');
            var show = function () {
                var block = wanted && Array.prototype.filter.call(pane.querySelectorAll('.blk-item'), function (item) {
                    var input = (field(item, 'name') || item).querySelector('input');
                    return input && input.value === wanted;
                })[0];
                if (!block) {
                    window.scrollTo(0, 0);
                    return;
                }
                var toggle = block.querySelector('.accordion-button');
                if (toggle.classList.contains('collapsed')) {
                    toggle.click();
                }
                block.scrollIntoView({block: 'start'});
            };
            // після власних прокруток EasyAdmin і браузера
            if (document.readyState === 'complete') {
                setTimeout(show, 100);
            } else {
                window.addEventListener('load', function () { setTimeout(show, 100); });
            }
        }
        document.addEventListener('change', local);
        document.addEventListener('input', local);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
