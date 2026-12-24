"""Візуальний режим HTML-полів адмінки (public/assets/html-editor.js) у справжньому браузері, без БД і PHP.

Дія → результат: що людина робить у полі → що йде у форму. Головне: нечіпане поле - байт-у-байт те саме.
Запуск: composer install (кладе public/assets/tinymce), pip install playwright, python -m unittest discover -s tests/browser
"""
import functools
import http.server
import json
import pathlib
import threading
import unittest
import urllib.parse

from playwright.sync_api import sync_playwright

ASSETS = pathlib.Path(__file__).resolve().parents[2] / 'public' / 'assets'
PLAIN = '<h2 class="t">Прибирання</h2>\n<p>Перший <strong>абзац</strong> &amp; текст.</p>\n<ul>\n<li>раз</li>\n<li>два</li>\n</ul>\n'
TABLE = "<table class='price'><tr><th style='color:red'>Ø</th><td>80</td></tr></table><p><img src=\"/a.webp\" alt=\"a\" width=10></p>"
FORM = '<form class="calc"><input name="phone" required><button type="submit">Ок</button></form><script>track()</script><p>текст</p>'
BARE = '<h2>Заголовок</h2>Текст без абзацу<br>другий рядок'
STYLED = '<h2>Заголовок</h2><a class="byline" href="/author/"><span class="ava">OD</span></a><p>текст</p>'
FIELDS = {'plain': PLAIN, 'table': TABLE, 'form': FORM, 'bare': BARE, 'styled': STYLED, 'empty': ''}


def esc(text):
    return text.replace('&', '&amp;').replace('<', '&lt;')


def page(fields, attrs=''):
    # перший \n після <textarea> браузер з'їдає - як і Twig-шаблон форми, пишемо його завжди
    areas = ''.join(f'<div class="wrap"><textarea id="{k}" name="{k}" data-html-editor="test" {attrs}>\n{esc(v)}</textarea></div>' for k, v in fields.items())
    return ('<!doctype html><html><head><meta charset="utf-8"></head><body><form id="f" method="post" action="/save">' + areas +
            '<button id="send">Зберегти</button></form><script src="/assets/html-editor.js"></script></body></html>')


class Handler(http.server.SimpleHTTPRequestHandler):
    html = ''
    posted = None
    broken = False

    def translate_path(self, path):
        return str(ASSETS / urllib.parse.urlsplit(path).path.removeprefix('/assets/'))

    def do_GET(self):
        if self.path.startswith('/assets/') and not (Handler.broken and 'tinymce' in self.path):
            return super().do_GET()
        body = Handler.html.encode() if self.path == '/' else b''
        self.send_response(200 if body else 404)
        self.send_header('Content-Type', 'text/html; charset=utf-8')
        self.end_headers()
        self.wfile.write(body)

    def do_POST(self):
        raw = self.rfile.read(int(self.headers['Content-Length'])).decode()
        Handler.posted = {k: v.replace('\r\n', '\n') for k, v in urllib.parse.parse_qsl(raw, keep_blank_values=True)}
        self.send_response(200)
        self.end_headers()
        self.wfile.write(b'saved')

    def log_message(self, *args):
        pass


class HtmlEditorTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        assert (ASSETS / 'tinymce' / 'tinymce.min.js').is_file(), 'спершу composer install: нема public/assets/tinymce'
        cls.server = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Handler)
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()
        cls.pw = sync_playwright().start()
        cls.browser = cls.pw.chromium.launch()

    @classmethod
    def tearDownClass(cls):
        cls.browser.close()
        cls.pw.stop()
        cls.server.shutdown()

    def setUp(self):
        Handler.posted, Handler.broken = None, False
        self.context = self.browser.new_context(viewport={'width': 1200, 'height': 4000})
        self.page = self.context.new_page()
        self.errors, self.missing = [], []
        self.page.on('pageerror', lambda e: self.errors.append(str(e)))
        self.page.on('response', lambda r: r.status >= 400 and '/assets/' in r.url and self.missing.append(r.url))

    def tearDown(self):
        self.context.close()

    def open(self, fields=None, attrs='', visual=()):
        Handler.html = page(FIELDS if fields is None else fields, attrs)
        self.page.goto(f'http://127.0.0.1:{self.server.server_port}/')
        for name in visual:
            self.page.wait_for_function('n => window.tinymce && tinymce.get(n) && tinymce.get(n).initialized', arg=name)
        self.page.wait_for_timeout(300)

    def is_visual(self, name):
        return self.page.evaluate('n => !!(window.tinymce && tinymce.get(n))', name)

    def note(self, name):
        return self.page.locator(f'.wrap:has(#{name}) .form-text').inner_text()

    def body(self, name):
        return self.page.frame_locator(f'#{name}_ifr').locator('body')

    def button(self, name, text):
        return self.page.locator(f'.wrap:has(#{name}) .html-editor-switch button', has_text=text)

    def send(self):
        self.page.click('#send')
        self.page.wait_for_load_state()
        self.assertIsNotNone(Handler.posted, 'форма відправлена')
        return Handler.posted

    def test_moved_field_keeps_its_text(self):
        """Перетягування блока (admin-blocks.js): редактор закривається перед перенесенням і відкривається знову."""
        self.open(visual=['plain', 'table', 'bare', 'empty'])
        self.body('plain').locator('li').last.click()
        self.page.keyboard.press('End')
        self.page.keyboard.type(' і ще')
        self.page.evaluate("""() => {
            const area = document.getElementById('plain'), wrap = area.parentNode;
            area.dispatchEvent(new CustomEvent('admin.html.before-move'));
            wrap.parentNode.insertBefore(wrap, document.getElementById('send'));
            area.dispatchEvent(new CustomEvent('admin.html.after-move'));
        }""")
        self.page.wait_for_function("() => tinymce.get('plain') && tinymce.get('plain').initialized")
        self.assertIn('два і ще', self.body('plain').inner_text())
        sent = self.send()
        self.assertIn('<li>два і ще</li>', sent['plain'])
        self.assertEqual(TABLE, sent['table'])

    def test_untouched_fields_are_sent_byte_for_byte(self):
        self.open(visual=['plain', 'table', 'bare', 'empty'])
        self.assertEqual(FIELDS, self.send())
        self.assertEqual([], self.errors)
        self.assertEqual([], self.missing, 'усі потрібні файли TinyMCE скопійовані')

    def test_markup_editor_would_change_stays_code_with_note(self):
        self.open(visual=['plain', 'table', 'bare', 'empty'])
        self.assertEqual({'plain': True, 'table': True, 'form': False, 'bare': True, 'styled': False, 'empty': True}, {n: self.is_visual(n) for n in FIELDS})
        for name in ('form', 'styled'):
            self.assertTrue(self.page.locator('#' + name).is_visible(), name)
            self.assertIn('лише кодом', self.note(name))
        self.assertEqual('', self.note('plain'))
        self.assertEqual('true', self.button('plain', 'Візуально').get_attribute('aria-pressed'))
        self.assertEqual('true', self.button('form', 'HTML').get_attribute('aria-pressed'))

    def test_edit_changes_only_that_field_and_keeps_its_markup(self):
        self.open(visual=['plain', 'table', 'bare', 'empty'])
        self.body('plain').locator('li').last.click()
        self.page.keyboard.press('End')
        self.page.keyboard.type(' і ще')
        sent = self.send()
        self.assertIn('<h2 class="t">Прибирання</h2>', sent['plain'])
        self.assertIn('<p>Перший <strong>абзац</strong> &amp; текст.</p>', sent['plain'])
        self.assertIn('<li>два і ще</li>', sent['plain'])
        self.assertEqual({k: v for k, v in FIELDS.items() if k != 'plain'}, {k: v for k, v in sent.items() if k != 'plain'})

    def test_text_without_paragraphs_is_wrapped_only_after_edit(self):
        self.open({'bare': BARE, 'plain': PLAIN}, visual=['bare', 'plain'])
        self.assertIn('загорне', self.note('bare'))
        self.body('bare').locator('h2').click()
        self.page.keyboard.press('End')
        self.page.keyboard.type(' 2')
        sent = self.send()
        self.assertEqual('<h2>Заголовок 2</h2><p>Текст без абзацу<br>другий рядок</p>', sent['bare'].replace('\n', ''))
        self.assertEqual(PLAIN, sent['plain'])

    def test_undone_edit_sends_original(self):
        self.open(visual=['plain'])
        self.body('plain').locator('p').click()
        self.page.keyboard.type('extra')  # латиницею: кирилицю Playwright вставляє без keydown, і TinyMCE не веде історію
        self.assertIn('extra', self.page.input_value('#plain'))
        for _ in range(3):
            self.page.keyboard.press('Control+z')
        self.assertEqual(PLAIN, self.send()['plain'])

    def test_whitespace_edit_inside_pre_is_kept(self):
        self.open({'pre': '<p>a</p><pre>one two</pre>'}, visual=['pre'])
        self.body('pre').locator('pre').click()
        self.page.keyboard.press('Home')
        self.page.keyboard.press('Space')
        self.page.keyboard.press('Space')
        self.assertIn('<pre>  one two</pre>', self.send()['pre'])

    def test_text_typed_while_editor_starts_is_kept(self):
        Handler.html = page({'plain': PLAIN})
        # значення textarea міняється одразу після виклику init(), як від набору на повільному з'єднанні
        self.page.add_init_script('''let lib; Object.defineProperty(window, "tinymce", {get: () => lib, set: v => { lib = v; const init = v.init.bind(v);
            v.init = o => { const r = init(o); o.target.value = "<p>набрано під час старту</p>"; return r; }; }});''')
        self.page.goto(f'http://127.0.0.1:{self.server.server_port}/')
        self.page.wait_for_function('() => window.tinymce && tinymce.get("plain") && tinymce.get("plain").initialized')
        self.page.wait_for_timeout(300)
        self.assertEqual('набрано під час старту', self.body('plain').inner_text().strip())
        self.assertEqual({'plain': '<p>набрано під час старту</p>'}, self.send())

    def test_heading_and_new_paragraph_from_toolbar(self):
        self.open({'empty': ''}, visual=['empty'])
        self.body('empty').click()
        self.page.keyboard.type('Назва')
        self.page.locator('button[aria-label^="Стиль"]').click()
        self.page.locator('.tox-collection__item', has_text='Заголовок 2').click()
        self.page.keyboard.press('End')
        self.page.keyboard.press('Enter')
        self.page.keyboard.press('Enter')
        self.page.keyboard.type('Текст')
        self.assertEqual('<h2>Назва</h2><p>Текст</p>', self.send()['empty'].replace('\n', ''))

    def test_switch_to_code_and_back_keeps_edits_and_choice(self):
        self.open(visual=['plain', 'table', 'bare', 'empty'])
        self.button('plain', 'HTML').click()
        self.assertEqual(PLAIN, self.page.input_value('#plain'), 'перемикання саме по собі нічого не міняє')
        self.assertTrue(self.is_visual('table'), 'інші поля лишаються як були')
        self.page.fill('#plain', '<p>з коду</p>')
        self.button('plain', 'Візуально').click()
        self.page.wait_for_function('() => tinymce.get("plain") && tinymce.get("plain").initialized')
        self.assertEqual('з коду', self.body('plain').inner_text().strip())
        self.button('plain', 'HTML').click()
        self.assertEqual('<p>з коду</p>', self.page.input_value('#plain'))
        self.page.reload()
        self.page.wait_for_timeout(500)
        self.assertFalse(self.is_visual('plain'), 'вибір «HTML» запам\'ятовується')
        self.assertTrue(self.page.locator('#plain').is_visible())

    def test_pasted_formatting_is_removed(self):
        self.open({'empty': ''}, visual=['empty'])
        html = '<h1 style="color:red">А</h1><p class="MsoNormal" style="margin:0"><span lang="uk">Б <b>в</b></span></p><p><a href="/x/" target="_top" style="x">г</a></p>'
        self.page.evaluate('''h => { const e = tinymce.get("empty"); e.focus(); const d = new DataTransfer(); d.setData("text/html", h); d.setData("text/plain", "x");
            e.getBody().dispatchEvent(new ClipboardEvent("paste", {clipboardData: d, bubbles: true, cancelable: true})); }''', html)
        self.page.wait_for_timeout(300)
        self.assertRegex(self.send()['empty'].replace('\n', ''), r'^<h2>А</h2><p>Б <(b|strong)>в</(b|strong)></p><p><a href="/x/">г</a></p>$')

    def test_required_empty_field_does_not_block_the_form(self):
        self.open({'empty': ''}, attrs='required', visual=['empty'])
        self.assertEqual({'empty': ''}, self.send(), 'порожнє обов\'язкове поле перевіряє сервер')

    def test_field_in_hidden_tab_starts_when_shown(self):
        Handler.html = page({'plain': PLAIN}).replace('<div class="wrap">', '<div class="wrap" style="display:none">')
        self.page.goto(f'http://127.0.0.1:{self.server.server_port}/')
        self.page.wait_for_timeout(400)
        self.assertFalse(self.is_visual('plain'))
        self.page.evaluate('() => { document.querySelector(".wrap").style.display = ""; }')
        self.page.wait_for_function('() => window.tinymce && tinymce.get("plain") && tinymce.get("plain").initialized')
        self.assertEqual({'plain': PLAIN}, self.send())

    def test_missing_editor_files_leave_the_code_field(self):
        Handler.broken = True
        self.open({'plain': PLAIN}, attrs='required')
        self.assertTrue(self.page.locator('#plain').is_visible())
        self.assertIn('не завантажився', self.note('plain'))
        self.assertEqual({'plain': PLAIN}, self.send())


if __name__ == '__main__':
    unittest.main()
