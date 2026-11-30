"""v1.0.1 (SPEC §10): pcov loaded per run, measured coverage floor."""

from __future__ import annotations

import shutil
import sys
import tempfile
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts"))

import checks  # noqa: E402


class CoverageArgs(unittest.TestCase):
    def setUp(self) -> None:
        self.home = Path(tempfile.mkdtemp())
        self.addCleanup(shutil.rmtree, self.home, ignore_errors=True)

    def test_loaded_driver_needs_no_flag(self) -> None:
        self.assertEqual(checks.coverage_args("pcov", {}, self.home), [])

    def test_no_driver_and_no_dll_runs_unmeasured(self) -> None:
        self.assertEqual(checks.coverage_args(None, {}, self.home), [])

    def test_per_user_dll_is_loaded_with_d_extension(self) -> None:
        dll = self.home / ".toolchains" / "php-ext" / "php_pcov.dll"
        dll.parent.mkdir(parents=True)
        dll.write_bytes(b"")
        self.assertEqual(checks.coverage_args(None, {}, self.home), ["-d", f"extension={dll}"])

    def test_env_override_wins(self) -> None:
        dll = self.home / "custom.dll"
        dll.write_bytes(b"")
        env = {"AFORO_PCOV_DLL": str(dll)}
        self.assertEqual(checks.coverage_args(None, env, self.home), ["-d", f"extension={dll}"])


class Gate(unittest.TestCase):
    def test_measured_v101_numbers_pass(self) -> None:
        self.assertTrue(checks.gate(46.4, 96.6))

    def test_below_line_floor_fails(self) -> None:
        self.assertFalse(checks.gate(45.9, 96.6))

    def test_below_domain_floor_fails(self) -> None:
        self.assertFalse(checks.gate(90.0, 89.9))


if __name__ == "__main__":
    unittest.main()
