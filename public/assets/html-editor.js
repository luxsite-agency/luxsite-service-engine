/* Візуальний редактор HTML-полів адмінки (HtmlField): TinyMCE з нашого сервера, поруч перемикач «HTML».
 *
 * Головне правило - не псувати розмітку (через це 23.11.2026 прибрали Trix):
 *  1. Перед показом перевіряємо, що редактор віддає рівно ту розмітку, яку отримав. Ні - поле лишається кодом.
 *     Єдиний виняток - простий текст без <p> (старі описи): редактор загорне його в абзаци, про це пише підказка.
 *  2. У textarea пишемо лише після справжньої правки. Поле, якого не чіпали, іде у форму байт-у-байт.
 *
 * Файли TinyMCE (GPL-2.0-or-later) кладе composer: bin/admin-editor-assets.php, public/assets/tinymce.
 */
(function () {
    'use strict';

    var KEY = 'admin-html-editor-mode';
    var BASE = ((document.currentScript && document.currentScript.src) || '').replace(/\/html-editor\.js.*$/, '') + '/tinymce';
    var BLOCKS = /^(address|article|aside|blockquote|body|br|caption|col|colgroup|dd|details|div|dl|dt|figcaption|figure|footer|form|h[1-6]|header|hr|iframe|li|main|nav|ol|p|pre|section|summary|table|tbody|td|tfoot|th|thead|tr|ul|video)$/;
    var BOOLEAN = /^(allowfullscreen|async|autoplay|checked|controls|defer|disabled|hidden|loop|muted|open|playsinline|required|reversed)$/;
    var LOSSY = 'Тут складна розмітка: візуальний редактор її змінив би, тому правка лише кодом.';
    var LOOSE = 'Частина тексту тут без абзаців: після правки редактор загорне її в абзаци.';
    var PLAIN_INLINE = /^(a|abbr|b|br|code|em|i|img|s|small|strong|sub|sup|u)$/;
    var FAILED = 'Візуальний редактор не завантажився, правка кодом.';
    var UK = {
        'Undo': 'Скасувати', 'Redo': 'Повторити', 'Blocks': 'Стиль абзацу', 'Block {0}': 'Стиль: {0}', 'Paragraph': 'Абзац',
        'Bold': 'Жирний', 'Italic': 'Курсив', 'Bullet list': 'Список', 'Numbered list': 'Нумерований список',
        'Blockquote': 'Цитата', 'Clear formatting': 'Прибрати форматування', 'Find and replace': 'Знайти й замінити',
        'Find and Replace': 'Знайти й замінити', 'Find': 'Знайти', 'Replace with': 'Замінити на', 'Replace': 'Замінити',
        'Replace all': 'Замінити все', 'Previous': 'Назад', 'Next': 'Далі', 'Match case': 'Враховувати регістр',
        'Find whole words only': 'Лише цілі слова', 'Find in selection': 'Шукати у виділеному', 'Fullscreen': 'На весь екран',
        'Could not find the specified string.': 'Нічого не знайдено.', 'Insert/edit link': 'Посилання', 'Insert/Edit Link': 'Посилання',
        'Link': 'Посилання', 'Remove link': 'Прибрати посилання', 'Open link': 'Відкрити посилання', 'URL': 'Адреса',
        'Text to display': 'Текст посилання', 'Save': 'Зберегти', 'Cancel': 'Скасувати', 'Close': 'Закрити', 'OK': 'Гаразд',
        'Table': 'Таблиця', 'Insert table': 'Вставити таблицю', 'Table properties': 'Властивості таблиці', 'Delete table': 'Видалити таблицю',
        'Cell': 'Комірка', 'Row': 'Рядок', 'Column': 'Стовпець', 'Cell properties': 'Властивості комірки', 'Row properties': 'Властивості рядка',
        'Merge cells': "Об'єднати комірки", 'Split cell': 'Розділити комірку', 'Insert row before': 'Рядок вище', 'Insert row after': 'Рядок нижче',
        'Delete row': 'Видалити рядок', 'Cut row': 'Вирізати рядок', 'Copy row': 'Копіювати рядок', 'Paste row before': 'Вставити рядок вище',
        'Paste row after': 'Вставити рядок нижче', 'Insert column before': 'Стовпець ліворуч', 'Insert column after': 'Стовпець праворуч',
        'Delete column': 'Видалити стовпець', '{0} words': 'Слів: {0}', '{0} characters': 'Символів: {0}', 'Word count': 'Кількість слів',
        'More...': 'Ще', 'Reveal or hide additional toolbar items': 'Ще кнопки', 'Resize': 'Змінити висоту', 'Editor': 'Редактор', 'Rich Text Area': 'Текст'
    };
    var library = null;

    function mode() {
        try {
            return window.localStorage.getItem(KEY) === 'html' ? 'html' : 'visual';
        } catch (e) {
            return 'visual';
        }
    }

    function remember(value) {
        try {
            window.localStorage.setItem(KEY, value);
        } catch (e) { /* приватне вікно: вибір просто не запам'ятається */ }
    }

    function dark() {
        return document.body.classList.contains('ea-dark-scheme') || document.documentElement.getAttribute('data-bs-theme') === 'dark';
    }

    function load(version) {
        if (!library) {
            library = new Promise(function (resolve, reject) {
                var script = document.createElement('script');
                script.src = BASE + '/tinymce.min.js?v=' + encodeURIComponent(version);
                script.onload = function () {
                    if (!window.tinymce) {
                        reject(new Error('tinymce'));
                        return;
                    }
                    window.tinymce.addI18n('uk', UK);
                    resolve(window.tinymce);
                };
                script.onerror = reject;
                document.head.appendChild(script);
            });
        }

        return library;
    }

    /* Розмітка без того, що на сторінці нічого не змінює: пробіли між блоками, порядок атрибутів, запис style */
    function canon(html) {
        var tokens = [];
        var probe = document.createElement('i');

        function attribute(node, name) {
            var value = node.getAttribute(name);
            if (BOOLEAN.test(name)) {
                return name;
            }
            if (name === 'style') {
                probe.style.cssText = value;
                value = probe.style.cssText || value;
            } else if (name === 'class') {
                value = value.trim().split(/\s+/).join(' ');
            }

            return name + '=' + value;
        }

        function walk(parent, pre) {
            for (var node = parent.firstChild; node; node = node.nextSibling) {
                if (node.nodeType === 3) {
                    var last = tokens[tokens.length - 1];
                    if (last && last.text !== undefined) {
                        last.text += node.data;
                    } else {
                        tokens.push({text: node.data, pre: pre});
                    }
                } else if (node.nodeType === 1) {
                    var name = node.localName;
                    var edge = BLOCKS.test(name);
                    tokens.push({tag: '<' + [name].concat(node.getAttributeNames().sort().map(attribute.bind(null, node))).join('|') + '>', edge: edge});
                    walk(name === 'template' ? node.content : node, pre || name === 'pre' || name === 'textarea');
                    tokens.push({tag: '</' + name + '>', edge: edge});
                } else {
                    tokens.push({tag: '<!' + node.nodeType + node.data + '>', edge: false});
                }
            }
        }

        walk(new DOMParser().parseFromString('<!doctype html><body>' + html, 'text/html').body, false);

        return tokens.map(function (token, i) {
            if (token.text === undefined) {
                return token.tag;
            }
            if (token.pre) {
                return token.text; // у <pre> пробіли й переноси - це вміст
            }
            var text = token.text.replace(/[ \t\r\n\f]+/g, ' ');
            if (i === 0 || tokens[i - 1].edge) {
                text = text.replace(/^ /, '');
            }
            if (i === tokens.length - 1 || tokens[i + 1].edge) {
                text = text.replace(/ $/, '');
            }

            return text;
        }).join('');
    }

    /* Той самий HTML, де простий текст без абзацу загорнуто в <p>; null - поза абзацами є щось своє (клас, кнопка, поле) */
    function paragraphs(html) {
        var body = new DOMParser().parseFromString('<!doctype html><body>' + html, 'text/html').body;
        var run = [];

        function plain(node) {
            if (node.nodeType === 3) {
                return true;
            }

            return node.nodeType === 1 && PLAIN_INLINE.test(node.localName) && !node.hasAttribute('class') && !node.hasAttribute('style')
                && !node.hasAttribute('id') && Array.from(node.childNodes).every(plain);
        }

        function wrap() {
            var filled = run.some(function (node) {
                return node.nodeType !== 3 || /[^ \t\r\n\f]/.test(node.data);
            });
            if (filled) {
                if (!run.every(plain)) {
                    return false;
                }
                var p = body.ownerDocument.createElement('p');
                run[0].before(p);
                p.append.apply(p, run);
            }
            run = [];

            return true;
        }

        var nodes = Array.from(body.childNodes);
        for (var i = 0; i < nodes.length; i++) {
            if (nodes[i].nodeType === 1 && nodes[i].localName !== 'br' && BLOCKS.test(nodes[i].localName)) {
                if (!wrap()) {
                    return null;
                }
            } else {
                run.push(nodes[i]);
            }
        }

        return wrap() ? body.innerHTML : null;
    }

    /* Вставлене з Word, Google Docs чи сайту: лишаємо структуру, чуже оформлення знімаємо */
    function cleanPasted(root) {
        root.querySelectorAll('style,script,meta,link,title').forEach(function (node) {
            node.remove();
        });
        root.querySelectorAll('*').forEach(function (node) {
            node.getAttributeNames().forEach(function (name) {
                if (!/^(href|src|alt|title|colspan|rowspan|width|height)$/.test(name)) {
                    node.removeAttribute(name);
                }
            });
        });
        root.querySelectorAll('span,font,o\\:p').forEach(function (node) {
            node.replaceWith.apply(node, Array.from(node.childNodes));
        });
        root.querySelectorAll('h1').forEach(function (node) {
            var h2 = document.createElement('h2');
            h2.append.apply(h2, Array.from(node.childNodes));
            node.replaceWith(h2);
        });
    }

    function attach(area) {
        if (area.dataset.htmlEditorReady) {
            return;
        }
        area.dataset.htmlEditorReady = '1';

        var version = area.getAttribute('data-html-editor') || '';
        var required = area.required;
        var editor = null;
        var wanted = null;
        var source = '';
        var baseline = ''; // що редактор віддає до першої правки
        var buttons = {};
        var bar = document.createElement('div');
        var group = document.createElement('div');
        var note = document.createElement('span');

        bar.className = 'html-editor-switch d-flex align-items-center gap-2 mb-2';
        group.className = 'btn-group btn-group-sm';
        group.setAttribute('role', 'group');
        note.className = 'form-text m-0';
        [['visual', 'Візуально'], ['html', 'HTML']].forEach(function (item) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-secondary';
            button.textContent = item[1];
            button.addEventListener('click', function () {
                remember(item[0]);
                show(item[0]);
            });
            buttons[item[0]] = button;
            group.appendChild(button);
        });
        bar.append(group, note);
        area.parentNode.insertBefore(bar, area);

        function mark(value, text) {
            Object.keys(buttons).forEach(function (key) {
                buttons[key].classList.toggle('btn-primary', key === value);
                buttons[key].classList.toggle('btn-secondary', key !== value);
                buttons[key].setAttribute('aria-pressed', key === value ? 'true' : 'false');
            });
            note.textContent = text || '';
        }

        /* remove() TinyMCE сам пише у textarea свій варіант HTML: повертаємо те, що там було */
        function close() {
            if (editor) {
                var value = area.value;
                editor.remove();
                editor = null;
                area.value = value;
            }
            area.required = required;
        }

        function content() {
            var html = editor.getContent();
            if (!/\u00a0|&nbsp;/.test(source)) { // нерозривні пробіли й порожні абзаци, яких у тексті не було, - від самого редактора
                html = html.replace(/\u00a0|&nbsp;/g, ' ').replace(/<p>\s*<\/p>\s*/g, '');
            }

            return html;
        }

        function sync() {
            if (!editor) {
                return;
            }
            var html = content();
            var value = canon(html) === baseline ? source : html;
            if (area.value !== value) {
                area.value = value;
                area.dispatchEvent(new Event('input', {bubbles: true}));
                area.dispatchEvent(new Event('change', {bubbles: true}));
            }
        }

        function show(value) {
            wanted = value;
            if (value === 'html') {
                sync();
                close();
                mark('html');
                return;
            }
            if (editor) {
                return;
            }
            mark('visual');
            load(version).then(function (tinymce) {
                return wanted === 'visual' && !editor ? open(tinymce) : null;
            }).catch(function () {
                close();
                mark('html', FAILED);
            });
        }

        function open(tinymce) {
            source = area.value;
            area.required = false; // прихована textarea з required мовчки блокує відправку; порожнє поле перевірить сервер

            return tinymce.init({
                target: area,
                license_key: 'gpl',
                base_url: BASE,
                suffix: '.min',
                cache_suffix: '?v=' + encodeURIComponent(version),
                language: 'uk',
                skin: dark() ? 'oxide-dark' : 'oxide',
                content_css: dark() ? 'dark' : 'default',
                content_style: 'body{margin:12px 16px;font-size:15px;line-height:1.55}img{max-width:100%;height:auto}table{border-collapse:collapse}td,th{border:1px solid #bbb;padding:4px 8px}',
                promotion: false,
                branding: false,
                menubar: false,
                elementpath: false,
                contextmenu: false,
                browser_spellcheck: true,
                min_height: 320,
                height: 420,
                plugins: 'lists link table fullscreen searchreplace wordcount',
                toolbar: 'undo redo | blocks | bold italic | bullist numlist | link | table | blockquote | removeformat | searchreplace fullscreen',
                block_formats: 'Абзац=p; Заголовок 2=h2; Заголовок 3=h3; Заголовок 4=h4',
                valid_elements: '*[*]',
                entity_encoding: 'raw',
                convert_urls: false,
                indent: /\n/.test(source.trim()),
                object_resizing: false,
                link_title: false,
                link_target_list: false,
                allow_unsafe_link_target: true, // інакше дописує rel=noopener у чужі посилання (браузери й так це роблять)
                table_default_attributes: {},
                table_default_styles: {},
                table_use_colgroups: false,
                table_sizing_mode: 'responsive',
                table_resize_bars: false,
                table_advtab: false,
                table_cell_advtab: false,
                table_row_advtab: false,
                table_appearance_options: false,
                // у textarea пишемо самі (sync) - TinyMCE при відправці форми переписав би й нечіпані поля
                add_form_submit_trigger: false,
                add_unload_trigger: false,
                submit_patch: false,
                paste_postprocess: function (instance, args) {
                    if (!args.internal) {
                        cleanPasted(args.node);
                    }
                },
                setup: function (instance) {
                    instance.on('change input undo redo', sync);
                }
            }).then(function (list) {
                editor = list[0] || null;
                if (!editor) {
                    throw new Error('init');
                }
                if (area.value !== source) { // людина встигла щось набрати, поки редактор вантажився
                    source = area.value;
                    editor.setContent(source);
                    editor.undoManager.clear();
                }
                baseline = canon(editor.getContent());
                if (wanted !== 'visual') {
                    close();
                } else if (baseline !== canon(source)) {
                    var wrapped = paragraphs(source);
                    if (wrapped !== null && baseline === canon(wrapped)) {
                        mark('visual', LOOSE);
                    } else {
                        close();
                        mark('html', LOSSY);
                    }
                }
            });
        }

        // Перенесення в DOM (перетягування блоків) спорожнює iframe редактора: до нього редактор закривається, після - знову
        var moved = false;
        area.addEventListener('admin.html.before-move', function () {
            moved = editor !== null;
            if (moved) {
                sync();
                close();
            }
        });
        area.addEventListener('admin.html.after-move', function () {
            if (moved) {
                moved = false;
                show('visual');
            }
        });

        if (area.form) {
            area.form.addEventListener('submit', sync, true);
        }

        if (mode() === 'html') {
            show('html');
            return;
        }
        // форма міста має понад 20 таких полів: редактор вмикаємо, коли поле з'являється на екрані (вкладки, прокрутка)
        mark('visual');
        if (!('IntersectionObserver' in window)) {
            show('visual');
            return;
        }
        var observer = new IntersectionObserver(function (entries) {
            if (entries.some(function (entry) { return entry.isIntersecting; })) {
                observer.disconnect();
                if (wanted === null) {
                    show('visual');
                }
            }
        }, {rootMargin: '300px'});
        observer.observe(area);
    }

    function boot() {
        document.querySelectorAll('textarea[data-html-editor]').forEach(attach);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
    document.addEventListener('ea.collection.item-added', boot);
})();
