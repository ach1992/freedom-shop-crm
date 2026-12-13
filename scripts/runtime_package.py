"""Exact committed runtime packaging, shared by release build and validation."""
import hashlib
import io
import os
from pathlib import Path
import subprocess
import zipfile

ROOT = Path(__file__).resolve().parents[1]

def git(*args, root=ROOT):
    return subprocess.check_output(["git", "-C", str(root), *args])

def runtime_members(paths, files):
    # One allowlist for deployment and validation; coverage comes from the
    # intended inventory, not from the archive (which may omit files).
    if not paths or len(paths) != len(set(paths)) or any(not p or Path(p).is_absolute() or ".." in Path(p).parts for p in paths):
        raise ValueError("invalid runtime manifest")
    actual = set()
    for p in paths:
        matches = {f for f in files if f == p or f.startswith(p+"/")}
        if not matches:
            raise ValueError("missing runtime path: "+p)
        if actual & matches:
            raise ValueError("overlapping runtime paths")
        actual |= matches
    expected = {f for f in files if f in ("api.php", "openapi.php", "owner.php", "database/schema.sql", "LICENSE") or
                f.startswith("src/") or (f.startswith("scripts/") and f.endswith(".php")) or
                (f.startswith("config/") and f.endswith(".example.json"))}
    if expected != actual:
        raise ValueError("runtime manifest coverage mismatch")
    # This is the existing packaging contract, not an application constraint.
    # Reconcile it with the manifest when adding new reviewed runtime assets.
    if any(f.startswith(("data/", "reports/", "tests/", "strategy/", "docs/", ".git/"))
           or f == "config/config.json" or f == "scripts/runtime-files.txt"
           or f.endswith(".py") for f in actual):
        raise ValueError("non-runtime package member")
    return actual

def member_digest(members):
    return hashlib.sha256("".join(hashlib.sha256(v).hexdigest()+"  "+f+"\n"
                                  for f,v in sorted(members.items())).encode()).hexdigest()

def archive_bundle(revision, root=ROOT):
    """Verify the actual documented ZIP against the committed runtime blobs."""
    paths = git("show", revision+":scripts/runtime-files.txt", root=root).decode().splitlines()
    entries = {}
    for entry in git("ls-tree", "-r", "-z", revision, root=root).split(b"\0"):
        if entry:
            metadata, path = entry.split(b"\t", 1)
            entries[os.fsdecode(path)] = metadata.split()
    expected = runtime_members(paths, entries)
    if any(entries[f][0] not in (b"100644", b"100755") or entries[f][1] != b"blob" for f in expected):
        raise ValueError("runtime archive requires regular file blobs")
    intended = {f: git("show", revision+":"+f, root=root) for f in expected}
    # Same Git archive operation as INSTALL.md, including archive attributes.
    package = git("archive", "--format=zip", revision, *paths, root=root)
    with zipfile.ZipFile(io.BytesIO(package)) as archive:
        names = [info.filename for info in archive.infolist() if not info.is_dir()]
        if len(names) != len(set(names)) or set(names) != expected:
            raise ValueError("runtime archive membership mismatch: missing="+repr(sorted(expected-set(names)))+
                             ", unexpected="+repr(sorted(set(names)-expected)))
        members = {f: archive.read(f) for f in names}
    if members != intended or member_digest(members) != member_digest(intended):
        raise ValueError("runtime archive content mismatch: "+repr(sorted(f for f in expected if members[f]!=intended[f])))
    return package, members

def archive_contents(revision, root=ROOT):
    return archive_bundle(revision, root)[1]
