"""Build official Stable assets from one exact trusted CRM Git revision.

This is an offline build, not authorization to tag, publish or install.
The installed updater will consume the manifest and official release identity.
"""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess
import tempfile

from runtime_package import ROOT, archive_bundle, git, member_digest

def sha256(data):
    return hashlib.sha256(data).hexdigest()

def migration_manifest(members):
    # Evaluate only the selected trusted committed migration constants,
    # never an installed config or DB, and never current worktree code.
    with tempfile.TemporaryDirectory(prefix="crm-release-schema-") as temp:
        root=Path(temp)
        for name in ("src/runtime.php","src/schema_migrations.php"):
            path=root/name
            path.parent.mkdir(parents=True,exist_ok=True)
            path.write_bytes(members[name])
        code=r"""
        require 'src/runtime.php';
        require 'src/schema_migrations.php';
        $out=[];
        foreach(growthSchemaMigrations() as $id=>$migration)
            $out[$id]=hash('sha256',growthJson($migration));
        echo growthJson((object)$out);
        """
        result=subprocess.run(["php","-r",code],cwd=root,capture_output=True,check=True)
        return json.loads(result.stdout)

def predecessor(revision, output, root=ROOT):
    """Private evidence from the exact reviewed previous managed runtime.
    Never claim a version, published release or observed installed identity.
    """
    commit=git("rev-parse","--verify",revision+"^{commit}",root=root).decode().strip()
    tree=git("rev-parse",commit+"^{tree}",root=root).decode().strip()
    _,members=archive_bundle(commit,root)
    manifest={"format_version":1,"product":"freedom-shop-crm","kind":"manual_predecessor",
              "commit":commit,"tree":tree,"runtime_sha256":member_digest(members),
              "members":{f:{"size":len(data),"sha256":sha256(data)} for f,data in sorted(members.items())},
              "migrations":migration_manifest(members) if "src/schema_migrations.php" in members else {}}
    output=Path(output)
    raw=(json.dumps(manifest,sort_keys=True,indent=2,ensure_ascii=False)+"\n").encode()
    with output.open("xb") as f:f.write(raw)
    return manifest,sha256(raw)

def build(version, revision, output, root=ROOT, qualified_native=()):
    if not re.fullmatch(r"v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)",version):
        raise ValueError("Stable version must be vMAJOR.MINOR.PATCH")
    if any(not re.fullmatch(r"[0-9a-f]{40}",sha) for sha in qualified_native):
        raise ValueError("Native qualification references must be exact Git commits")
    # Resolve once. A subsequent ref movement cannot change the package.
    commit=git("rev-parse","--verify",revision+"^{commit}",root=root).decode().strip()
    tree=git("rev-parse",commit+"^{tree}",root=root).decode().strip()
    archive,members=archive_bundle(commit,root)
    name="freedom-shop-crm-"+version
    archive_name=name+".zip";manifest_name=name+".manifest.json"
    manifest={"format_version":1,"product":"freedom-shop-crm","version":version,
              "commit":commit,"tree":tree,
              "archive":{"name":archive_name,"size":len(archive),"sha256":sha256(archive)},
              "runtime_sha256":member_digest(members),
              "members":{f:{"size":len(data),"sha256":sha256(data)} for f,data in sorted(members.items())},
              "migrations":migration_manifest(members),
              # Caller supplies independently verified qualification refs;
              # they are evidence, not a new mandatory compatibility lock.
              "qualified_native_commits":sorted(set(qualified_native))}
    manifest_bytes=(json.dumps(manifest,sort_keys=True,indent=2,ensure_ascii=False)+"\n").encode()
    assets={archive_name:archive,manifest_name:manifest_bytes}
    assets["SHA256SUMS"]="".join(sha256(data)+"  "+name+"\n" for name,data in sorted(assets.items())).encode()
    output=Path(output)
    output.mkdir(parents=True,exist_ok=True)
    if any((output/name).exists() or (output/name).is_symlink() for name in assets):
        raise ValueError("release asset destination already exists")
    # Exclusive writes: no overwrite of unrelated previously built artifacts.
    for name,data in assets.items():
        with (output/name).open("xb") as f:
            f.write(data)
    return manifest

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    mode=parser.add_mutually_exclusive_group(required=True)
    mode.add_argument("--version")
    mode.add_argument("--predecessor",action="store_true")
    parser.add_argument("--revision",required=True)
    parser.add_argument("--output",type=Path,required=True)
    parser.add_argument("--qualified-native",action="append",default=[])
    args=parser.parse_args()
    if args.predecessor:
        if args.qualified_native:parser.error("--qualified-native is only for Stable build")
        manifest,digest=predecessor(args.revision,args.output)
        print(json.dumps({"commit":manifest["commit"],"tree":manifest["tree"],
            "runtime_sha256":manifest["runtime_sha256"],"manifest_sha256":digest,"members":len(manifest["members"])}))
        return
    manifest=build(args.version,args.revision,args.output,qualified_native=args.qualified_native)
    print(json.dumps({"version":manifest["version"],"commit":manifest["commit"],
        "tree":manifest["tree"],"members":len(manifest["members"]),"runtime_sha256":manifest["runtime_sha256"]}))

if __name__=="__main__":
    main()
