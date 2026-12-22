"""app.entity_pages: bin/site validate відхиляє префікс, який рушій мовчки проігнорував би чи віддав іншому маршруту."""
import importlib.util
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location("site_validate", ROOT / "bin/site.d/_validate.py")
validate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(validate)


class EntityPagesTest(unittest.TestCase):
    def errors(self, pages, extra=None):
        with tempfile.TemporaryDirectory() as pack:
            return validate.entity_pages_errors({"app.entity_pages": pages, **(extra or {})}, pack)

    def test_valid_and_empty(self):
        self.assertEqual([], self.errors({"work": "case", "member": "master"}))
        self.assertEqual([], self.errors({}))

    def test_list_page_with_the_same_slug_is_fine(self):
        with tempfile.TemporaryDirectory() as pack:
            (Path(pack) / "content").mkdir()
            (Path(pack) / "content/seed.yaml").write_text("pages:\n- slug: case\ncategories:\n- slug: seo\n", encoding="utf-8")
            check = lambda prefix: validate.entity_pages_errors(
                {"app.entity_pages": {"work": prefix}, "app.catalog.url_scheme": "root"}, pack)
            self.assertEqual([], check("case"))
            self.assertEqual(1, len(check("seo")))

    def test_rejected(self):
        for pages, extra in (
            ({"post": "x"}, None),
            ({"work": "Кейс"}, None),
            ({"work": "services"}, None),
            ({"work": "novyny"}, {"app.blog_prefix": "novyny"}),
            ({"work": "case", "member": "case"}, None),
            (["case"], None),
        ):
            with self.subTest(pages=pages):
                self.assertEqual(1, len(self.errors(pages, extra)))


if __name__ == "__main__":
    unittest.main()
