"""Impact selection, real Git change detection and safe nonfunctional equivalence."""
import subprocess
import json
import io
from contextlib import redirect_stdout
import shutil
import sys
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch
import validate


class SelectionTests(unittest.TestCase):
    def check(self, paths, **kw):
        return set(validate.select(paths, **kw)["checks"])

    def test_documentation_and_labels(self):
        self.assertEqual(self.check(["README.md", "docs/INSTALL.md",
                                     "docs/PROJECT-SPEC.md",
                                     "docs/API.md"]), set())
        self.assertEqual(self.check(["src/runtime.php"], equivalent=["src/runtime.php"]), set())
        # There is no standalone runtime display-label or translation
        # catalogue here. A changed PHP string can be a public JSON contract.
        self.assertEqual(self.check(["api.php"]), validate.ALL - {"intelligence"})

    def test_isolated_and_mixed(self):
        p = self.check(["src/intelligence.php", "docs/INSTALL.md"])
        self.assertIn("intelligence", p)
        self.assertIn("pilot", p)
        self.assertNotIn("growth", p)
        self.assertNotIn("unit:economics", p)
        p = self.check(["src/campaign_value.php"])
        self.assertEqual(p, validate.PILOT | {"package"})
        p = self.check(["src/intelligence.php", "src/economics.php"])
        self.assertIn("growth", p)
        self.assertIn("pilot", p)
        self.assertNotIn("intelligence", p)  # included by growth
        self.assertIn("unit:economics", p)
        self.assertIn("unit:intelligence", p)

    def test_config_shared_dependency_ci_unknown(self):
        for path in ("src/runtime.php", "src/native_source.php", "src/lifecycle.php",
                     "scripts/native_query_bundle.php", "api.php", "openapi.php"):
            with self.subTest(path=path):
                self.assertEqual(self.check([path]), validate.ALL - {"intelligence"})
        for path in ("database/schema.sql", ".github/workflows/ci.yml", "composer.lock",
                     "src/new_shared.php", "config/new-contract.json"):
            with self.subTest(path=path):
                self.assertEqual(self.check([path]), validate.ALL)
        self.assertEqual(self.check(["README.md"], dependency_changed=True), validate.ALL)
        self.assertEqual(self.check([], full=True), validate.ALL)
        self.assertEqual(self.check([], scale=True), validate.ALL)
        self.assertEqual(self.check(["config/config.example.json"]), {"package"})
        self.assertEqual(self.check(["scripts/runtime-files.txt"]), {"package", "selector"})

    def test_synthetic_fixture_and_test_dependencies(self):
        self.assertEqual(self.check(["tests/test_planning_policy.py"]), {"unit:planning_policy"})
        self.assertEqual(self.check(["tests/test_journeys.py"]), {"unit:journeys"})
        self.assertIn("growth", self.check(["tests/test_economics.py"]))
        self.assertEqual(self.check(["tests/test_allocation.py"]), {"unit:allocation"})
        self.assertEqual(self.check(["tests/qualify_growth_api.py"]), validate.ALL)
        self.assertEqual(self.check(["tests/validate.py"]), {"selector","package"})
        self.assertEqual(set(validate.UNITS),
                         {p.removeprefix("test_").removesuffix(".py") for p in
                          (f.name for f in (validate.ROOT/"tests").glob("test_*.py"))
                          if p!="test_validation.py"})

    def test_native_coordination_selection(self):
        for path in ("src/campaign_scope_native.php", "tests/qualify_native_coordination.py",
                     "tests/fixtures/native_coordination.php"):
            with self.subTest(path=path):
                self.assertEqual(self.check([path]), validate.COORD | ({"package"} if path.endswith(".php") else set()))
        self.assertIn("coordination", self.check(["src/planning.php"]))
        with self.assertRaisesRegex(ValueError, "needs --native"):
            validate.run(validate.select(["tests/qualify_native_coordination.py"]), None)

    def test_update_dependency_selection(self):
        for path in ("scripts/bootstrap.php", "scripts/update.php",
                     "src/update_bootstrap.php", "src/update_operation.php",
                     "src/update_package.php", "src/update_releases.php",
                     "src/update_state.php", "src/update_target.php",
                     "src/update_files.php", "scripts/build_release.py"):
            with self.subTest(path=path):
                self.assertEqual(self.check([path]), validate.UPDATE | {"package"})
        for path in ("tests/qualify_update_adoption.py",
                     "tests/qualify_legacy_bootstrap.py",
                     "tests/qualify_update_operation.py",
                     "tests/fixtures/update_browser.cjs"):
            self.assertEqual(self.check([path]), validate.COORD)
        # Gate and common runtime changes still require broad coverage.
        self.assertEqual(self.check(["src/runtime_gate.php"]), validate.ALL - {"intelligence"})

    def test_comments_are_not_string_or_syntax_changes(self):
        cases=[
            ("x.php",b"<?php\nreturn 1;\n",b"<?php\n// Comment\nreturn 1;\n",True),
            ("x.php",b'<?php echo "one";',b'<?php echo "two";',False),
            ("x.php",b"<?php return __LINE__;",b"<?php\nreturn __LINE__;",False),
            ("x.php",b"<?php return 1;",b"<?php return (1;",False),
            ("x.py",b"x=1\n",b"# comment\nx = 1\n",True),
            ("x.py",b"x='one'\n",b"x='two'\n",False),
            ("x.py",b"x=1\n",b"x=\n",False),
            ("x.py",None,b"x=1\n",False)]
        for path,a,b,expected in cases:
            with self.subTest(path=path,after=b):
                self.assertEqual(validate.comment_only(path,a,b),expected)

    def test_git_changes_deletion_rename_untracked_and_dependency(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)
            def git(*args):
                return subprocess.check_output(["git","-C",str(root),*args],stderr=subprocess.DEVNULL)
            git("init","-q")
            git("config","user.name","fixture")
            git("config","user.email","fixture@example.invalid")
            (root/"README.md").write_text("old")
            (root/"a.php").write_text("<?php return 1;")
            (root/".gitignore").write_text("ignored\n")
            git("add",".")
            git("commit","-qm","fixture")
            base=git("rev-parse","HEAD").decode().strip()
            (root/"README.md").write_text("new")
            (root/"a.php").rename(root/"b.php")
            (root/"ignored").write_text("ignore")
            git("add","-A")
            (root/"new.py").write_text("x=1")
            self.assertEqual(validate.changed(base,root),["README.md","a.php","b.php","new.py"])
            self.assertEqual(validate.prior(base,"a.php",root),b"<?php return 1;")
            self.assertIsNone(validate.prior(base,"b.php",root))

    def test_cli_plans_from_real_git_diffs(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)
            def git(*args, repo=root):
                return subprocess.check_output(["git","-C",str(repo),*args],stderr=subprocess.DEVNULL)
            def write(path,text):
                p=root/path
                p.parent.mkdir(parents=True,exist_ok=True)
                p.write_text(text)
            git("init","-q")
            git("config","user.name","fixture")
            git("config","user.email","fixture@example.invalid")
            write("README.md","baseline")
            write("src/intelligence.php","<?php\nreturn 1;\n")
            write("src/runtime.php","<?php\nreturn 1;\n")
            write("config/config.example.json","{}")
            write("tests/qualify_growth_refresh.py","setup = True\n")
            (root/"tests").mkdir(exist_ok=True)
            shutil.copyfile(validate.ROOT/"tests/validate.py",root/"tests/validate.py")
            (root/"scripts").mkdir(exist_ok=True)
            shutil.copyfile(validate.ROOT/"scripts/runtime_package.py",root/"scripts/runtime_package.py")
            # Model the repository ignore policy, including imported Python bytecode.
            shutil.copyfile(validate.ROOT/".gitignore",root/".gitignore")
            git("add",".")
            git("commit","-qm","fixture")
            base=git("rev-parse","HEAD").decode().strip()
            def cli(*args, ok=True):
                p=subprocess.run([sys.executable,str(root/"tests/validate.py"),"--base",base,*args],
                                 cwd=root,capture_output=True,text=True)
                self.assertEqual(p.returncode==0,ok,(p.stdout,p.stderr))
                if not ok:return p
                return json.JSONDecoder().raw_decode(p.stdout)[0],p.stdout
            write("README.md","updated")
            plan,output=cli("--run")
            self.assertEqual(plan["checks"],[])
            self.assertNotIn("\nRUN ",output)
            write("src/intelligence.php","<?php\n// note\nreturn 1;\n")
            self.assertEqual(cli()[0]["checks"],[])
            write("src/intelligence.php","<?php\nreturn 2;\n")
            self.assertEqual(set(cli()[0]["checks"]),validate.INTEL|validate.PILOT|{"package"})
            self.assertIn("needs --native",cli("--run",ok=False).stderr)
            git("restore","src/intelligence.php")
            (root/"src/intelligence.php").chmod(0o755)
            self.assertIn("intelligence",cli()[0]["checks"])
            git("restore","src/intelligence.php")
            write("config/config.example.json",'{"example":1}')
            self.assertEqual(cli()[0]["checks"],["package"])
            git("restore","config/config.example.json")
            write("src/runtime.php","<?php\nreturn 2;\n")
            self.assertEqual(set(cli()[0]["checks"]),validate.ALL-{"intelligence"})
            git("restore","src/runtime.php")
            write(".github/workflows/example.yml","name: fixture")
            self.assertEqual(set(cli()[0]["checks"]),validate.ALL)
            (root/".github/workflows/example.yml").unlink()
            write("tests/qualify_growth_refresh.py","setup = False\n")
            self.assertEqual(set(cli()[0]["checks"]),validate.GROWTH|validate.INTEL)
            git("restore","tests/qualify_growth_refresh.py")
            native=root/"native"
            native.mkdir()
            git("init","-q",repo=native)
            git("config","user.name","fixture",repo=native)
            git("config","user.email","fixture@example.invalid",repo=native)
            (native/"library.php").write_text("<?php return 1;")
            git("add",".",repo=native)
            git("commit","-qm","fixture",repo=native)
            nb=git("rev-parse","HEAD",repo=native).decode().strip()
            # Do not count the synthetic nested source as a CRM untracked path.
            (root/".git/info/exclude").write_text("/native/\n")
            self.assertEqual(cli("--native",str(native),"--native-base",nb)[0]["checks"],[])
            (native/"library.php").write_text("<?php return 2;")
            plan=cli("--native",str(native),"--native-base",nb)[0]
            self.assertTrue(plan["native_dependency_changed"])
            self.assertEqual(set(plan["checks"]),validate.ALL)

    def test_focused_fixture_setup_survives_shared_assertion_deduplication(self):
        # A runner/fixture change requires both independent paths. Ordinary
        # mixed runtime changes still execute the shared assertions once.
        p = validate.select(["tests/qualify_growth_refresh.py"])
        self.assertEqual(set(p["checks"]), validate.GROWTH | validate.INTEL)
        for path in validate.FOCUSED_SETUP_INPUTS:
            with self.subTest(path=path):
                self.assertIn("intelligence", self.check([path, "src/state.php"]))
        self.assertNotIn("intelligence", self.check(
            ["src/state.php", "src/intelligence.php"]))
        self.assertNotIn("intelligence", self.check(
            ["src/state.php", "tests/qualify_growth_refresh.py"],
            equivalent=["tests/qualify_growth_refresh.py"]))
        with patch.object(validate.subprocess,"run") as runner, redirect_stdout(io.StringIO()):
            validate.run(p,Path("/trusted/native"))
            commands=[call.args[0] for call in runner.call_args_list
                      if "tests/qualify_growth_refresh.py" in call.args[0]]
            self.assertEqual(commands,[
                [sys.executable,"tests/qualify_growth_refresh.py","/trusted/native","--api"],
                [sys.executable,"tests/qualify_growth_refresh.py","/trusted/native","--intelligence-only","--api"]])
        # A failing focused path must not report a successful selection.
        def execute(args, **kw):
            if "--intelligence-only" in args:
                raise subprocess.CalledProcessError(1,args)
        with patch.object(validate.subprocess,"run",side_effect=execute), redirect_stdout(io.StringIO()) as log:
            with self.assertRaises(subprocess.CalledProcessError):
                validate.run(p,Path("/trusted/native"))
        self.assertNotIn("VALIDATION_SELECTED_PASS",log.getvalue())

    def test_committed_archive_membership_content_and_attributes(self):
        with tempfile.TemporaryDirectory() as tmp:
            root=Path(tmp)
            def git(*args):
                return validate.git(*args,root=root)
            def commit(message):
                git("add",".")
                git("commit","-qm",message)
                return git("rev-parse","HEAD").decode().strip()
            git("init","-q")
            git("config","user.name","fixture")
            git("config","user.email","fixture@example.invalid")
            (root/"scripts").mkdir()
            (root/"src").mkdir()
            (root/"scripts/runtime-files.txt").write_text("api.php\nopenapi.php\nsrc\n")
            members={"api.php":b"<?php /* $Format:%H$ */ return 1;\n",
                     "openapi.php":b"<?php return 1;\n",
                     "src/runtime.php":b"<?php return 2;\n"}
            for f,data in members.items():
                (root/f).write_bytes(data)
            original=commit("runtime")
            self.assertEqual(validate.archive_contents(original,root),members)
            with patch.object(validate,"validate_examples") as examples, redirect_stdout(io.StringIO()) as log:
                self.assertEqual(validate.package(root),set(members))
                archive_root,validated=examples.call_args.args
                self.assertEqual(validated,members)
                self.assertNotEqual(archive_root,root)
                self.assertFalse(archive_root.exists())
            self.assertIn("RUNTIME_PACKAGE_PASS 3 members "+validate.member_digest(members)+" revision "+original,log.getvalue())
            for attribute,message in (
                ("api.php export-ignore\n","membership mismatch"),
                ("openapi.php export-ignore\n","membership mismatch"),
                ("src export-ignore\n","membership mismatch"),
                ("api.php export-subst\n","content mismatch"),
            ):
                with self.subTest(attribute=attribute):
                    (root/".gitattributes").write_text(attribute)
                    revision=commit(attribute.strip())
                    with self.assertRaisesRegex(ValueError,message):
                        validate.archive_contents(revision,root)
                    with patch.object(validate,"validate_examples") as examples:
                        with self.assertRaisesRegex(ValueError,message):
                            validate.package(root)
                        examples.assert_not_called()
                    # A different approved revision has its own manifest,
                    # attributes and archive, independent of current HEAD.
                    self.assertEqual(validate.archive_contents(original,root),members)
            (root/".gitattributes").write_text("README.md export-ignore\n")
            revision=commit("irrelevant attribute")
            self.assertEqual(validate.archive_contents(revision,root),members)
            (root/"api.php").write_text("<?php return 3;\n")
            with patch.object(validate,"validate_examples") as examples, redirect_stdout(io.StringIO()) as log:
                validate.package(root)
                self.assertEqual(examples.call_args.args[0],root)
                self.assertEqual(examples.call_args.args[1]["api.php"],b"<?php return 3;\n")
            self.assertIn("RUNTIME_WORKTREE_PACKAGE_PASS",log.getvalue())
            self.assertNotIn("RUNTIME_PACKAGE_PASS",log.getvalue())
            self.assertEqual(validate.archive_contents(revision,root),members)

    def test_failed_prerequisite_not_success(self):
        with self.assertRaisesRegex(ValueError,"needs --native"):
            validate.run(validate.select(["src/runtime.php"]),None)

    def test_no_execution_for_docs(self):
        with patch.object(validate.subprocess,"run") as runner:
            validate.run(validate.select(["README.md"]),None)
            runner.assert_not_called()


if __name__=="__main__":
    unittest.main()
