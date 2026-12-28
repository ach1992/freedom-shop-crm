"""Build official Stable assets from one exact trusted CRM Git revision.

This is an offline build, not authorization to tag, publish or install.
The installed updater will consume the manifest and official release identity.
"""
import argparse
import io
import zipfile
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

def native_reference(native, members):
    # Compile through the selected CRM generators using only committed Native
    # code. No checkout config, credentials, source DB or network required.
    commit=git("rev-parse","HEAD^{commit}",root=native).decode().strip()
    tag=git("describe","--tags","--exact-match","--match","v[0-9]*",commit,root=native).decode().strip()
    if not re.fullmatch(r"v[0-9]+\.[0-9]+\.[0-9]+",tag):
        raise ValueError("Expected a qualified Native Stable tag")
    with tempfile.TemporaryDirectory(prefix="crm-native-ref-") as temp:
        root=Path(temp)
        for name,data in members.items():
            path=root/name
            path.parent.mkdir(parents=True,exist_ok=True)
            path.write_bytes(data)
        source=git("archive","--format=zip",commit,"src","messages",root=native)
        with zipfile.ZipFile(io.BytesIO(source)) as z:
            z.extractall(root/"native")
        code=r'''
        require 'src/runtime.php';
        require 'src/native_source.php';
        $root=realpath('native');
        $out=[];
        foreach (['lifecycle','planning','opportunities'] as $scope) {
            $bundles=[growthBundle('generate_lifecycle_review_sql.php',$root,1700000000,$scope,null,
                $scope==='lifecycle'?null:['rules'=>[],'groups'=>[]])];
            if ($scope==='lifecycle') $bundles[]=growthBundle('generate_native_segment_preview.php',$root,1700000000);
            $out[$scope]=growthNativeIdentity($bundles,$root)['sha256'];
        }
        echo growthJson($out);
        '''
        digests=json.loads(subprocess.check_output(["php","-r",code],cwd=root))
    return dict(commit=commit,version=tag,digests=digests)


def build(version, revision, output, *, native, root=ROOT):
    if native is None:
        raise ValueError("Stable packaging requires qualified Native source")
    return _build_assets(version,revision,output,root,native)


def _build_assets(version, revision, output, root=ROOT, native=None):
    """Synthetic updater tests can exercise unqualified archive fixtures."""
    if not re.fullmatch(r"v(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)",version):
        raise ValueError("Stable version must be vMAJOR.MINOR.PATCH")
    # Resolve once. A subsequent ref movement cannot change the package.
    commit=git("rev-parse","--verify",revision+"^{commit}",root=root).decode().strip()
    tree=git("rev-parse",commit+"^{tree}",root=root).decode().strip()
    archive,members=archive_bundle(commit,root)
    qualified_native=[]
    if native is not None:
        reference=native_reference(native,members)
        qualified_native=[reference["commit"]]
        path="src/native_reference.json"
        if path in members:
            raise ValueError("Reserved generated release member")
        members[path]=(json.dumps(reference,sort_keys=True)+"\n").encode()
        buffer=io.BytesIO(archive)
        with zipfile.ZipFile(buffer,"a") as z:
            z.writestr(zipfile.ZipInfo(path),members[path])
        archive=buffer.getvalue()
    name="freedom-shop-crm-"+version
    archive_name=name+".zip";manifest_name=name+".manifest.json"
    manifest={"format_version":1,"product":"freedom-shop-crm","version":version,
              "commit":commit,"tree":tree,
              "archive":{"name":archive_name,"size":len(archive),"sha256":sha256(archive)},
              "runtime_sha256":member_digest(members),
              "members":{f:{"size":len(data),"sha256":sha256(data)} for f,data in sorted(members.items())},
              "migrations":migration_manifest(members),
              "qualified_native_commits":qualified_native}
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
    parser.add_argument("--native",type=Path)
    args=parser.parse_args()
    if args.predecessor:
        if args.native:parser.error("--native is only for Stable build")
        manifest,digest=predecessor(args.revision,args.output)
        print(json.dumps({"commit":manifest["commit"],"tree":manifest["tree"],
            "runtime_sha256":manifest["runtime_sha256"],"manifest_sha256":digest,"members":len(manifest["members"])}))
        return
    if not args.native:parser.error("Stable packaging requires --native /path/to/qualified-tag")
    manifest=build(args.version,args.revision,args.output,native=args.native)
    print(json.dumps({"version":manifest["version"],"commit":manifest["commit"],
        "tree":manifest["tree"],"members":len(manifest["members"]),"runtime_sha256":manifest["runtime_sha256"]}))

if __name__=="__main__":
    main()
