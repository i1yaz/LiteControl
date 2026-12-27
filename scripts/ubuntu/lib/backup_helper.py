#!/usr/bin/env python3
"""
LiteControl Hardened Backup Restore Helper.

Performs backup archive validation and restoration using:
- Root-verified tenant identity and dir_fd-anchored O_NOFOLLOW traversal
- Fail-fast tar member inspection (rejecting traversal, symlinks, hardlinks,
  special files, and stripping setuid/setgid/sticky bits)
- Privilege-dropped streaming extraction into the verified tenant home
- Least-privilege ephemeral MySQL user + dropped OS privileges for SQL import
- Strict domain/ownership validation for vhosts without overwriting raw vhconf.conf
"""

import errno
import json
import os
import pwd
import re
import secrets
import shutil
import stat
import subprocess
import sys
import tarfile
import tempfile

RESERVED_USERS = frozenset({
    "root", "admin", "litecontrol", "www-data", "nobody", "nogroup",
    "vmail", "mysql", "mariadb", "redis", "pdns", "postfix", "dovecot",
    "lsadm", "ubuntu", "debian", "daemon", "bin", "sys", "sync", "sshd",
})

PROTECTED_DBS = frozenset({
    "mysql", "information_schema", "performance_schema", "sys",
    "litecontrol", "pdns", "roundcube",
})

USERNAME_RE = re.compile(r"^[a-z][a-z0-9_]{2,15}$")
DB_NAME_RE = re.compile(r"^[a-zA-Z0-9_]{1,64}$")
DOMAIN_RE = re.compile(
    r"^[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]*[a-zA-Z0-9])?)+$"
)


class BackupError(Exception):
    """Structured error surfaced as JSON to backup.sh."""


def fail(message: str) -> None:
    print(json.dumps({"status": "error", "message": message}))
    sys.exit(1)


def succeed(message: str, data=None) -> None:
    print(json.dumps({"status": "success", "message": message, "data": data}))
    sys.exit(0)


def get_runtime_config() -> tuple[str, str, bool]:
    """
    Return (home_root, conf_dir, is_test_mode).
    When running as root (euid == 0), strictly ignore LC_TEST_MODE and any
    environment overrides for LC_HOME_ROOT / LC_CONF_DIR.
    """
    if os.geteuid() == 0:
        return "/home", "/etc/litecontrol", False

    is_test_mode = os.environ.get("LC_TEST_MODE") == "1"
    if not is_test_mode:
        return "/home", "/etc/litecontrol", False

    home_root = os.environ.get("LC_HOME_ROOT", "/home")
    conf_dir = os.environ.get("LC_CONF_DIR", "/etc/litecontrol")
    return home_root, conf_dir, True


def open_dir_nofollow(path_or_name: str, dir_fd: int | None = None) -> int:
    flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
    try:
        if dir_fd is None:
            return os.open(path_or_name, flags)
        return os.open(path_or_name, flags, dir_fd=dir_fd)
    except OSError as exc:
        if exc.errno == errno.ELOOP:
            raise BackupError("Symlink traversal is not allowed.") from exc
        if exc.errno == errno.ENOTDIR:
            raise BackupError("Path component is not a directory.") from exc
        if exc.errno == errno.ENOENT:
            raise BackupError(f"Directory not found: {path_or_name}") from exc
        raise BackupError(f"Failed to open directory '{path_or_name}': {exc.strerror}") from exc


def verify_tenant(
    username: str, home_root: str, conf_dir: str, is_test_mode: bool
) -> tuple[int, int, int]:
    """
    Validate target_username, verify root-owned conf file and passwd entry,
    and return (base_fd, uid, gid).
    """
    if not username or "\x00" in username:
        raise BackupError("Invalid target username.")
    if not USERNAME_RE.fullmatch(username) or username in RESERVED_USERS:
        raise BackupError(f"Invalid or reserved target username '{username}'.")

    expected_meta_uid = 0 if not is_test_mode else os.geteuid()
    conf_fd = open_dir_nofollow(conf_dir)
    try:
        users_fd = open_dir_nofollow("users", dir_fd=conf_fd)
        try:
            try:
                meta_st = os.lstat(f"{username}.conf", dir_fd=users_fd)
            except FileNotFoundError as exc:
                raise BackupError(f"Managed user '{username}' is not registered.") from exc
            if not stat.S_ISREG(meta_st.st_mode):
                raise BackupError("User metadata entry must be a regular file.")
            if meta_st.st_uid != expected_meta_uid:
                raise BackupError("User metadata file has invalid ownership.")
        finally:
            os.close(users_fd)
    finally:
        os.close(conf_fd)

    if not is_test_mode:
        try:
            pw = pwd.getpwnam(username)
        except KeyError as exc:
            raise BackupError(f"System user '{username}' does not exist.") from exc
        if pw.pw_uid < 1000 or pw.pw_gid < 1000 or pw.pw_name == "litecontrol":
            raise BackupError(f"System user '{username}' is not a valid tenant account.")
        if pw.pw_dir != f"/home/{username}":
            raise BackupError(f"System user '{username}' has unexpected home directory.")
        uid, gid = pw.pw_uid, pw.pw_gid
    else:
        uid, gid = os.geteuid(), os.getegid()

    normalized_home = os.path.realpath(home_root)
    home_fd = open_dir_nofollow(normalized_home)
    try:
        base_fd = open_dir_nofollow(username, dir_fd=home_fd)
    finally:
        os.close(home_fd)

    try:
        base_st = os.fstat(base_fd)
        if base_st.st_mode & stat.S_IWOTH:
            raise BackupError("Tenant home directory must not be world-writable.")
        if base_st.st_uid != uid:
            raise BackupError("Tenant home directory ownership mismatch.")
    except Exception:
        os.close(base_fd)
        raise

    return base_fd, uid, gid


def open_confined_archive(
    archive_path: str, username: str, home_root: str, conf_dir: str
) -> tuple[int, str]:
    """
    Confine archive_path to <home_root>/<username>/backups/<file> or
    <conf_dir>/backups/<file>, traversing every component with O_NOFOLLOW.
    Returns (file_fd, basename).
    """
    if not archive_path or "\x00" in archive_path or "\\" in archive_path:
        raise BackupError("Invalid backup archive path.")
    if not archive_path.startswith("/"):
        raise BackupError("Backup archive path must be absolute.")

    raw_parts = [p for p in archive_path.split("/") if p != ""]
    if any(p in (".", "..") for p in raw_parts):
        raise BackupError("Backup archive path must not contain traversal segments.")

    normalized = os.path.normpath(archive_path)
    parent_dir = os.path.dirname(normalized)
    filename = os.path.basename(normalized)

    if not filename or "/" in filename or filename in (".", ".."):
        raise BackupError("Invalid backup archive filename.")

    norm_home = os.path.realpath(home_root)
    norm_conf = os.path.realpath(conf_dir)
    user_backups_dir = os.path.normpath(os.path.join(norm_home, username, "backups"))
    root_backups_dir = os.path.normpath(os.path.join(norm_conf, "backups"))

    if parent_dir == user_backups_dir:
        home_fd = open_dir_nofollow(norm_home)
        try:
            user_fd = open_dir_nofollow(username, dir_fd=home_fd)
            try:
                backups_fd = open_dir_nofollow("backups", dir_fd=user_fd)
            finally:
                os.close(user_fd)
        finally:
            os.close(home_fd)
    elif parent_dir == root_backups_dir:
        conf_fd = open_dir_nofollow(norm_conf)
        try:
            backups_fd = open_dir_nofollow("backups", dir_fd=conf_fd)
        finally:
            os.close(conf_fd)
    else:
        raise BackupError("Backup archive is outside allowed managed backup directories.")

    try:
        try:
            archive_fd = os.open(filename, os.O_RDONLY | os.O_NOFOLLOW, dir_fd=backups_fd)
        except OSError as exc:
            if exc.errno == errno.ELOOP:
                raise BackupError("Backup archive must not be a symlink.") from exc
            if exc.errno == errno.ENOENT:
                raise BackupError(f"Backup archive '{filename}' does not exist.") from exc
            raise BackupError(f"Failed to open backup archive: {exc.strerror}") from exc
    finally:
        os.close(backups_fd)

    try:
        st = os.fstat(archive_fd)
        if not stat.S_ISREG(st.st_mode):
            raise BackupError("Backup archive must be a regular file.")
    except Exception:
        os.close(archive_fd)
        raise

    return archive_fd, filename


def parse_member_parts(name: str) -> list[str]:
    if "\x00" in name:
        raise BackupError("Archive member contains null byte.")
    if "\\" in name:
        raise BackupError(f"Archive member '{name}' contains backslash.")
    if name.startswith("/"):
        raise BackupError(f"Archive member '{name}' has an absolute path.")

    # Strip leading "./" segments commonly produced by `tar -C dir .`
    cleaned = name
    while cleaned.startswith("./"):
        cleaned = cleaned[2:]
    if cleaned in ("", "."):
        return []

    parts = [p for p in cleaned.split("/") if p != ""]
    for part in parts:
        if part in (".", ".."):
            raise BackupError(f"Archive member '{name}' contains path traversal.")
        if "\x00" in part:
            raise BackupError("Archive member contains null byte.")
    return parts


def verify_vhost_ownership(
    domain: str, username: str, conf_dir: str, is_test_mode: bool
) -> None:
    if not DOMAIN_RE.fullmatch(domain):
        raise BackupError(f"Invalid vhost domain '{domain}' in backup archive.")

    expected_meta_uid = 0 if not is_test_mode else os.geteuid()
    conf_fd = open_dir_nofollow(conf_dir)
    try:
        vhosts_fd = open_dir_nofollow("vhosts", dir_fd=conf_fd)
        try:
            try:
                vh_fd = os.open(f"{domain}.conf", os.O_RDONLY | os.O_NOFOLLOW, dir_fd=vhosts_fd)
            except OSError as exc:
                if exc.errno == errno.ENOENT:
                    raise BackupError(f"Vhost '{domain}' is not registered.") from exc
                raise BackupError(f"Cannot verify vhost '{domain}' ownership.") from exc
            try:
                st = os.fstat(vh_fd)
                if not stat.S_ISREG(st.st_mode) or st.st_uid != expected_meta_uid:
                    raise BackupError(f"Vhost metadata for '{domain}' has invalid ownership.")
                with os.fdopen(vh_fd, "r", encoding="utf-8", errors="strict") as fh:
                    owner = None
                    for line in fh:
                        line = line.strip()
                        if line.startswith("USERNAME="):
                            owner = line.split("=", 1)[1].strip()
                            break
                    if owner != username:
                        raise BackupError(
                            f"Vhost '{domain}' does not belong to user '{username}'."
                        )
            except Exception:
                try:
                    os.close(vh_fd)
                except OSError:
                    pass
                raise
        finally:
            os.close(vhosts_fd)
    finally:
        os.close(conf_fd)


def validate_archive(
    tar: tarfile.TarFile, username: str, conf_dir: str, is_test_mode: bool
) -> tuple[list[tuple[tarfile.TarInfo, list[str]]], list[tuple[tarfile.TarInfo, str]], list[str]]:
    """
    Inspect every tar member before touching disk.
    Returns (data_entries, db_entries, skipped_vhosts).
    """
    meta_member: tarfile.TarInfo | None = None
    data_entries: list[tuple[tarfile.TarInfo, list[str]]] = []
    db_entries: list[tuple[tarfile.TarInfo, str]] = []
    vhost_domains: set[str] = set()

    for member in tar.getmembers():
        if member.issym() or member.islnk():
            raise BackupError(f"Links are not allowed in backup archive: '{member.name}'.")
        if member.isfifo() or member.ischr() or member.isblk() or member.isdev():
            raise BackupError(f"Special device/FIFO files are not allowed in backup archive: '{member.name}'.")
        if not (member.isreg() or member.isdir()):
            raise BackupError(f"Unsupported archive entry type for '{member.name}'.")

        parts = parse_member_parts(member.name)
        if not parts:
            continue

        top = parts[0]
        if top == "meta.json" and len(parts) == 1:
            if not member.isreg():
                raise BackupError("meta.json must be a regular file.")
            meta_member = member
        elif top == "data":
            rel = parts[1:]
            if rel:
                data_entries.append((member, rel))
        elif top == "databases":
            if len(parts) == 1 and member.isdir():
                continue
            if len(parts) != 2 or not member.isreg():
                raise BackupError(f"Invalid entry under databases/: '{member.name}'.")
            fname = parts[1]
            if not fname.endswith(".sql"):
                raise BackupError(f"Unexpected file in databases/: '{fname}'.")
            db_name = fname[:-4]
            if not DB_NAME_RE.fullmatch(db_name):
                raise BackupError(f"Invalid database name '{db_name}' in backup archive.")
            if db_name.lower() in PROTECTED_DBS:
                raise BackupError(f"Protected database '{db_name}' cannot be restored.")
            if not db_name.startswith(f"{username}_"):
                raise BackupError(
                    f"Database '{db_name}' does not match tenant prefix '{username}_'."
                )
            db_entries.append((member, db_name))
        elif top == "vhosts":
            if len(parts) == 1 and member.isdir():
                continue
            dom = parts[1]
            verify_vhost_ownership(dom, username, conf_dir, is_test_mode)
            vhost_domains.add(dom)
        else:
            raise BackupError(f"Unexpected top-level entry '{top}' in backup archive.")

    if meta_member is None:
        raise BackupError("Backup archive is missing required meta.json.")

    meta_fh = tar.extractfile(meta_member)
    if meta_fh is None:
        raise BackupError("Unable to read meta.json from backup archive.")
    try:
        meta = json.loads(meta_fh.read(65536).decode("utf-8"))
    except Exception as exc:
        raise BackupError("Backup meta.json is not valid JSON.") from exc

    if not isinstance(meta, dict) or meta.get("username") != username:
        raise BackupError(
            f"Backup metadata username does not match target user '{username}'."
        )

    return data_entries, db_entries, sorted(vhost_domains)


def _ensure_dir_chain(base_fd: int, parts: list[str], mode: int) -> int:
    cur_fd = os.dup(base_fd)
    try:
        for part in parts:
            try:
                next_fd = open_dir_nofollow(part, dir_fd=cur_fd)
            except BackupError:
                try:
                    os.mkdir(part, mode, dir_fd=cur_fd)
                except FileExistsError:
                    pass
                next_fd = open_dir_nofollow(part, dir_fd=cur_fd)
            os.close(cur_fd)
            cur_fd = next_fd
        return cur_fd
    except Exception:
        os.close(cur_fd)
        raise


def restore_data_entries(
    tar: tarfile.TarFile,
    data_entries: list[tuple[tarfile.TarInfo, list[str]]],
    base_fd: int,
    uid: int,
    gid: int,
    is_test_mode: bool,
) -> None:
    """
    Restore validated data/ entries into base_fd.
    When running as root, forks a child and drops privileges to (uid, gid)
    before touching any path inside base_fd.
    """
    if not data_entries:
        return

    def _do_extract() -> None:
        if os.geteuid() == 0 and not is_test_mode:
            os.setgroups([])
            os.setgid(gid)
            os.setuid(uid)

        for member, rel_parts in data_entries:
            safe_mode = member.mode & 0o0777
            if member.isdir():
                dir_mode = safe_mode if safe_mode else 0o755
                dir_fd = _ensure_dir_chain(base_fd, rel_parts, dir_mode)
                try:
                    os.fchmod(dir_fd, dir_mode)
                finally:
                    os.close(dir_fd)
            elif member.isreg():
                file_mode = safe_mode if safe_mode else 0o644
                parent_fd = _ensure_dir_chain(base_fd, rel_parts[:-1], 0o755)
                filename = rel_parts[-1]
                try:
                    try:
                        os.unlink(filename, dir_fd=parent_fd)
                    except FileNotFoundError:
                        pass
                    except IsADirectoryError as exc:
                        raise BackupError(
                            f"Cannot overwrite directory '{'/'.join(rel_parts)}' with file."
                        ) from exc

                    out_fd = os.open(
                        filename,
                        os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW,
                        file_mode,
                        dir_fd=parent_fd,
                    )
                    try:
                        src = tar.extractfile(member)
                        if src is None:
                            raise BackupError(f"Failed to read '{member.name}' from archive.")
                        with os.fdopen(out_fd, "wb") as dst:
                            out_fd = -1
                            shutil.copyfileobj(src, dst, length=65536)
                        os.chmod(filename, file_mode, dir_fd=parent_fd, follow_symlinks=False)
                    finally:
                        if out_fd >= 0:
                            os.close(out_fd)
                finally:
                    os.close(parent_fd)

    if os.geteuid() == 0 and not is_test_mode:
        r_fd, w_fd = os.pipe()
        pid = os.fork()
        if pid == 0:
            os.close(r_fd)
            try:
                _do_extract()
            except Exception as exc:
                os.write(w_fd, str(exc).encode("utf-8", errors="replace"))
                os.close(w_fd)
                os._exit(1)
            os.close(w_fd)
            os._exit(0)
        else:
            os.close(w_fd)
            err_bytes = b""
            with os.fdopen(r_fd, "rb") as rf:
                err_bytes = rf.read()
            _, status = os.waitpid(pid, 0)
            if not os.WIFEXITED(status) or os.WEXITSTATUS(status) != 0:
                msg = err_bytes.decode("utf-8", errors="replace").strip()
                raise BackupError(msg or "Failed to restore tenant files.")
    else:
        _do_extract()


def _quote_mysql_ini(value: str) -> str:
    escaped = value.replace("\\", "\\\\").replace('"', '\\"')
    return f'"{escaped}"'


def _write_my_cnf(tmp_dir: str, name: str, user: str, password: str) -> str:
    path = os.path.join(tmp_dir, name)
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
    try:
        content = (
            "[client]\n"
            f"user={_quote_mysql_ini(user)}\n"
            f"password={_quote_mysql_ini(password)}\n"
        )
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            fd = -1
            fh.write(content)
    finally:
        if fd >= 0:
            os.close(fd)
    return path


def _mysql_supports_sandbox() -> bool:
    try:
        res = subprocess.run(
            ["mysql", "--help"],
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
            check=False,
        )
        return "--sandbox" in (res.stdout + res.stderr)
    except OSError:
        return False


def restore_databases(
    tar: tarfile.TarFile,
    db_entries: list[tuple[tarfile.TarInfo, str]],
    conf_dir: str,
    uid: int,
    gid: int,
    is_test_mode: bool,
) -> list[str]:
    if not db_entries or is_test_mode:
        return [db_name for _, db_name in db_entries]

    secret_path = os.path.join(conf_dir, "secrets", "mysql_root_password")
    if not os.path.isfile(secret_path):
        raise BackupError("MySQL root credentials are not configured.")
    with open(secret_path, "r", encoding="utf-8") as fh:
        root_pass = fh.read().strip()

    tmp_dir = tempfile.mkdtemp(prefix="lc_db_restore_")
    os.chmod(tmp_dir, 0o700)
    restored: list[str] = []
    use_sandbox = _mysql_supports_sandbox()

    try:
        root_cnf = _write_my_cnf(tmp_dir, "root.cnf", "root", root_pass)

        for member, db_name in db_entries:
            eph_user = f"lc_rst_{secrets.token_hex(6)}"
            eph_pass = secrets.token_urlsafe(24)

            # 1. Create DB and ephemeral least-privilege user as MySQL root
            escaped_db = (
                db_name.replace("\\", "\\\\")
                .replace("_", "\\_")
                .replace("%", "\\%")
            )
            setup_sql = (
                f"CREATE DATABASE IF NOT EXISTS `{db_name}`;\n"
                f"CREATE USER '{eph_user}'@'localhost' IDENTIFIED BY '{eph_pass}';\n"
                f"GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, INDEX, ALTER, "
                f"CREATE TEMPORARY TABLES, LOCK TABLES, EXECUTE, CREATE VIEW, SHOW VIEW, "
                f"CREATE ROUTINE, ALTER ROUTINE, EVENT, TRIGGER ON `{escaped_db}`.* "
                f"TO '{eph_user}'@'localhost';\n"
                "FLUSH PRIVILEGES;\n"
            )
            try:
                setup_res = subprocess.run(
                    ["mysql", f"--defaults-extra-file={root_cnf}"],
                    input=setup_sql.encode("utf-8"),
                    stdout=subprocess.PIPE,
                    stderr=subprocess.PIPE,
                    check=False,
                )
                if setup_res.returncode != 0:
                    raise BackupError(
                        f"Failed to prepare database '{db_name}' for restore."
                    )

                # 2. Import SQL using ephemeral user + dropped OS privileges
                user_tmp = tempfile.mkdtemp(prefix="lc_db_imp_")
                try:
                    os.chmod(user_tmp, 0o700)
                    eph_cnf = _write_my_cnf(user_tmp, "eph.cnf", eph_user, eph_pass)
                    sql_path = os.path.join(user_tmp, f"{db_name}.sql")
                    sql_fd = os.open(sql_path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
                    try:
                        src = tar.extractfile(member)
                        if src is None:
                            raise BackupError(f"Failed to read SQL dump for '{db_name}'.")
                        with os.fdopen(sql_fd, "wb") as dst:
                            sql_fd = -1
                            shutil.copyfileobj(src, dst, length=65536)
                    finally:
                        if sql_fd >= 0:
                            os.close(sql_fd)

                    if os.geteuid() == 0:
                        os.chown(user_tmp, uid, gid)
                        os.chown(eph_cnf, uid, gid)
                        os.chown(sql_path, uid, gid)

                    cmd = ["mysql", f"--defaults-extra-file={eph_cnf}"]
                    if use_sandbox:
                        cmd.append("--sandbox")
                    cmd.append(db_name)

                    def _drop_privs() -> None:
                        if os.geteuid() == 0:
                            os.setgroups([])
                            os.setgid(gid)
                            os.setuid(uid)

                    with open(sql_path, "rb") as sql_in:
                        imp_res = subprocess.run(
                            cmd,
                            stdin=sql_in,
                            stdout=subprocess.PIPE,
                            stderr=subprocess.PIPE,
                            preexec_fn=_drop_privs if os.geteuid() == 0 else None,
                            check=False,
                        )
                    if imp_res.returncode != 0:
                        raise BackupError(f"Failed to import SQL dump into '{db_name}'.")
                    restored.append(db_name)
                finally:
                    shutil.rmtree(user_tmp, ignore_errors=True)
            finally:
                # 3. Unconditionally drop ephemeral user
                drop_sql = f"DROP USER IF EXISTS '{eph_user}'@'localhost';\nFLUSH PRIVILEGES;\n"
                subprocess.run(
                    ["mysql", f"--defaults-extra-file={root_cnf}"],
                    input=drop_sql.encode("utf-8"),
                    stdout=subprocess.PIPE,
                    stderr=subprocess.PIPE,
                    check=False,
                )
    finally:
        shutil.rmtree(tmp_dir, ignore_errors=True)

    return restored


def cmd_restore(archive_path: str, target_username: str) -> None:
    home_root, conf_dir, is_test_mode = get_runtime_config()
    base_fd, uid, gid = verify_tenant(target_username, home_root, conf_dir, is_test_mode)
    try:
        archive_fd, filename = open_confined_archive(
            archive_path, target_username, home_root, conf_dir
        )
        try:
            with os.fdopen(archive_fd, "rb") as raw_fh:
                archive_fd = -1
                try:
                    with tarfile.open(fileobj=raw_fh, mode="r:gz") as tar:
                        data_entries, db_entries, skipped_vhosts = validate_archive(
                            tar, target_username, conf_dir, is_test_mode
                        )
                        restore_data_entries(
                            tar, data_entries, base_fd, uid, gid, is_test_mode
                        )
                        restored_dbs = restore_databases(
                            tar, db_entries, conf_dir, uid, gid, is_test_mode
                        )
                except tarfile.TarError as exc:
                    raise BackupError(
                        f"Failed to read backup archive '{filename}'. File may be corrupt."
                    ) from exc
        finally:
            if archive_fd >= 0:
                os.close(archive_fd)
    finally:
        os.close(base_fd)

    data = {
        "restored": True,
        "username": target_username,
        "file": filename,
        "databases_restored": restored_dbs,
        "vhosts_skipped": skipped_vhosts,
        "vhosts_note": (
            "Raw vhconf.conf files are not overwritten from backup archives for security."
            if skipped_vhosts
            else None
        ),
    }
    succeed(f"Backup restored successfully for user '{target_username}'.", data)


def main() -> None:
    if len(sys.argv) < 2:
        fail("Usage: backup_helper.py restore <archive_path> <target_username>")

    action = sys.argv[1]
    try:
        if action == "restore":
            if len(sys.argv) != 4:
                fail("Usage: backup_helper.py restore <archive_path> <target_username>")
            cmd_restore(sys.argv[2], sys.argv[3])
        else:
            fail(f"Unknown backup helper action '{action}'.")
    except BackupError as exc:
        fail(str(exc))
    except Exception as exc:
        fail(f"Unexpected backup restore error: {exc}")


if __name__ == "__main__":
    main()
