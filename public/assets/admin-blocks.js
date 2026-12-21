/* Умовні поля додаткових полів (app.custom_fields): show_if і вибір типу блока в blocks.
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
            el.style.display = show ? '' : 'none';
        });
    }

    /* Картки блоків: у згорнутому заголовку видно тип, назву, глобальний/вимкнений і мови. Рядок blocks розпізнається за
       службовими полями type і disabled (ExtraBlockType); заголовок і колір смужки читаються з уже введених значень. */
    var STYLE = '.blk-item .form-collection-item-collapse-marker{display:none}.blk-item,.blk-item .accordion-item{width:100%;max-width:100%}@media (min-width:1281px){.blk-item,.blk-item .accordion-item{max-width:60rem}}.blk-item .accordion-button{width:100%}' +
        '.blk-item .accordion-header{display:flex;align-items:stretch}.blk-item .accordion-header .accordion-button{flex:1 1 auto;width:auto}.blk-item .field-collection-delete-button{position:static;flex:0 0 auto;align-self:center;margin:0 .5rem}.blk-grip{flex:0 0 2.25rem;display:flex;align-items:center;justify-content:center;cursor:grab;color:#8a8f98;font-size:1.3rem;line-height:1;user-select:none;border-right:1px solid #dee2e6}.blk-grip:hover{background:#f1f3f5;color:#495057}.blk-item.is-dragging{opacity:.4}.blk-item.drop-before{box-shadow:0 -4px 0 0 #0d6efd}.blk-item.drop-after{box-shadow:0 4px 0 0 #0d6efd}' +
        '.blk-item{border-left:4px solid var(--blk-color,#6c757d);border-radius:.375rem;margin-bottom:.5rem;background:var(--bs-body-bg,#fff)}' +
        '.blk-item .accordion-button{gap:.5rem}.blk-title{font-weight:600}.blk-name{color:#6c757d}' +
        '.blk-badge{font-size:.7rem;font-weight:600;padding:.15rem .45rem;border-radius:1rem;background:#e9ecef;color:#495057}' +
        '.blk-badge.is-shared{background:#e0ecff;color:#1d4ed8}.blk-badge.is-off{background:#fde8e8;color:#b91c1c}' +
        '.blk-item.is-off .blk-title,.blk-item.is-off .blk-name{opacity:.55;text-decoration:line-through}';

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
        b.className = 'blk-badge' + (cls ? ' ' + cls : '');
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

    function decorate(item) {
        var typeRow = field(item, 'type');
        var offRow = field(item, 'disabled');
        var btn = item.querySelector('.accordion-button');
        if (!typeRow || !offRow || !btn) {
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

        // EasyAdmin пише в заголовок дамп запису («Array (2 items)»): лишаємо лише власний заголовок
        Array.prototype.slice.call(btn.childNodes).forEach(function (n) {
            if (n.nodeType === 3 && n.textContent.trim() !== '') {
                btn.removeChild(n);
            }
        });
        var head = btn.parentNode;
        if (!head.querySelector(':scope > .blk-grip')) {
            var grip = document.createElement('span');
            grip.className = 'blk-grip';
            grip.title = 'Перетягніть, щоб змінити порядок';
            grip.textContent = '⠿';
            head.insertBefore(grip, btn);
        }
        var holder = btn.querySelector('.blk-head');
        if (!holder) {
            holder = document.createElement('span');
            holder.className = 'blk-head d-flex flex-wrap align-items-center gap-2';
            btn.appendChild(holder);
        }
        holder.textContent = '';
        var title = document.createElement('span');
        title.className = 'blk-title';
        title.textContent = shared ? 'Глобальний блок' : (type || 'Новий блок (оберіть тип)');
        holder.appendChild(title);
        var label = shared || name;
        if (label) {
            var n = document.createElement('span');
            n.className = 'blk-name';
            n.textContent = '· ' + label;
            holder.appendChild(n);
        }
        if (shared) {
            holder.appendChild(badge('глобальний', 'is-shared'));
        }
        var used = shared ? {count: 0} : usedBy(item);
        item.setAttribute('data-used', used.count);
        if (used.count > 0) {
            holder.appendChild(badge('глобальний, використано: ' + used.count, 'is-shared'));
        }
        if (off) {
            holder.appendChild(badge('вимкнений', 'is-off'));
        }
        if (langs.length) {
            holder.appendChild(badge(langs.join(', ')));
        }
        // глобальний блок бере тип і дані з службової сторінки: власні поля не потрібні
        Array.prototype.forEach.call(item.querySelectorAll('[data-field]'), function (row) {
            var k = row.getAttribute('data-field');
            if (k === 'type' || k.indexOf('f_') === 0) {
                row.setAttribute('data-shared-hide', shared ? '1' : '');
                if (shared) {
                    row.style.display = 'none';
                } else if (k === 'type') {
                    row.style.display = '';
                }
            }
        });
    }

    function decorateAll() {
        document.querySelectorAll('.field-collection-item').forEach(decorate);
    }

    /* Видалення блока: завжди підтвердження; для глобального блока, що використовується, — з кількістю записів. */
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.field-collection-delete-button') : null;
        var item = btn ? btn.closest('.blk-item') : null;
        if (!item) {
            return;
        }
        var n = parseInt(item.getAttribute('data-used'), 10) || 0;
        var title = (item.querySelector('.blk-head') || {}).textContent || 'блок';
        var msg = n > 0
            ? 'Глобальний блок «' + usedBy(item).name + '» використовується на записах: ' + n + '. Після видалення вони перестануть його показувати. Видалити?'
            : 'Видалити блок «' + title.trim() + '»?';
        if (!window.confirm(msg)) {
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);


    /* Перетягування блоків за ручку. Порядок у збереженні = індекс у name полів, тому після скидання
     * перенумеровуємо name усередині кожної картки (id не чіпаємо: вони лишаються унікальними). */
    var dragged = null;

    function prefixOf(item) {
        var holder = item.closest('[data-prototype]');
        var m = holder ? /name="([^"]*?)__blk\d+__/.exec(holder.getAttribute('data-prototype') || '') : null;
        return m ? m[1] : null;
    }

    function renumber(box, prefix) {
        var items = Array.prototype.filter.call(box.children, function (el) { return el.classList.contains('field-collection-item'); });
        var re = new RegExp('^' + prefix.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(\\d+)(?=\\])');
        items.forEach(function (it, i) {
            it.querySelectorAll('[name]').forEach(function (el) {
                el.setAttribute('name', el.getAttribute('name').replace(re, prefix + i));
            });
        });
    }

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
            pl.over.parentNode.insertBefore(dragged, pl.after ? pl.over.nextSibling : pl.over);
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
        clearMarks();
        var prefix = prefixOf(item);
        if (prefix) {
            renumber(item.parentNode, prefix);
        }
    });

    function init() {
        var st = document.createElement('style');
        st.textContent = STYLE;
        document.head.appendChild(st);
        var watch = {childList: true, subtree: true};
        var obs = new MutationObserver(function () { run(); });
        // run сам змінює DOM (заголовки карток): на час запуску спостерігач вимкнено, інакше нескінченний цикл
        var run = function () { obs.disconnect(); refresh(document); decorateAll(); obs.observe(document.body, watch); };
        run();
        document.addEventListener('change', run);
        document.addEventListener('input', run);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());
