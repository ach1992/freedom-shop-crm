"""Installed release and staging contract, using an actual committed ZIP
and synthetic official catalog metadata. No installed config or network."""
import copy
import hashlib
import json
import os
from pathlib import Path
import stat
import subprocess
import sys
import tempfile
import unittest
import warnings
import zipfile

ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/"scripts"))
from build_release import build

def digest(raw):
    return hashlib.sha256(raw).hexdigest()

def php(script, value):
    code="require 'src/update_releases.php'; $q=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);try {"+script+"} catch(Throwable $e){echo growthJson(['error'=>$e->getMessage()]);}"
    result=subprocess.run(["php","-r",code],cwd=ROOT,input=json.dumps(value),text=True,capture_output=True,check=True)
    return json.loads(result.stdout)

class UpdatePackageTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.temp=tempfile.TemporaryDirectory(prefix="crm-update-test-")
        cls.root=Path(cls.temp.name)
        cls.assets=cls.root/"assets"
        cls.manifest=build("v0.1.0","HEAD",cls.assets)
        cls.archive=cls.assets/cls.manifest["archive"]["name"]
        cls.manifest_path=cls.assets/"freedom-shop-crm-v0.1.0.manifest.json"
        cls.manifest_raw=cls.manifest_path.read_text()
        cls.sums=(cls.assets/"SHA256SUMS").read_text()
        cls.release=dict(id=321,tag_name="v0.1.0",draft=False,prerelease=False,published_at="2026-01-01T00:00:00Z",
                         assets=[dict(id=i+1,name=p.name,state="uploaded",size=p.stat().st_size,
                                      digest="sha256:"+digest(p.read_bytes())) for i,p in enumerate(sorted(cls.assets.iterdir()))])
    @classmethod
    def tearDownClass(cls):
        cls.temp.cleanup()
    def check(self,script,**q):
        return php(script,dict(raw=self.manifest_raw,sha=digest(self.manifest_raw.encode()),
                    manifest=self.manifest,archive=str(self.archive),release=self.release,sums=self.sums,**q))
    def stage(self,m=None,archive=None):
        stage=Path(tempfile.mkdtemp(dir=self.root,prefix="stage-"))
        if m is None:m=self.manifest
        raw=json.dumps(m)
        r=php("$m=growthUpdateManifest($q['raw'],$q['sha']);echo growthJson(growthUpdateStage($q['archive'],$m,$q['stage']));",
              dict(raw=raw,sha=digest(raw.encode()),archive=str(archive or self.archive),stage=str(stage)))
        return stage,r
    def test_catalog_selection_and_pinned_assets(self):
        rows=[dict(self.release,tag_name=v,id=i+1) for i,v in enumerate(["v0.1.0","v0.10.0","v0.2.0","v1.0.0"])]
        rows[-1]["prerelease"]=True
        result=self.check("$p=growthReleasePin($q['release'],$q['manifest']['commit'],$q['manifest']['tree']);"
             "$p=growthReleaseChecksums($p,$q['sums']);echo growthJson(['next'=>growthReleaseSelect($q['rows'],'v0.1.0')['tag_name'],"
             "'none'=>growthReleaseSelect($q['rows'],'v0.10.0'),'manifest'=>growthReleaseVerifyManifest($q['raw'],$p),'pin'=>$p]);",rows=rows)
        self.assertEqual(result["next"],"v0.10.0")
        self.assertIsNone(result["none"])
        self.assertEqual(result["manifest"],self.manifest)
        self.assertEqual(result["pin"]["repository_id"],1494598954)
        self.assertEqual(result["pin"]["release_id"],321)
        for mutate in (lambda r:r["assets"].pop(),lambda r:r["assets"].append(r["assets"][0]),
                       lambda r:r.update(prerelease=True),lambda r:r["assets"][0].update(digest="invalid")):
            row=copy.deepcopy(self.release);mutate(row)
            r=php("echo growthJson(growthReleasePin($q['release'],$q['commit']));",
                  dict(release=row,commit=self.manifest["commit"]))
            self.assertIn("error",r)
        self.assertEqual(self.check("echo growthJson(growthReleaseChecksums(growthReleasePin($q['release'],$q['manifest']['commit']),str_replace(substr($q['sums'],0,64),str_repeat('0',64),$q['sums'])));")["error"],"release_checksums_mismatch")
        self.assertEqual(self.check("$p=growthReleaseChecksums(growthReleasePin($q['release'],str_repeat('a',40)),$q['sums']);echo growthJson(growthReleaseVerifyManifest($q['raw'],$p));")["error"],"release_manifest_identity_mismatch")
    def test_actual_archive_stage_and_installed_drift(self):
        stage,r=self.stage()
        self.assertTrue(r["verified"],r)
        self.assertEqual(r["members"],len(self.manifest["members"]))
        for name,record in self.manifest["members"].items():
            self.assertEqual(digest((stage/name).read_bytes()),record["sha256"])
            self.assertEqual(stat.S_IMODE((stage/name).stat().st_mode),0o600)
        (stage/"config/config.json").write_text("synthetic private unmanaged")
        r=self.check("echo growthJson(growthUpdateVerifyTree($q['stage'],$q['manifest']));",stage=str(stage))
        self.assertTrue(r["verified"],r)
        (stage/"api.php").write_text("changed")
        r=self.check("echo growthJson(growthUpdateVerifyTree($q['stage'],$q['manifest']));",stage=str(stage))
        self.assertEqual(r["mismatched"],["api.php"])
        (stage/"api.php").unlink()
        (stage/"api.php").symlink_to(self.archive)
        r=self.check("echo growthJson(growthUpdateVerifyTree($q['stage'],$q['manifest']));",stage=str(stage))
        self.assertEqual(r["mismatched"],["api.php"])
        self.assertEqual((stage/"config/config.json").read_text(),"synthetic private unmanaged")
    def test_manifest_rejects_private_member_and_changed_lineage(self):
        m=copy.deepcopy(self.manifest);m["members"]["config/config.json"]={"size":0,"sha256":digest(b"")}
        raw=json.dumps(m)
        self.assertEqual(php("echo growthJson(growthUpdateManifest($q['raw'],$q['sha']));",dict(raw=raw,sha=digest(raw.encode())))["error"],"release_manifest_member_invalid")
        self.assertEqual(self.check("echo growthJson(growthUpdateManifest($q['raw'],str_repeat('0',64)));")["error"],"release_manifest_digest_mismatch")
        self.assertEqual(self.check("$next=$q['manifest'];$next['migrations']['0004_fixture']=str_repeat('a',64);echo growthJson(growthUpdateMigrationLineage($q['manifest'],$next));"),{"0004_fixture":"a"*64})
        self.assertEqual(self.check("$next=$q['manifest'];$k=array_key_first($next['migrations']);$next['migrations'][$k]=str_repeat('0',64);echo growthJson(growthUpdateMigrationLineage($q['manifest'],$next));")["error"],"release_migration_lineage_mismatch")
    def test_corrupt_and_unexpected_archive(self):
        for kind in ("extra","missing","duplicate","changed","symlink"):
            with self.subTest(kind=kind):
                file=self.root/(kind+".zip")
                with zipfile.ZipFile(self.archive) as before,zipfile.ZipFile(file,"w") as after:
                    for entry in before.infolist():
                        if kind=="missing" and entry.filename=="api.php":continue
                        data=before.read(entry.filename)
                        if kind=="changed" and entry.filename=="api.php":data=b"x"*len(data)
                        if kind=="symlink" and entry.filename=="api.php":
                            entry=copy.copy(entry);entry.create_system=3;entry.external_attr=(stat.S_IFLNK|0o777)<<16
                        after.writestr(entry,data)
                    if kind=="extra":after.writestr("config/config.json","synthetic unexpected")
                    if kind=="duplicate":
                        with warnings.catch_warnings():
                            warnings.simplefilter("ignore")
                            after.writestr("api.php",b"x")
                m=copy.deepcopy(self.manifest);m["archive"].update(size=file.stat().st_size,sha256=digest(file.read_bytes()))
                stage,r=self.stage(m,file)
                self.assertIn("error",r)
                self.assertFalse((stage/"config/config.json").exists())
                if kind!="changed":self.assertEqual(list(stage.iterdir()),[])
        changed=self.root/"corrupt.zip";changed.write_bytes(self.archive.read_bytes()+b"x")
        _,r=self.stage(self.manifest,changed)
        self.assertEqual(r["error"],"release_archive_digest_mismatch")
    def test_trusted_release_origins(self):
        urls=["https://api.github.com/repositories/1494598954/releases","https://release-assets.githubusercontent.com/a",
              "http://api.github.com/a","https://api.github.com.evil.invalid/a","https://user@api.github.com/a","https://api.github.com:444/a"]
        r=php("echo growthJson(array_map('growthReleaseTrustedUrl',$q['urls']));",{"urls":urls})
        self.assertEqual(r,[True,True,False,False,False,False])
if __name__=="__main__":unittest.main()
