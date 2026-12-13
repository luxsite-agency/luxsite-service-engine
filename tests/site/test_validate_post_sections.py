"""bin/site validate: розділи статей app.post_sections — ключ [a-z][a-z0-9-]* до 32, префікси унікальні й не зарезервовані
(фіксовані розділи сайту, мови, перший сегмент калькулятора); app.blog_prefix поруч із розділами — попередження."""
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


class ValidatePostSections(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="site-pack-sections."))
        self.pack = self.tmp / "pack"
        shutil.copytree(ROOT / "tests/site/pack-demo", self.pack, symlinks=True)

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def validate(self, params):
        p = self.pack / "config/parameters.yaml"
        p.write_text(p.read_text() + params)
        env = {**os.environ, "SITES_FILE": "tests/site/sites.yaml"}
        return subprocess.run(["bin/site", "validate", str(self.pack)], cwd=str(ROOT), env=env, capture_output=True, text=True)

    def test_two_sections_pass(self):
        r = self.validate("    app.post_sections:\n        news: { prefix: news }\n        blog: { prefix: blog }\n    app.post_section_default: news\n")
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)

    def test_blog_prefix_with_sections_warns(self):
        r = self.validate("    app.blog_prefix: articles\n    app.post_sections:\n        news: { prefix: news }\n        blog: { prefix: blog }\n")
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        self.assertIn("app.blog_prefix", r.stdout + r.stderr)

    def assertFails(self, params, *needles):
        r = self.validate(params)
        self.assertNotEqual(r.returncode, 0, r.stdout + r.stderr)
        for n in needles:
            self.assertIn(n, r.stdout + r.stderr)

    def test_same_prefix_twice(self):
        self.assertFails("    app.post_sections:\n        news: { prefix: news }\n        blog: { prefix: news }\n", "app.post_sections", "news")

    def test_reserved_prefix(self):
        self.assertFails("    app.post_sections:\n        news: { prefix: news }\n        svc: { prefix: services }\n", "app.post_sections", "services")

    def test_locale_prefix(self):
        self.assertFails("    app.post_sections:\n        news: { prefix: news }\n        ru: { prefix: ru }\n", "app.post_sections", "ru")

    def test_capital_key(self):
        self.assertFails("    app.post_sections:\n        News: { prefix: news }\n", "app.post_sections", "News")

    def test_unknown_default(self):
        self.assertFails("    app.post_sections:\n        news: { prefix: news }\n    app.post_section_default: blog\n", "app.post_section_default")


if __name__ == "__main__":
    unittest.main()
