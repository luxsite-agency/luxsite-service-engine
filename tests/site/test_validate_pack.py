"""bin/site validate: пак із symlink будь-де поза .git — відмова, ціль лінка не читається (рев'ю engine-ops PR #2, 27.11.2026).
Дія: validate паку з лінком → наслідок: exit ≠ 0, у повідомленні шлях лінка і «символьне посилання», без вмісту файла сервера."""
import os
import shutil
import subprocess
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]


class ValidatePackSymlinks(unittest.TestCase):
    def setUp(self):
        self.tmp = Path(tempfile.mkdtemp(prefix="site-pack-link."))
        self.pack = self.tmp / "pack"
        shutil.copytree(ROOT / "tests/site/pack-demo", self.pack, symlinks=True)

    def tearDown(self):
        shutil.rmtree(self.tmp, ignore_errors=True)

    def validate(self):
        env = {**os.environ, "SITES_FILE": "tests/site/sites.yaml"}
        return subprocess.run(["bin/site", "validate", str(self.pack)], cwd=str(ROOT), env=env, capture_output=True, text=True)

    def test_clean_pack_passes(self):
        r = self.validate()
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)

    def test_symlink_anywhere_is_refused_without_reading_target(self):
        secret = self.tmp / "secret.txt"
        secret.write_text("TOP-SECRET-MARKER-9f3a\n")
        cases = {"config/parameters.yaml": secret, "themes/demo/theme.css": secret, "templates/partials/evil.html.twig": secret,
                 "translations/messages.uk.yaml": secret, "content/dir": self.tmp, "broken.yaml": self.tmp / "nonexistent"}
        for rel, target in cases.items():
            with self.subTest(rel=rel):
                p = self.pack / rel
                p.parent.mkdir(parents=True, exist_ok=True)
                if p.exists() or p.is_symlink():
                    p.unlink()
                p.symlink_to(target)
                r = self.validate()
                self.assertNotEqual(r.returncode, 0, "пак із symlink мав бути відкинутий")
                self.assertIn("символьне посилання", r.stdout + r.stderr)
                self.assertIn(rel, r.stdout + r.stderr)
                self.assertNotIn("TOP-SECRET-MARKER-9f3a", r.stdout + r.stderr, "вміст цілі лінка не має потрапити у вивід")
                p.unlink()
                if rel == "config/parameters.yaml":
                    shutil.copy(ROOT / "tests/site/pack-demo" / rel, p)


class ValidatePackSize(ValidatePackSymlinks):
    """Межа розміру паку: типово 30 МБ, site.yaml max_mb — інша (довідник на десятки тисяч сторінок зі своєю статикою)."""

    test_clean_pack_passes = None
    test_symlink_anywhere_is_refused_without_reading_target = None

    def fill(self, mb):
        for i in range(mb // 4):
            p = self.pack / f"themes/demo/big-{i}.webp"
            with open(p, "wb") as f:
                f.truncate(4 * 1024 * 1024)

    def set_limit(self, value):
        with open(self.pack / "site.yaml", "a", encoding="utf-8") as f:
            f.write(f"\nmax_mb: {value}\n")

    def test_default_limit_refuses_and_names_the_key(self):
        self.fill(36)
        r = self.validate()
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("пак більше 30 МБ", r.stdout + r.stderr)
        self.assertIn("max_mb", r.stdout + r.stderr)

    def test_own_limit_is_applied(self):
        self.set_limit(40)
        self.fill(36)
        r = self.validate()
        self.assertEqual(r.returncode, 0, r.stdout + r.stderr)
        self.fill(44)
        r = self.validate()
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("пак більше 40 МБ", r.stdout + r.stderr)

    def test_bad_limit_is_refused(self):
        self.set_limit(5000)
        r = self.validate()
        self.assertNotEqual(r.returncode, 0)
        self.assertIn("max_mb", r.stdout + r.stderr)


if __name__ == "__main__":
    unittest.main()
