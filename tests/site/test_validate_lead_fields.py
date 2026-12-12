"""bin/site validate: app.lead_fields (#3) і app.lead.extra_fields (#80) разом — можна, той самий ключ в обох — помилка
(доповнення власника b-5c1d903f1d: «конфлікт імен полів — помилка validate/конфігу, а не мовчазне перекриття»)."""
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


class ValidateLeadFields(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="site-pack-lead."))
        self.pack = self.tmp / "pack"
        shutil.copytree(ROOT / "tests/site/pack-demo", self.pack, symlinks=True)

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def validate(self, params):
        p = self.pack / "config/parameters.yaml"
        p.write_text(p.read_text() + params)
        env = {**os.environ, "SITES_FILE": "tests/site/sites.yaml"}
        return subprocess.run(["bin/site", "validate", str(self.pack)], cwd=str(ROOT), env=env, capture_output=True, text=True)

    def test_both_sets_together_pass(self):
        r = self.validate("    app.lead_fields:\n        - { key: route, label: Маршрут, required: true }\n"
                          "    app.lead.extra_fields: [address, { key: topic, label: Тема }]\n")
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)

    def test_same_key_in_both_is_an_error(self):
        r = self.validate("    app.lead_fields:\n        - { key: address, label: Адреса }\n"
                          "    app.lead.extra_fields: [{ key: address, label: Адреса }]\n")
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("address", r.stdout + r.stderr)
        self.assertIn("app.lead.extra_fields", r.stdout + r.stderr)


if __name__ == "__main__":
    unittest.main()
