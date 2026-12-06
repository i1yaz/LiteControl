#!/usr/bin/env python3
"""
LiteControl Confined File Manager Helper.

Performs all file manager operations using descriptor-anchored (dir_fd) syscalls
with O_NOFOLLOW, root-verified tenant boundary checks, and privilege dropping.
"""

import base64
import errno
import json
import os
import pwd
import re
import stat
import sys
from datetime import datetime, timezone

RESERVED_USERS = frozenset({
    "root", "admin", "litecontrol", "www-data", "nobody", "nogroup",
    "vmail", "mysql", "mariadb", "redis", "pdns", "postfix", "dovecot",
    "lsadm", "ubuntu", "debian", "daemon", "bin", "sys", "sync", "sshd",
})

USERNAME_RE = re.compile(r"^[a-z][a-z0-9_]{2,15}$")
OCTAL_MODE_RE = re.compile(r"^[0-7]{3,4}$")


class FileManagerError(Exception):
    """Structured error surfaced as JSON to filemanager.sh."""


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
    euid = os.geteuid()
    if euid == 0:
        return "/home", "/etc/litecontrol", False

    is_test_mode = os.environ.get("LC_TEST_MODE") == "1"
    if not is_test_mode:
        return "/home", "/etc/litecontrol", False

    home_root = os.environ.get("LC_HOME_ROOT", "/home")
    conf_dir = os.environ.get("LC_CONF_DIR", "/etc/litecontrol")
    return home_root, conf_dir, True


def parse_rel_path(rel_path: str, allow_empty: bool = False) -> list[str]:
    if "\x00" in rel_path:
        raise FileManagerError("Path contains null bytes.")
    if "\\" in rel_path:
        raise FileManagerError("Backslashes are not allowed in relative path.")
    if rel_path.startswith("/"):
        raise FileManagerError("Relative path must not be absolute.")

    if rel_path in ("", "."):
        if allow_empty:
            return []
        raise FileManagerError("Relative target path is required.")

    parts = [p for p in rel_path.split("/") if p != ""]
    if not parts:
        if allow_empty:
            return []
        raise FileManagerError("Relative target path is required.")

    for part in parts:
        if part in (".", ".."):
            raise FileManagerError("Path traversal segments are not allowed.")
        if "\x00" in part:
            raise FileManagerError("Path contains null bytes.")

    return parts


def open_dir_nofollow(path_or_name: str, dir_fd: int | None = None) -> int:
    flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
    try:
        if dir_fd is None:
            return os.open(path_or_name, flags)
        return os.open(path_or_name, flags, dir_fd=dir_fd)
    except OSError as exc:
        if exc.errno == errno.ELOOP:
            raise FileManagerError("Symlink traversal is not allowed.") from exc
        if exc.errno == errno.ENOTDIR:
            raise FileManagerError("Path component is not a directory.") from exc
        if exc.errno == errno.ENOENT:
            raise FileManagerError("Directory not found.") from exc
        raise FileManagerError(f"Failed to open directory: {exc.strerror}") from exc


def verify_and_open_base(base_dir: str, home_root: str, conf_dir: str, is_test_mode: bool) -> tuple[int, str, os.stat_result]:
    if not base_dir or "\x00" in base_dir:
        raise FileManagerError("Invalid base directory.")
    if not base_dir.startswith("/"):
        raise FileManagerError("Base directory must be an absolute path.")

    normalized_base = os.path.normpath(base_dir)
    normalized_home = os.path.realpath(home_root)
    parent_dir = os.path.dirname(normalized_base)
    username = os.path.basename(normalized_base)

    if parent_dir != normalized_home:
        raise FileManagerError("Base directory is outside allowed home root.")
    if not USERNAME_RE.fullmatch(username) or username in RESERVED_USERS:
        raise FileManagerError("Invalid or reserved tenant username.")

    # Verify root-owned (or test-user-owned in non-root test mode) user metadata file
    expected_meta_uid = 0 if not is_test_mode else os.geteuid()
    conf_fd = open_dir_nofollow(conf_dir)
    try:
        users_fd = open_dir_nofollow("users", dir_fd=conf_fd)
        try:
            try:
                meta_st = os.lstat(f"{username}.conf", dir_fd=users_fd)
            except FileNotFoundError as exc:
                raise FileManagerError(f"Managed user '{username}' is not registered.") from exc
            if not stat.S_ISREG(meta_st.st_mode):
                raise FileManagerError("User metadata entry must be a regular file.")
            if meta_st.st_uid != expected_meta_uid:
                raise FileManagerError("User metadata file has invalid ownership.")
        finally:
            os.close(users_fd)
    finally:
        os.close(conf_fd)

    # Open home root and tenant base directory without following symlinks
    home_fd = open_dir_nofollow(normalized_home)
    try:
        base_fd = open_dir_nofollow(username, dir_fd=home_fd)
    finally:
        os.close(home_fd)

    try:
        base_st = os.fstat(base_fd)
        if base_st.st_mode & stat.S_IWOTH:
            os.close(base_fd)
            raise FileManagerError("Base directory must not be world-writable.")
    except Exception:
        os.close(base_fd)
        raise

    return base_fd, username, base_st


def open_staged_file(staged_path: str, is_test_mode: bool) -> int:
    if not staged_path or "\x00" in staged_path or not staged_path.startswith("/"):
        raise FileManagerError("Invalid staged upload file path.")

    try:
        fd = os.open(staged_path, os.O_RDONLY | os.O_NOFOLLOW)
    except OSError as exc:
        if exc.errno == errno.ELOOP:
            raise FileManagerError("Staged upload file must not be a symlink.") from exc
        raise FileManagerError(f"Failed to open staged upload file: {exc.strerror}") from exc

    try:
        st = os.fstat(fd)
        if not stat.S_ISREG(st.st_mode):
            raise FileManagerError("Staged upload path must be a regular file.")

        if os.geteuid() == 0:
            try:
                lc_uid = pwd.getpwnam("litecontrol").pw_uid
            except KeyError as exc:
                raise FileManagerError("Panel user 'litecontrol' not found.") from exc
            if st.st_uid == 0 or st.st_uid != lc_uid:
                raise FileManagerError("Staged upload file must be owned by the panel user.")
        elif is_test_mode:
            if st.st_uid != os.geteuid():
                raise FileManagerError("Staged upload file ownership mismatch.")
    except Exception:
        os.close(fd)
        raise

    return fd


def drop_privileges_to_tenant(username: str, expected_home: str, base_st: os.stat_result) -> None:
    if os.geteuid() != 0:
        return

    try:
        pw = pwd.getpwnam(username)
    except KeyError as exc:
        raise FileManagerError(f"System user '{username}' does not exist.") from exc

    lc_uid = None
    try:
        lc_uid = pwd.getpwnam("litecontrol").pw_uid
    except KeyError:
        lc_uid = None

    if pw.pw_uid < 1000 or pw.pw_gid < 1000 or pw.pw_uid == 0 or pw.pw_gid == 0:
        raise FileManagerError("Refusing to drop privileges to a system UID/GID.")
    if lc_uid is not None and pw.pw_uid == lc_uid:
        raise FileManagerError("Refusing to drop privileges to the panel user.")
    if os.path.normpath(pw.pw_dir) != os.path.normpath(expected_home):
        raise FileManagerError("System user home directory does not match base directory.")
    if base_st.st_uid != pw.pw_uid:
        raise FileManagerError("Base directory owner does not match tenant user.")

    os.setgroups([])
    os.setgid(pw.pw_gid)
    os.setuid(pw.pw_uid)

    if os.geteuid() != pw.pw_uid or os.getegid() != pw.pw_gid:
        raise FileManagerError("Privilege drop verification failed.")


def walk_dir(base_fd: int, parts: list[str], create_missing: bool = False) -> int:
    cur_fd = os.dup(base_fd)
    try:
        for part in parts:
            try:
                next_fd = os.open(part, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW, dir_fd=cur_fd)
            except OSError as exc:
                if exc.errno == errno.ENOENT and create_missing:
                    try:
                        os.mkdir(part, 0o755, dir_fd=cur_fd)
                    except FileExistsError:
                        pass
                    next_fd = open_dir_nofollow(part, dir_fd=cur_fd)
                elif exc.errno == errno.ELOOP:
                    raise FileManagerError("Symlink traversal is not allowed.") from exc
                elif exc.errno == errno.ENOTDIR:
                    raise FileManagerError("Path component is not a directory.") from exc
                elif exc.errno == errno.ENOENT:
                    raise FileManagerError("Directory not found.") from exc
                else:
                    raise FileManagerError(f"Failed to traverse directory: {exc.strerror}") from exc
            os.close(cur_fd)
            cur_fd = next_fd
        return cur_fd
    except Exception:
        os.close(cur_fd)
        raise


def handle_list(base_fd: int, base_dir: str, rel_path: str) -> None:
    parts = parse_rel_path(rel_path, allow_empty=True)
    target_fd = walk_dir(base_fd, parts, create_missing=False)
    try:
        names = os.listdir(target_fd)
        entries = []
        rel_prefix = "/".join(parts)
        for name in names:
            try:
                st = os.lstat(name, dir_fd=target_fd)
            except OSError:
                continue
            is_dir = stat.S_ISDIR(st.st_mode)
            is_link = stat.S_ISLNK(st.st_mode)
            entry_type = "dir" if is_dir else ("symlink" if is_link else "file")
            perms = oct(stat.S_IMODE(st.st_mode))[2:].zfill(4)
            mtime = datetime.fromtimestamp(st.st_mtime, tz=timezone.utc).isoformat()
            full_path = os.path.join(base_dir, rel_prefix, name) if rel_prefix else os.path.join(base_dir, name)
            entries.append({
                "name": name,
                "path": full_path,
                "type": entry_type,
                "size": 0 if is_dir else st.st_size,
                "permissions": perms,
                "modified_at": mtime,
            })

        entries.sort(key=lambda item: (item["type"] != "dir", item["name"].lower()))
        succeed("Directory listed.", entries)
    finally:
        os.close(target_fd)


def handle_read(base_fd: int, rel_path: str, max_bytes_raw: str) -> None:
    parts = parse_rel_path(rel_path, allow_empty=False)
    try:
        max_bytes = int(max_bytes_raw)
        if max_bytes <= 0:
            raise ValueError()
    except ValueError as exc:
        raise FileManagerError("Invalid max_bytes value.") from exc

    parent_fd = walk_dir(base_fd, parts[:-1], create_missing=False)
    try:
        name = parts[-1]
        try:
            fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW, dir_fd=parent_fd)
        except OSError as exc:
            if exc.errno == errno.ELOOP:
                raise FileManagerError("Reading symlinks is not allowed.") from exc
            if exc.errno == errno.ENOENT:
                raise FileManagerError("File not found.") from exc
            raise FileManagerError(f"Failed to open file: {exc.strerror}") from exc

        try:
            st = os.fstat(fd)
            if not stat.S_ISREG(st.st_mode):
                raise FileManagerError("Target is not a regular file.")
            if st.st_size > max_bytes:
                raise FileManagerError(f"File exceeds maximum readable size ({max_bytes} bytes).")

            chunks = []
            total = 0
            while True:
                chunk = os.read(fd, 65536)
                if not chunk:
                    break
                total += len(chunk)
                if total > max_bytes:
                    raise FileManagerError(f"File exceeds maximum readable size ({max_bytes} bytes).")
                chunks.append(chunk)

            raw = b"".join(chunks)
            content = raw.decode("utf-8", errors="replace")
            succeed("File read.", {"content": content, "size": len(raw)})
        finally:
            os.close(fd)
    finally:
        os.close(parent_fd)


def handle_write(base_fd: int, rel_path: str, b64_content: str) -> None:
    parts = parse_rel_path(rel_path, allow_empty=False)
    try:
        data = base64.b64decode(b64_content, validate=True) if b64_content else b""
    except Exception as exc:
        raise FileManagerError("Invalid base64 content.") from exc

    parent_fd = walk_dir(base_fd, parts[:-1], create_missing=True)
    try:
        name = parts[-1]
        try:
            fd = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o644, dir_fd=parent_fd)
        except OSError as exc:
            if exc.errno == errno.ELOOP:
                raise FileManagerError("Writing to symlinks is not allowed.") from exc
            raise FileManagerError(f"Failed to open file for writing: {exc.strerror}") from exc

        try:
            st = os.fstat(fd)
            if not stat.S_ISREG(st.st_mode):
                raise FileManagerError("Target is not a regular file.")
            view = memoryview(data)
            written = 0
            while written < len(view):
                written += os.write(fd, view[written:])
        finally:
            os.close(fd)
    finally:
        os.close(parent_fd)

    succeed("File saved.", {})


def handle_upload(base_fd: int, rel_path: str, staged_fd: int) -> None:
    parts = parse_rel_path(rel_path, allow_empty=False)
    parent_fd = walk_dir(base_fd, parts[:-1], create_missing=False)
    try:
        name = parts[-1]
        try:
            fd = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_TRUNC | os.O_NOFOLLOW, 0o644, dir_fd=parent_fd)
        except OSError as exc:
            if exc.errno == errno.ELOOP:
                raise FileManagerError("Overwriting symlinks is not allowed.") from exc
            raise FileManagerError(f"Failed to open upload target: {exc.strerror}") from exc

        try:
            st = os.fstat(fd)
            if not stat.S_ISREG(st.st_mode):
                raise FileManagerError("Upload target is not a regular file.")
            while True:
                chunk = os.read(staged_fd, 65536)
                if not chunk:
                    break
                view = memoryview(chunk)
                written = 0
                while written < len(view):
                    written += os.write(fd, view[written:])
            os.fchmod(fd, 0o644)
        finally:
            os.close(fd)
    finally:
        os.close(parent_fd)

    succeed("File uploaded.", {})


def handle_create(base_fd: int, rel_path: str, entry_type: str) -> None:
    if entry_type not in ("file", "dir"):
        raise FileManagerError("Entry type must be 'file' or 'dir'.")

    parts = parse_rel_path(rel_path, allow_empty=False)
    parent_fd = walk_dir(base_fd, parts[:-1], create_missing=True)
    try:
        name = parts[-1]
        if entry_type == "dir":
            try:
                os.mkdir(name, 0o755, dir_fd=parent_fd)
            except FileExistsError as exc:
                raise FileManagerError("Entry already exists.") from exc
            except OSError as exc:
                raise FileManagerError(f"Failed to create directory: {exc.strerror}") from exc
        else:
            try:
                fd = os.open(name, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o644, dir_fd=parent_fd)
            except FileExistsError as exc:
                raise FileManagerError("Entry already exists.") from exc
            except OSError as exc:
                if exc.errno == errno.ELOOP:
                    raise FileManagerError("Creating over symlinks is not allowed.") from exc
                raise FileManagerError(f"Failed to create file: {exc.strerror}") from exc
            os.close(fd)
    finally:
        os.close(parent_fd)

    succeed("Entry created.", {})


def _remove_dir_recursive(dir_fd: int) -> None:
    for child in os.listdir(dir_fd):
        st = os.lstat(child, dir_fd=dir_fd)
        if stat.S_ISDIR(st.st_mode):
            child_fd = open_dir_nofollow(child, dir_fd=dir_fd)
            try:
                _remove_dir_recursive(child_fd)
            finally:
                os.close(child_fd)
            os.rmdir(child, dir_fd=dir_fd)
        else:
            # Safely unlinks regular files and child symlinks without following them
            os.unlink(child, dir_fd=dir_fd)


def handle_delete(base_fd: int, rel_path: str) -> None:
    parts = parse_rel_path(rel_path, allow_empty=False)
    parent_fd = walk_dir(base_fd, parts[:-1], create_missing=False)
    try:
        name = parts[-1]
        try:
            st = os.lstat(name, dir_fd=parent_fd)
        except FileNotFoundError as exc:
            raise FileManagerError("Entry not found.") from exc

        if stat.S_ISLNK(st.st_mode):
            raise FileManagerError("Deleting symlinks directly is not allowed.")

        if stat.S_ISDIR(st.st_mode):
            target_fd = open_dir_nofollow(name, dir_fd=parent_fd)
            try:
                _remove_dir_recursive(target_fd)
            finally:
                os.close(target_fd)
            os.rmdir(name, dir_fd=parent_fd)
        else:
            os.unlink(name, dir_fd=parent_fd)
    finally:
        os.close(parent_fd)

    succeed("Entry deleted.", {})


def handle_chmod(base_fd: int, rel_path: str, mode_str: str) -> None:
    parts = parse_rel_path(rel_path, allow_empty=False)
    if not OCTAL_MODE_RE.fullmatch(mode_str):
        raise FileManagerError("Invalid octal permission mode.")

    mode = int(mode_str, 8)
    if mode & 0o7000:
        raise FileManagerError("Special permission bits (setuid/setgid/sticky) are not allowed.")

    parent_fd = walk_dir(base_fd, parts[:-1], create_missing=False)
    try:
        name = parts[-1]
        try:
            fd = os.open(name, os.O_RDONLY | os.O_NOFOLLOW, dir_fd=parent_fd)
        except OSError as exc:
            if exc.errno == errno.ELOOP:
                raise FileManagerError("Changing permissions on symlinks is not allowed.") from exc
            if exc.errno == errno.ENOENT:
                raise FileManagerError("Entry not found.") from exc
            raise FileManagerError(f"Failed to open entry for chmod: {exc.strerror}") from exc

        try:
            os.fchmod(fd, mode)
        finally:
            os.close(fd)
    finally:
        os.close(parent_fd)

    succeed("Permissions updated.", {"permissions": f"{mode:04o}"})


def handle_mkdir(base_fd: int, rel_path: str) -> None:
    parts = parse_rel_path(rel_path, allow_empty=False)
    target_fd = walk_dir(base_fd, parts, create_missing=True)
    os.close(target_fd)
    succeed("Directory ensured.", {})


def main() -> None:
    if len(sys.argv) < 3:
        fail("Usage: filemanager_helper.py <subcommand> <base_dir> [args...]")

    sub = sys.argv[1]
    base_dir = sys.argv[2]
    args = sys.argv[3:]

    if sub not in ("list", "read", "write", "create", "delete", "chmod", "mkdir", "upload"):
        fail(f"Unknown filemanager subcommand: {sub}")

    home_root, conf_dir, is_test_mode = get_runtime_config()

    staged_fd = None
    base_fd = None
    try:
        base_fd, username, base_st = verify_and_open_base(base_dir, home_root, conf_dir, is_test_mode)

        if sub == "upload":
            if len(args) < 2:
                raise FileManagerError("Usage: lc-cli filemanager upload <base_dir> <rel_path> <staged_temp_file>")
            staged_fd = open_staged_file(args[1], is_test_mode)

        expected_home = os.path.join(os.path.realpath(home_root), username)
        drop_privileges_to_tenant(username, expected_home, base_st)

        if sub == "list":
            rel_path = args[0] if len(args) >= 1 else ""
            handle_list(base_fd, expected_home, rel_path)
        elif sub == "read":
            if len(args) < 1:
                raise FileManagerError("Usage: lc-cli filemanager read <base_dir> <rel_path> [max_bytes]")
            max_bytes = args[1] if len(args) >= 2 else "5242880"
            handle_read(base_fd, args[0], max_bytes)
        elif sub == "write":
            if len(args) < 1:
                raise FileManagerError("Usage: lc-cli filemanager write <base_dir> <rel_path> <base64_content>")
            b64_content = args[1] if len(args) >= 2 else ""
            handle_write(base_fd, args[0], b64_content)
        elif sub == "create":
            if len(args) < 1:
                raise FileManagerError("Usage: lc-cli filemanager create <base_dir> <rel_path> <file|dir>")
            entry_type = args[1] if len(args) >= 2 else "file"
            handle_create(base_fd, args[0], entry_type)
        elif sub == "delete":
            if len(args) < 1:
                raise FileManagerError("Usage: lc-cli filemanager delete <base_dir> <rel_path>")
            handle_delete(base_fd, args[0])
        elif sub == "chmod":
            if len(args) < 2:
                raise FileManagerError("Usage: lc-cli filemanager chmod <base_dir> <rel_path> <octal_mode>")
            handle_chmod(base_fd, args[0], args[1])
        elif sub == "mkdir":
            if len(args) < 1:
                raise FileManagerError("Usage: lc-cli filemanager mkdir <base_dir> <rel_path>")
            handle_mkdir(base_fd, args[0])
        elif sub == "upload":
            handle_upload(base_fd, args[0], staged_fd)
    except FileManagerError as exc:
        fail(str(exc))
    except OSError as exc:
        fail(f"Filesystem error: {exc.strerror or str(exc)}")
    finally:
        if staged_fd is not None:
            os.close(staged_fd)
        if base_fd is not None:
            os.close(base_fd)


if __name__ == "__main__":
    main()
