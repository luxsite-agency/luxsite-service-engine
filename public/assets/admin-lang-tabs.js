// SPDX-License-Identifier: Apache-2.0
// Copyright 2026 LuxSite (https://luxsite.agency). See LICENSE and NOTICE.

/* Мовні версії одного текстового чи HTML-поля - табами. Поле однієї групи впізнається за id: titleUk/titleRu (поля запису)
 * або ..._uk/..._ru (переклади додаткового поля). Лише вигляд: самі інпути, їхні назви й порядок відправки не міняються.
 * Підключати перед html-editor.js: перенесення в DOM після запуску редактора спорожнило б його iframe. */
(function () {
    'use strict';

    var ORDER = ['uk', 'ru', 'en', 'es'];
    var CONTROLS = 'textarea, input[type=text], input:not([type])';
    var SUFFIX = /^(.+?)(?:(Uk|Ru|En|Es)|_(uk|ru|en|es))$/;

    /* Колонка поля (EasyAdmin: div.колонки > div.form-group > label + .form-widget) */
    function unitOf(control) {
        var widget = control.closest('.form-widget');
        var row = widget && widget.parentElement;

        return row && row.classList.contains('form-group') ? row.parentElement : null;
    }

    function collect(root) {
        var groups = new Map(); // контейнер -> {основа id -> [мови]}
        root.querySelectorAll(CONTROLS).forEach(function (control) {
            var match = control.id && control.id.match(SUFFIX);
            var unit = match && unitOf(control);
            if (!unit || unit.closest('.lang-tabs')) {
                return;
            }
            var bases = groups.get(unit.parentElement) || new Map();
            var items = bases.get(match[1]) || [];
            items.push({lang: (match[2] || match[3]).toLowerCase(), unit: unit, control: control});
            bases.set(match[1], items);
            groups.set(unit.parentElement, bases);
        });

        return groups;
    }

    function build(items) {
        items.sort(function (a, b) { return ORDER.indexOf(a.lang) - ORDER.indexOf(b.lang); });

        var box = document.createElement('div');
        var nav = document.createElement('div');
        var panes = document.createElement('div');
        var label = items[0].unit.querySelector('label');
        var title = label ? label.textContent.trim().replace(new RegExp('\\s*\\b' + items[0].lang + '$', 'i'), '') : '';

        box.className = 'lang-tabs col-12';
        nav.className = 'lang-tabs-nav';
        panes.className = 'lang-tabs-panes';
        items[0].unit.before(box);
        // переклади додаткового поля підписані лише мовою: назву поля вже несе заголовок групи
        if (title && title.toLowerCase() !== items[0].lang) {
            var caption = document.createElement('span');
            caption.className = 'lang-tabs-title form-control-label' + (label.classList.contains('required') ? ' required' : '');
            caption.textContent = title;
            nav.appendChild(caption);
        }

        function show(active) {
            items.forEach(function (item) {
                var on = item === active;
                item.pane.classList.toggle('d-none', !on);
                item.button.classList.toggle('active', on);
                item.button.setAttribute('aria-pressed', on ? 'true' : 'false');
            });
        }

        items.forEach(function (item) {
            var spacer = item.unit.nextElementSibling;
            if (spacer && spacer.classList.contains('flex-fill')) {
                spacer.remove();
            }
            item.button = document.createElement('button');
            item.button.type = 'button';
            item.button.className = 'lang-tabs-button';
            item.button.textContent = item.lang;
            item.button.addEventListener('click', function () { show(item); });
            nav.appendChild(item.button);

            item.pane = document.createElement('div');
            item.pane.className = 'row';
            item.pane.appendChild(item.unit);
            panes.appendChild(item.pane);
            var own = item.unit.querySelector('label');
            if (own) {
                own.classList.add('visually-hidden');
            }
            // обов'язкове порожнє поле в прихованій мові: браузер не покаже підказку, поки таб закритий
            item.control.addEventListener('invalid', function () { show(item); });
        });

        box.append(nav, panes);
        show(items.find(function (item) { return item.unit.querySelector('.is-invalid, .invalid-feedback, .has-error'); }) || items[0]);
    }

    function boot() {
        collect(document).forEach(function (bases) {
            bases.forEach(function (items) {
                if (items.length > 1) {
                    build(items);
                }
            });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
    document.addEventListener('ea.collection.item-added', boot);
})();
