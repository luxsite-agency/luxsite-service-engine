"""bin/site deploy: вимоги розширення паку (composer.json → require) проти composer.lock рушія — підмножина правил Composer.
Дія: обмеження й версія з lock → наслідок: задовольняє чи ні (deploy зупиняється з назвою пакета)."""
import importlib.util
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location("site_validate", ROOT / "bin/site.d/_validate.py")
v = importlib.util.module_from_spec(spec)
spec.loader.exec_module(v)


class Constraints(unittest.TestCase):
    def test_satisfied(self):
        for c, ver in [("^8.1", "v8.1.11"), ("^8.1", "8.9.0"), ("^0.3", "0.3.9"), ("~8.1", "8.4.0"), ("~8.1.2", "8.1.9"),
                       (">=3.0", "3.30.0"), (">=3.0 <4.0", "3.30.0"), (">=3.0,<4.0", "3.9"), ("^3.3 || ^4.0", "4.0.0"),
                       ("^3.3|^4.0", "3.4.1"), ("8.1.*", "v8.1.11"), ("*", "1.2.3"), ("8.1.11", "v8.1.11"), ("==8.1.11", "8.1.11"),
                       ("!=8.1.10", "8.1.11"), ("1.0 - 2.0", "2.0.5"), ("^8.1@stable", "8.1.0"), ("v8.1.11", "8.1.11"), ("<=8.1.11", "8.1.11")]:
            self.assertTrue(v.satisfies(c, ver), f"{c} ← {ver}")

    def test_not_satisfied(self):
        for c, ver in [("^7.0", "v8.1.11"), ("^8.2", "8.1.11"), ("^0.3", "0.4.0"), ("~8.1.2", "8.2.0"), ("<4.0", "4.0.0"),
                       (">3.30.0", "3.30.0"), ("^3.3 || ^4.0", "5.0.0"), ("8.0.*", "8.1.0"), ("!=8.1.11", "8.1.11"),
                       ("1.0 - 2.0", "2.1.0"), ("^1.0", "dev-main"), ("^8.1", "8.1.0-beta1")]:
            self.assertFalse(v.satisfies(c, ver), f"{c} ← {ver}")


    def test_constraints_overlap(self):
        """provide/replace у composer.lock — обмеження, не версія: перетин із require розширення (рев'ю #112)."""
        for a, b in [("^1.0 || ^3.0", "1.0|2.0|3.0"), ("^3.0", "3.0.0"), ("^2.0", "2.0|3.0"), (">=1.5", "1.0|2.0"),
                     ("*", "1.0"), ("~1.1", "1.1|2.0"), ("^1.0", "*"), ("1.0 - 2.0", "2.0")]:
            self.assertTrue(v.overlaps(a, b), f"{a} ∩ {b}")
        for a, b in [("^4.0", "1.0|2.0|3.0"), ("^4.0", "3.0.0"), ("<1.0", "1.0"), (">3.0", "3.0"), ("^2.1", "2.0"),
                     ("^1.0", "dev-main")]:
            self.assertFalse(v.overlaps(a, b), f"{a} ∩ {b}")

if __name__ == "__main__":
    unittest.main()
