#!/usr/bin/env python3
"""
Security tests for LiteControl backup_helper.py and backup.sh (Audit 03-backup).
"""

import io
import json
import os
import re
import shutil
import stat
import subprocess
import sys
import tarfile
import tempfile
import unittest
from pathlib import Path

REPO_ROOT = Path(__file__).resolve().parents[2]
BACKUP_HELPER = REPO_ROOT / "scripts" / "ubuntu" / "lib" / "backup_helper.py"
BACKUP_SH = REPO_ROOT / "scripts" / "ubuntu" / "commands" / "backup.sh"


def make_tar_gz(dest: Path, entries: list[tuple[str, bytes | str, dict]]) -> None:
    """
    Create a .tar.gz archive with explicit tarfile.TarInfo attributes.
    entries: list of (name, content_or_linktarget, info_overrides)
    """
    with tarfile.open(dest, "w:gz") as tar:
        for name, payload, overrides in entries:
            ti = tarfile.TarInfo(name=name)
            ti.mode = overrides.get("mode", 0o644)
            ti.type = overrides.get("type", tarfile.REGTYPE)
            if ti.type in (tarfile.SYMTYPE, tarfile.LNKTYPE):
                ti.linkname = payload if isinstance(payload, str) else payload.decode("utf-8")
                ti.size = 0
                tar.addfile(ti)
            elif ti.type == tarfile.DIRTYPE:
                ti.mode = overrides.get("mode", 0o755)
                ti.size = 0
                tar.addfile(ti)
            else:
                data = payload if isinstance(payload, bytes) else payload.encode("utf-8")
                ti.size = len(data)
                tar.addfile(ti, io.BytesIO(data))


class BackupSecurityTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = Path(tempfile.mkdtemp(prefix="lc_backup_sec_test_"))
        self.home_root = self.tmp / "home"
        self.conf_dir = self.tmp / "etc_lc"
        self.ols_vhosts = self.tmp / "ols_vhosts"

        (self.home_root / "alice" / "backups").mkdir(parents=True)
        (self.home_root / "bob" / "backups").mkdir(parents=True)
        (self.conf_dir / "users").mkdir(parents=True)
        (self.conf_dir / "vhosts").mkdir(parents=True)
        (self.conf_dir / "backups").mkdir(parents=True)
        (self.ols_vhosts / "alice.test").mkdir(parents=True)
        (self.ols_vhosts / "bob.test").mkdir(parents=True)

        (self.conf_dir / "users" / "alice.conf").write_text("USERNAME=alice\n", encoding="utf-8")
        (self.conf_dir / "users" / "bob.conf").write_text("USERNAME=bob\n", encoding="utf-8")
        (self.conf_dir / "vhosts" / "alice.test.conf").write_text(
            "DOMAIN=alice.test\nUSERNAME=alice\n", encoding="utf-8"
        )
        (self.conf_dir / "vhosts" / "bob.test.conf").write_text(
            "DOMAIN=bob.test\nUSERNAME=bob\n", encoding="utf-8"
        )
        (self.ols_vhosts / "alice.test" / "vhconf.conf").write_text(
            "ORIGINAL_ALICE_VHCONF\n", encoding="utf-8"
        )
        (self.ols_vhosts / "bob.test" / "vhconf.conf").write_text(
            "ORIGINAL_BOB_VHCONF\n", encoding="utf-8"
        )

    def tearDown(self) -> None:
        shutil.rmtree(self.tmp, ignore_errors=True)

    def run_helper(self, archive: Path, target_user: str) -> tuple[int, dict]:
        env = os.environ.copy()
        env["LC_TEST_MODE"] = "1"
        env["LC_HOME_ROOT"] = str(self.home_root)
        env["LC_CONF_DIR"] = str(self.conf_dir)
        res = subprocess.run(
            [sys.executable, str(BACKUP_HELPER), "restore", str(archive), target_user],
            env=env,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
            check=False,
        )
        payload = json.loads(res.stdout.strip()) if res.stdout.strip() else {}
        return res.returncode, payload

    def test_meta_json_traversal_and_mismatch_fail_fast(self) -> None:
        # 1. Traversal username in meta.json
        arch1 = self.home_root / "alice" / "backups" / "trav.tar.gz"
        make_tar_gz(arch1, [
            ("meta.json", json.dumps({"username": "../tmp/pwn"}), {}),
            ("data/sentinel.txt", "should-not-exist", {}),
        ])
        rc, out = self.run_helper(arch1, "alice")
        self.assertNotEqual(rc, 0)
        self.assertEqual(out.get("status"), "error")
        self.assertFalse((self.home_root / "alice" / "sentinel.txt").exists())

        # 2. Mismatched valid username in meta.json
        arch2 = self.home_root / "alice" / "backups" / "mismatch.tar.gz"
        make_tar_gz(arch2, [
            ("meta.json", json.dumps({"username": "bob"}), {}),
            ("data/sentinel.txt", "should-not-exist", {}),
        ])
        rc, out = self.run_helper(arch2, "alice")
        self.assertNotEqual(rc, 0)
        self.assertEqual(out.get("status"), "error")
        self.assertFalse((self.home_root / "alice" / "sentinel.txt").exists())
        self.assertFalse((self.home_root / "bob" / "sentinel.txt").exists())

        # 3. Missing meta.json fails fast
        arch3 = self.home_root / "alice" / "backups" / "nometa.tar.gz"
        make_tar_gz(arch3, [
            ("data/sentinel.txt", "should-not-exist", {}),
        ])
        rc, out = self.run_helper(arch3, "alice")
        self.assertNotEqual(rc, 0)
        self.assertEqual(out.get("status"), "error")
        self.assertFalse((self.home_root / "alice" / "sentinel.txt").exists())

    def test_malicious_sql_and_cross_tenant_db_rejected(self) -> None:
        bad_dbs = [
            "databases/alice_`id`.sql",
            "databases/$(whoami).sql",
            "databases/litecontrol.sql",
            "databases/mysql.sql",
            "databases/bob_app.sql",
            "databases/alice.sql",  # missing underscore prefix
        ]
        for db_entry in bad_dbs:
            arch = self.home_root / "alice" / "backups" / "bad_db.tar.gz"
            make_tar_gz(arch, [
                ("meta.json", json.dumps({"username": "alice"}), {}),
                ("data/sentinel.txt", "nope", {}),
                (db_entry, "SELECT 1;", {}),
            ])
            rc, out = self.run_helper(arch, "alice")
            self.assertNotEqual(rc, 0, f"Expected rejection for {db_entry}")
            self.assertEqual(out.get("status"), "error")
            self.assertFalse((self.home_root / "alice" / "sentinel.txt").exists())

    def test_unowned_or_malicious_vhost_rejected_and_owned_vhost_not_overwritten(self) -> None:
        # Unowned domain (belongs to bob)
        arch_unowned = self.home_root / "alice" / "backups" / "vh_bob.tar.gz"
        make_tar_gz(arch_unowned, [
            ("meta.json", json.dumps({"username": "alice"}), {}),
            ("vhosts/bob.test/vhconf.conf", "extUser root\n", {}),
        ])
        rc, out = self.run_helper(arch_unowned, "alice")
        self.assertNotEqual(rc, 0)
        self.assertEqual(out.get("status"), "error")
        self.assertEqual(
            (self.ols_vhosts / "bob.test" / "vhconf.conf").read_text(encoding="utf-8"),
            "ORIGINAL_BOB_VHCONF\n",
        )

        # Malicious domain name
        arch_bad_dom = self.home_root / "alice" / "backups" / "vh_bad.tar.gz"
        make_tar_gz(arch_bad_dom, [
            ("meta.json", json.dumps({"username": "alice"}), {}),
            ("vhosts/bad;domain/vhconf.conf", "extUser root\n", {}),
        ])
        rc, out = self.run_helper(arch_bad_dom, "alice")
        self.assertNotEqual(rc, 0)
        self.assertEqual(out.get("status"), "error")

        # Owned domain succeeds but does NOT overwrite vhconf.conf
        arch_owned = self.home_root / "alice" / "backups" / "vh_alice.tar.gz"
        make_tar_gz(arch_owned, [
            ("meta.json", json.dumps({"username": "alice"}), {}),
            ("vhosts/alice.test/vhconf.conf", "extUser root\n", {}),
            ("data/ok.txt", "hello", {}),
        ])
        rc, out = self.run_helper(arch_owned, "alice")
        self.assertEqual(rc, 0, out)
        self.assertEqual(out.get("status"), "success")
        self.assertIn("alice.test", out["data"]["vhosts_skipped"])
        self.assertEqual(
            (self.ols_vhosts / "alice.test" / "vhconf.conf").read_text(encoding="utf-8"),
            "ORIGINAL_ALICE_VHCONF\n",
        )

    def test_tar_slip_absolute_symlink_hardlink_rejected(self) -> None:
        cases = [
            ("data/../escaped.txt", "x", {}),
            ("/etc/passwd", "x", {}),
            ("data/link", "/etc/passwd", {"type": tarfile.SYMTYPE}),
            ("data/hlink", "data/ok.txt", {"type": tarfile.LNKTYPE}),
        ]
        for name, payload, overrides in cases:
            arch = self.home_root / "alice" / "backups" / "evil.tar.gz"
            make_tar_gz(arch, [
                ("meta.json", json.dumps({"username": "alice"}), {}),
                (name, payload, overrides),
            ])
            rc, out = self.run_helper(arch, "alice")
            self.assertNotEqual(rc, 0, f"Expected rejection for {name}")
            self.assertEqual(out.get("status"), "error")

    def test_valid_restore_strips_setuid_and_restores_files(self) -> None:
        arch = self.home_root / "alice" / "backups" / "good.tar.gz"
        make_tar_gz(arch, [
            ("meta.json", json.dumps({"username": "alice"}), {}),
            ("data/public_html", "", {"type": tarfile.DIRTYPE, "mode": 0o2755}),
            ("data/public_html/index.php", "<?php echo 'ok';", {"mode": 0o4755}),
            ("databases/alice_wp.sql", "CREATE TABLE t (id INT);", {}),
        ])
        rc, out = self.run_helper(arch, "alice")
        self.assertEqual(rc, 0, out)
        self.assertEqual(out.get("status"), "success")

        restored_file = self.home_root / "alice" / "public_html" / "index.php"
        self.assertTrue(restored_file.is_file())
        self.assertEqual(restored_file.read_text(encoding="utf-8"), "<?php echo 'ok';")
        if os.name != "nt":
            mode = stat.S_IMODE(restored_file.stat().st_mode)
            self.assertEqual(mode & 0o7000, 0, "setuid/setgid/sticky bits must be stripped")

    def test_backup_sh_has_no_mysql_password_in_argv(self) -> None:
        content = BACKUP_SH.read_text(encoding="utf-8")
        # Ensure no -p"${root_pass}" or -p$root_pass or --password= in backup.sh
        self.assertIsNone(
            re.search(r"(?:mysql|mysqldump)[^\n]*\s-p[\"']?\$", content),
            "backup.sh must not pass MySQL password via -p in argv",
        )
        self.assertIn("--defaults-extra-file=", content)

    def test_restore_databases_escapes_grant_wildcards(self) -> None:
        import importlib.util
        from unittest import mock

        spec = importlib.util.spec_from_file_location("backup_helper", str(BACKUP_HELPER))
        assert spec and spec.loader
        mod = importlib.util.module_from_spec(spec)
        spec.loader.exec_module(mod)

        secrets_dir = self.conf_dir / "secrets"
        secrets_dir.mkdir(parents=True, exist_ok=True)
        (secrets_dir / "mysql_root_password").write_text("rootpass123\n", encoding="utf-8")

        arch = self.home_root / "alice" / "backups" / "wildcard.tar.gz"
        make_tar_gz(arch, [
            ("databases/client__wp.sql", "SELECT 1;\n", {}),
        ])

        captured_setup_sql: list[str] = []

        def fake_run(cmd, *args, **kwargs):
            if cmd and cmd[0] == "mysql" and "--help" in cmd:
                return mock.Mock(returncode=0, stdout="--sandbox\n", stderr="")
            if cmd and cmd[0] == "mysql" and kwargs.get("input") is not None:
                captured_setup_sql.append(kwargs["input"].decode("utf-8"))
                return mock.Mock(returncode=0, stdout=b"", stderr=b"")
            return mock.Mock(returncode=0, stdout=b"", stderr=b"")

        with tarfile.open(arch, "r:gz") as tar:
            members = [(m, "client__wp") for m in tar.getmembers()]
            with mock.patch.object(mod.subprocess, "run", side_effect=fake_run):
                restored = mod.restore_databases(
                    tar=tar,
                    db_entries=members,
                    conf_dir=str(self.conf_dir),
                    uid=os.getuid() if hasattr(os, "getuid") else 0,
                    gid=os.getgid() if hasattr(os, "getgid") else 0,
                    is_test_mode=False,
                )

        self.assertEqual(restored, ["client__wp"])
        self.assertTrue(captured_setup_sql, "Expected setup_sql to be sent to mysql")
        setup_sql = captured_setup_sql[0]
        self.assertIn("CREATE DATABASE IF NOT EXISTS `client__wp`;", setup_sql)
        self.assertIn("ON `client\\_\\_wp`.*", setup_sql)
        self.assertNotIn("ON `client__wp`.*", setup_sql)


if __name__ == "__main__":
    unittest.main()
