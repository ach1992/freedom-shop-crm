"""Plan or execute impact-based local qualification, without hosted CI.

A base is a previously qualified CRM revision, not evidence that any arbitrary
branch passed. If the native dependency changed, provide its baseline too
(or --native-changed). --full is for a new baseline or broad qualification.
The plan uses the current worktree; exact acceptance requires a clean commit.
"""
import argparse
import ast
import base64
import hashlib
import io
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import time
import zipfile

ROOT = Path(__file__).resolve().parents[1]
UNITS = {"api_contract", "allocation", "economics", "intelligence", "pilot_outcomes", "planning_policy", "journeys", "purchased_volume", "analytics"}
GROWTH = {"growth", "unit:allocation", "unit:economics", "unit:planning_policy", "unit:purchased_volume", "unit:analytics"}
INTEL = {"intelligence", "unit:intelligence"}
PILOT = {"pilot", "unit:pilot_outcomes", "unit:intelligence", "unit:planning_policy", "unit:journeys"}
COORD = {"coordination"}
ALL = GROWTH | INTEL | PILOT | COORD | {"package", "selector", "unit:api_contract"}
# Full growth shares the cohort assertions, but the focused entry point
# has its own initialization/early return and its own fixture environment.
FOCUSED_SETUP_INPUTS = {
    "database/schema.sql", "tests/qualify_growth_refresh.py",
    "tests/qualify_growth_intelligence.py", "tests/qualify_growth_api.py",
    "tests/planning_fixture.py", "tests/test_economics.py", "tests/native_fixture.py",
}
# These are behavior/fixture boundaries, not PHP include-only boundaries.
# In particular the common compiler, config, storage and HTTP/CLI dispatch
# have transitive consumers. Unknown/new code gets broad qualification.
DOMAINS = {
    **{p: ALL for p in ("api.php", "openapi.php", "scripts/growth.php", "src/application.php",
        "src/runtime.php", "src/principals.php", "src/lifecycle.php", "src/native_source.php",
        "src/planning_store.php", "scripts/generate_lifecycle_review_sql.php",
        "scripts/native_query_bundle.php", "database/schema.sql")},
    **{p: GROWTH for p in ("src/state.php", "src/allocation.php",
        "scripts/prepare_allocation.php", "scripts/generate_native_segment_preview.php",
        "scripts/planning_queries.php", "src/opportunities.php", "src/economics.php",
        "src/economics_store.php", "scripts/economic_scenarios.php",
        "tests/qualify_growth_planning.py", "tests/qualify_growth_economics.py")},
    **{p: GROWTH | PILOT for p in ("scripts/planning_policy.php",
        "src/measurements.php", "scripts/campaign_measurements.php", "src/campaign_journey.php", "scripts/campaign_journeys.php")},
    **{p: INTEL | PILOT for p in ("src/intelligence.php", "scripts/intelligence_queries.php")},
    **{p: PILOT for p in ("src/campaign_value.php", "scripts/read_pilot_outcomes.php",
        "tests/qualify_native_pilot_outcomes.py", "tests/qualify_growth_measurements.py",
        "tests/qualify_growth_long_value.py", "src/campaign_journey_native.php", "tests/qualify_growth_journeys.py")},
    "src/planning.php": GROWTH | PILOT | COORD,
    "scripts/prepare_planning_policy.py": {"unit:planning_policy"},
    "tests/qualify_growth_intelligence.py": INTEL,
    "tests/qualify_growth_refresh.py": GROWTH | INTEL,
    "src/customers.php": GROWTH,
    "src/purchased_volume.php": GROWTH,
    "src/analytics.php": GROWTH,
    "src/analytics_native.php": GROWTH,
    "tests/qualify_growth_analytics.py": GROWTH,
    "tests/test_analytics.py": {"unit:analytics"},
    "src/operational_facts.php": ALL,
    "src/commercial.php": COORD | {"unit:api_contract"},
    "scripts/read_native_commercial.php": COORD,
    "src/campaign_scope_native.php": COORD,
    "src/campaign_operations.php": ALL,
    "src/api_contract.php": ALL,
    "src/catalogue.php": GROWTH,
    "src/selection.php": GROWTH | COORD,
    "src/crm_records.php": ALL,
    "src/native_transitions.php": COORD,
    "tests/qualify_ai_workflow.py": COORD,
    "scripts/native_campaign_operations.php": COORD,
    "tests/qualify_campaign_operations.py": COORD,
    "tests/fixtures/native_operation_outcomes.php": COORD,
    "src/audience_scope.php": GROWTH | PILOT | COORD,
    "tests/fixtures/native_coordination.php": COORD,
    "tests/qualify_native_coordination.py": COORD,
    "src/decision.php": ALL,
    "src/decision_native.php": GROWTH,
    "src/review.php": GROWTH,
    "tests/qualify_growth_review.py": GROWTH,
    "src/purchased_volume_native.php": GROWTH,
    "scripts/read_purchased_volume.php": GROWTH,
    "tests/qualify_growth_purchased.py": GROWTH,
    "tests/qualify_growth_decision.py": GROWTH,
    "tests/test_purchased_volume.py": {"unit:purchased_volume"},
    "scripts/customer_queries.php": GROWTH,
    "tests/qualify_growth_customers.py": GROWTH,
    "tests/qualify_growth_api.py": ALL,
    "tests/planning_fixture.py": ALL,
    "tests/native_fixture.py": ALL,
    "tests/qualify_native_migrated_reports.py": PILOT | COORD,
    "tests/test_economics.py": ALL,  # imported by the shared FPM fixture
    "tests/test_allocation.py": {"unit:allocation"},
    "tests/test_intelligence.py": {"unit:intelligence"},
    "tests/test_pilot_outcomes.py": {"unit:pilot_outcomes"},
    "tests/test_journeys.py": {"unit:journeys"},
    "tests/test_planning_policy.py": {"unit:planning_policy"},
    "tests/validate.py": {"selector", "package"},
    "tests/test_validation.py": {"selector"},
    "tests/test_api_contract.py": {"unit:api_contract"},
    "scripts/runtime-files.txt": {"package", "selector"},
}

def git(*args, root=ROOT):
    return subprocess.check_output(["git", "-C", str(root), *args])

def changed(base, root=ROOT):
    # Deletions and both rename sides matter. Include untracked non-ignored files.
    raw = git("diff", "--name-only", "-z", "--no-renames", base, "--", root=root)
    raw += git("ls-files", "-z", "--others", "--exclude-standard", root=root)
    return sorted(set(os.fsdecode(p) for p in raw.split(b"\0") if p))

def prior(base, path, root=ROOT):
    p = subprocess.run(["git", "-C", str(root), "show", base + ":" + path],
                       capture_output=True)
    return p.stdout if p.returncode == 0 else None

def comment_only(path, before, after):
    if before is None or after is None or before == after:
        return False
    if path.endswith(".py"):
        try:
            return ast.dump(ast.parse(before, type_comments=True)) == ast.dump(ast.parse(after, type_comments=True))
        except (SyntaxError, ValueError):
            return False
    if not path.endswith(".php"):
        return False
    # Tokenize/parse, never execute candidate PHP. Keep string/HTML/operator
    # tokens exact. Line-number/reflection-sensitive source is not exempted.
    for sensitive in (b"__LINE__", b"__COMPILER_HALT_OFFSET__", b"Reflection", b"getDocComment"):
        if sensitive.lower() in before.lower() or sensitive.lower() in after.lower():
            return False
    code = r"""
    $in=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $norm=function($source) {
        $out=[];
        foreach(token_get_all(base64_decode($source,true),TOKEN_PARSE) as $t) {
            if(is_array($t)&&in_array($t[0],[T_COMMENT,T_DOC_COMMENT,T_WHITESPACE],true))continue;
            $out[]=is_array($t)?[$t[0],$t[1]]:$t;
        }
        return $out;
    };
    echo $norm($in[0])===$norm($in[1])?'same':'different';
    """
    try:
        p = subprocess.run(["php", "-r", code], input=json.dumps(
            [base64.b64encode(x).decode() for x in (before, after)]),
            text=True, capture_output=True, check=True)
        return p.stdout == "same"
    except (OSError, subprocess.CalledProcessError):
        return False

def documentation(path):
    return path == "README.md" or (
        path.startswith("docs/") and path.endswith(".md"))

def select(changes, *, equivalent=(), dependency_changed=False, full=False, scale=False):
    selected, reasons, lint = set(), {}, set()
    equivalent = set(equivalent)
    focused_setup = full or dependency_changed or scale
    for path in changes:
        if documentation(path):
            reason, checks = "documentation", set()
        elif path in equivalent:
            reason, checks = "token/AST-equivalent comment or formatting change", set()
        elif path.startswith("config/") and path.endswith(".example.json"):
            reason, checks = "example contract/package", {"package"}
        elif path in DOMAINS:
            reason, checks = "affected behavior or validation dependency", DOMAINS[path].copy()
        elif path in (".gitignore", ".gitattributes", "LICENSE"):
            reason, checks = "repository/package integrity", {"package", "selector"}
        else:
            reason, checks = "unknown/shared/CI/dependency path; conservative fallback", ALL.copy()
            focused_setup = True
        if checks and path in FOCUSED_SETUP_INPUTS:
            focused_setup = True
        if checks and path.endswith(".php") and not path.startswith(("data/", "reports/")):
            lint.add(path)
            checks = checks | {"package"}
        if path in ("database/schema.sql",):
            checks = checks | {"package"}
        selected |= checks
        reasons[path] = reason
    if dependency_changed or full or scale:
        selected |= ALL
    # Ordinary runtime changes need the shared cohort assertions only once.
    # Do not deduplicate an affected independent fixture entry point.
    if "growth" in selected and not focused_setup:
        selected.discard("intelligence")
    if full or dependency_changed or scale:
        lint.add("*")
    return {"checks": sorted(selected), "lint": sorted(lint), "reasons": reasons,
            "native_dependency_changed": dependency_changed, "scale": scale}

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
    expected = {f for f in files if f in ("api.php", "openapi.php", "database/schema.sql", "LICENSE") or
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

def archive_contents(revision, root=ROOT):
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
    with zipfile.ZipFile(io.BytesIO(git("archive", "--format=zip", revision, *paths, root=root))) as archive:
        names = [info.filename for info in archive.infolist() if not info.is_dir()]
        if len(names) != len(set(names)) or set(names) != expected:
            raise ValueError("runtime archive membership mismatch: missing="+repr(sorted(expected-set(names)))+
                             ", unexpected="+repr(sorted(set(names)-expected)))
        members = {f: archive.read(f) for f in names}
    if members != intended or member_digest(members) != member_digest(intended):
        raise ValueError("runtime archive content mismatch: "+repr(sorted(f for f in expected if members[f]!=intended[f])))
    return members

def validate_examples(root, members):
    for f, data in members.items():
        if f.endswith(".json"):
            json.loads(data)
    # Reuse real validators on the example contracts; no database or native
    # process is started. Standalone measurement shares the binding fields.
    code = r"""
    require 'src/application.php';
    $load=fn($name)=>json_decode(file_get_contents('config/'.$name.'.example.json'),false,512,JSON_THROW_ON_ERROR);
    $cfg=growthConfig('config/config.example.json');
    $cfg['api_principals']['crm']['token_sha256']=hash('sha256','fixture-only');
    $principal=growthAuthenticate($cfg,'fixture-only');
    if ($principal['capabilities']!==['read','maintain'] || array_keys($principal['instances'])!==array_keys($cfg['instances']))
        throw new RuntimeException('invalid_example_principal');
    foreach($cfg['instances'] as $k=>$v) {
        growthValidateInstance($k,$v,$cfg['analytics']);
        growthReviewDays($v);
        foreach (['refresh','review'] as $kind)
            if (isset(growthCadencePlan($v,$kind,time(),null)['error'])) throw new RuntimeException('invalid_example_cadence');
    }
    $policy=growthValidatePlanningPolicy($cfg,$load('planning'));
    growthAllocationSpec($load('allocation'),$policy);
    growthEconomicValidate($cfg,$load('economics'));
    foreach($load('campaign_measurements')->measurements as $m)growthMeasurementValidate($m);
    foreach($load('campaign_journeys')->journeys as $j)growthJourneyValidate($j);
    $m=$load('measurement');growthMeasurementDays($m->days);
    unset($m->format_version,$m->days,$m->arms_source);growthMeasurementValidate($m);
    echo "EXAMPLE_CONTRACTS_PASS\n";
    """
    subprocess.run(["php", "-r", code], cwd=root, check=True)

def package(root=ROOT):
    if git("status", "--porcelain", root=root).strip():
        paths = (root/"scripts/runtime-files.txt").read_text().splitlines()
        files = {os.fsdecode(p) for p in git("ls-files", "-z", "--cached", "--others", "--exclude-standard", root=root).split(b"\0")
                 if p and (root/os.fsdecode(p)).is_file()}
        expected = runtime_members(paths, files)
        if any((root/f).is_symlink() for f in expected):
            raise ValueError("runtime manifest coverage mismatch")
        members = {f: (root/f).read_bytes() for f in expected}
        validate_examples(root, members)
        print("RUNTIME_WORKTREE_PACKAGE_PASS", len(members), "members", member_digest(members),
              "(development feedback; committed archive not qualified)", flush=True)
    else:
        revision = git("rev-parse", "HEAD", root=root).decode().strip()
        members = archive_contents(revision, root)
        # Validate actual archived inputs, not potentially checkout-filtered
        # worktree bytes; do not load private config or leave an archive behind.
        with tempfile.TemporaryDirectory(prefix="crm-validate-package-") as tmp:
            archive_root = Path(tmp)
            for f, data in members.items():
                path = archive_root/f
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(data)
            validate_examples(archive_root, members)
        print("RUNTIME_PACKAGE_PASS", len(members), "members", member_digest(members), "revision", revision, flush=True)
    return set(members)

def run(plan, native):
    checks = set(plan["checks"])
    if checks & {"growth", "intelligence", "pilot", "coordination"} and native is None:
        raise ValueError("selected native qualification needs --native /trusted/source")
    if "pilot" in checks and git("status","--porcelain",root=native).strip():
        raise ValueError("native pilot archive requires a clean trusted Git source")
    env = dict(os.environ, PYTHONDONTWRITEBYTECODE="1", PYTHONPATH=str(ROOT/"tests"))
    def command(args):
        t = time.monotonic()
        print("RUN", json.dumps([str(a) for a in args]), flush=True)
        subprocess.run([str(a) for a in args], cwd=ROOT, env=env, check=True)
        print("PASS", round(time.monotonic()-t,3), "seconds", flush=True)
    if "selector" in checks:
        command([sys.executable,"-m","unittest","discover","-s","tests","-p","test_validation.py","-v"])
    if "package" in checks:
        files = package()
    else:
        files = set()
    for path in (sorted(f for f in files if f.endswith(".php")) if "*" in plan["lint"] else plan["lint"]):
        if (ROOT/path).is_file():
            command(["php","-l",path])
    units = sorted(c.removeprefix("unit:") for c in checks if c.startswith("unit:"))
    if units:
        command([sys.executable,"-m","unittest","-v",*["test_"+u for u in units]])
    if "growth" in checks:
        command([sys.executable,"tests/qualify_growth_refresh.py",native,"--api",*(["--scale"] if plan["scale"] else [])])
    if "intelligence" in checks:
        command([sys.executable,"tests/qualify_growth_refresh.py",native,"--intelligence-only","--api"])
    if "pilot" in checks:
        # The pilot harness needs an isolated writable native copy and
        # synthetic baseInfo. Never write into the selected source tree.
        with tempfile.TemporaryDirectory(prefix="crm-validate-pilot-") as tmp:
            archive=Path(tmp)/"native.zip"
            command(["git","-C",native,"archive","--format=zip","--output="+str(archive),"HEAD"])
            command([sys.executable,"tests/qualify_native_pilot_outcomes.py",archive])
    if checks & {"pilot", "coordination"}:
        # Native owns migration mechanics. Historical qualification is
        # applicable when the selected release supplies its actual writer
        # and migration fixture; a predecessor fresh-schema pass is not
        # evidence that a later migration has been exercised.
        if (native/"tools/test_message_storage_migration.py").is_file():
            command([sys.executable,"tests/qualify_native_migrated_reports.py",native])
        else:
            print("Native historical migration fixture not supplied by selected source",flush=True)
    if "coordination" in checks:
        command([sys.executable,"tests/qualify_native_coordination.py",native])
    print("VALIDATION_SELECTED_PASS",flush=True)

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    choice=parser.add_mutually_exclusive_group(required=True)
    choice.add_argument("--base")
    choice.add_argument("--full",action="store_true")
    parser.add_argument("--native",type=Path)
    parser.add_argument("--native-base")
    parser.add_argument("--native-changed",action="store_true")
    parser.add_argument("--scale",action="store_true",help="include broad scale qualification")
    parser.add_argument("--run",action="store_true",help="execute the selected checks; otherwise print plan only")
    args=parser.parse_args()
    native=args.native.resolve() if args.native else None
    if args.native_base and not native:
        parser.error("--native-base requires --native")
    base=git("rev-parse","--verify",args.base+"^{commit}").decode().strip() if args.base else None
    paths=changed(base) if base else []
    equivalent=[p for p in paths if p.endswith((".php",".py")) and not p.startswith(("reports/","data/")) and
                (ROOT/p).is_file() and not (ROOT/p).is_symlink() and
                git("ls-tree",base,"--",p).startswith(b"100") and
                git("ls-tree",base,"--",p).split(b" ",1)[0] == (b"100755" if (ROOT/p).stat().st_mode & 0o100 else b"100644") and
                comment_only(p,prior(base,p),(ROOT/p).read_bytes() if (ROOT/p).is_file() else None)]
    native_changes=changed(args.native_base,native) if args.native_base else []
    dependency_changed=args.native_changed or any(not p.endswith(".md") for p in native_changes)
    if native and not args.native_base and git("status","--porcelain",root=native).strip():
        dependency_changed=True
    plan=select(paths,equivalent=equivalent,dependency_changed=dependency_changed,full=args.full,scale=args.scale)
    plan.update(base=base,head=git("rev-parse","HEAD").decode().strip(),
                clean_worktree=not bool(git("status","--porcelain").strip()),
                native_head=git("rev-parse","HEAD",root=native).decode().strip() if native else None,
                native_base=args.native_base,native_paths=native_changes)
    print(json.dumps(plan,indent=2),flush=True)
    if args.run:
        run(plan,native)

if __name__=="__main__":
    try:
        main()
    except (ValueError, OSError, zipfile.BadZipFile, subprocess.CalledProcessError) as exc:
        print("VALIDATION_FAILED",type(exc).__name__,str(exc),file=sys.stderr)
        sys.exit(1)
