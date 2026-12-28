"""Disposable P12 capability qualification: never loads installed config.

The native source owns all business mutations. Only the fixture initializes
synthetic records and a preference change. No Telegram/provider I/O.
"""
import hashlib
import json
import pathlib
import subprocess
import io
import zipfile
import sys
from native_fixture import optional_insert_fields

ROOT = pathlib.Path(__file__).resolve().parents[1]


def qualify(native, durable_only=False, owner_browser_only=False, stage_reads_only=False, updater_only=False, commercial_contracts_only=False,campaign_comparison_only=False,trial_only=False):
    native = pathlib.Path(native).resolve()
    assert (native / "tools/database_fixture.py").is_file()
    sys.path.insert(0, str(native / "tools"))
    from database_fixture import owned_database, sql_command
    with owned_database() as (work, env):
        db = "achbot_v4_old"
        other = "achbot_v4_new"
        cli = ["mariadb", "--no-defaults", "--protocol=SOCKET",
               "--socket=" + str(work / "mysql.sock"), "-uroot"]
        sql_command(work, env, "CREATE DATABASE growth_coord_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
        subprocess.run(cli + ["growth_coord_fixture"], input=(ROOT / "database/schema.sql").read_bytes(),
                       env=env, check=True, capture_output=True, timeout=30)
        sql_command(work, env, "CREATE USER 'coord_fixture'@'localhost' IDENTIFIED BY 'fixture-only'")
        for schema in (db, other, "growth_coord_fixture"):
            sql_command(work, env, "GRANT SELECT,INSERT,UPDATE,DELETE ON " + schema + ".* TO 'coord_fixture'@'localhost'")
        def sql(q, schema=db):
            return sql_command(work, env, q, schema)
        sql("UPDATE users SET step='none',marketing_consent=0,marketing_revision=1,marketing_changed_at=UTC_TIMESTAMP(6)")
        sql("UPDATE users SET marketing_consent=1 WHERE userid=1001")
        uc,uv=optional_insert_fields(sql,"users",refcode="'0'")
        sql(f"INSERT INTO users(userid,name,username,wallet,date,first_start,marketing_consent,marketing_revision,marketing_changed_at{uc}) VALUES "
            f"(1002,'Selected','fixture',50000,'1700000000','sent',0,1,UTC_TIMESTAMP(6){uv}),"
            f"(1003,'Control','fixture',50000,'1700000000','sent',1,1,UTC_TIMESTAMP(6){uv})")
        states=dict(sellState='on',walletState='on',remark='digits',agencyState='on',agencyPlanDiscount='off',
                    plandelkhahState='on',gbPrice=11,dayPrice=21,individualExistence='on',
                    renewAccountState='on',increaseTimeState='on',increaseVolumeState='on',renewAutoState='on',
                    cartToCartState='on')
        sql(f"""INSERT INTO setting(type,value) VALUES ('BOT_STATES','{json.dumps(states)}');
            INSERT INTO server_info(id,title,ucount,remark,flag,active,state) VALUES (2,'Fixture server','100','fixture','',1,1);
            INSERT INTO server_categories(id,title,active) VALUES (1,'Fixture category',1);
            INSERT INTO server_config(id,panel_url,type,username,password,provider_connection_id,provider_instance_key,provider_version,provider_enabled)
                VALUES (2,'https://fixture.invalid','pasarguard','fixture','fixture-key',2,REPEAT('a',32),'5.5.1',1);
            INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids)
                VALUES (7,1,2,'fixture',2592000,2147483648,100,'fixture',1,'1700000000','[1]');""")
        def connection(schema):
            return dict(host="localhost", database=schema, user="coord_fixture",
                        password="fixture-only", socket=str(work / "mysql.sock"))
        def schema_digest(schema, data_only=False):
            dump = subprocess.check_output(["mariadb-dump", "--no-defaults", "--skip-dump-date", "--skip-comments",
                                          "--protocol=SOCKET", "--socket=" + str(work / "mysql.sock"),
                                          "-uroot", * (["--no-create-info","--skip-triggers"] if data_only else []), schema], env=env, timeout=30)
            return hashlib.sha256(dump).hexdigest()
        initial = schema_digest(other)
        # Outcome adapter also uses installed baseInfo for Native evidence.
        # Build a synthetic installation inside the owned fixture; never
        # add a private config to the supplied Native checkout.
        archive=subprocess.check_output(["git","-C",str(native),"archive","--format=zip","HEAD"],env=env,timeout=30)
        def installation(name,schema):
            root=work/name
            root.mkdir()
            with zipfile.ZipFile(io.BytesIO(archive)) as z:
                assert all(not pathlib.Path(n).is_absolute() and ".." not in pathlib.Path(n).parts for n in z.namelist())
                z.extractall(root)
            (root/"baseInfo.php").write_text("<?php $dbName='"+schema+"';$dbUserName='coord_fixture';$dbPassword='fixture-only';$admin=9001;")
            return root
        installed=installation("native-installation",db)
        source = connection(db)
        payload = dict(native=str(installed), socket=str(work / "mysql.sock"), source=source,
                       crm=dict(analytics=connection("growth_coord_fixture"),
                                instances=dict(fixture=dict(name="Fixture", native_root=str(installed), source=source))))
        proc = subprocess.run(["php", str(ROOT / "tests/fixtures/native_coordination.php")],
                              input=json.dumps(payload), text=True, env=env, capture_output=True, timeout=120)
        print(proc.stdout, end="")
        if proc.returncode:
            raise RuntimeError(proc.stderr[-5000:])
        result = json.loads(next(line[7:] for line in proc.stdout.splitlines() if line.startswith("RESULT ")))
        for key in ("broadcast", "occurrence"):
            recipients = sql("SELECT userid FROM broadcast_recipients WHERE broadcast_id=%d ORDER BY userid" % result[key])
            assert recipients.strip().split() == ["1001", "1002"], recipients
        assert sql("SELECT COUNT(*) FROM send_list WHERE automation_id=%d" % result["automation"]).strip() == "1"
        from qualify_campaign_operations import qualify_operations
        # Register a genuinely independent installation before the authenticated
        # qualification. The existing direct Native phase remains unchanged.
        assert schema_digest(other)==initial
        peer=installation("native-peer",other)
        payload["crm"]["instances"]["peer"]=dict(name="Peer fixture",native_root=str(peer),source=connection(other))
        def stage_reads():
            from qualify_campaign_stage_reads import qualify_stage_reads
            qualify_stage_reads(work,env,payload,lambda:schema_digest(db),lambda:schema_digest(other),
                                lambda:schema_digest("growth_coord_fixture"),result)
        if stage_reads_only:
            stage_reads()
            return
        if owner_browser_only or campaign_comparison_only:
            from qualify_owner_browser import qualify_focused_owner_browsers
            qualify_focused_owner_browsers(work,env,payload,sql,lambda:schema_digest(db),lambda:schema_digest(other),result,campaign_comparison_only=campaign_comparison_only)
            return
        if updater_only:
            from qualify_durable_operations import qualify_migration
            qualify_migration(work,env,payload,sql,lambda:schema_digest(db),lambda:schema_digest(other))
            print("FOCUSED_UPDATER_PASS actual managed update and recovery fixture",flush=True)
            return
        if not durable_only:
            qualify_operations(work,env,payload,sql,lambda:schema_digest(db),lambda:schema_digest(other),initial,other,result,commercial_contracts_only=commercial_contracts_only,trial_only=trial_only)
            if commercial_contracts_only or trial_only: return
            print("P12_NATIVE_CAPABILITIES_PASS")
        from qualify_durable_operations import qualify_durable
        qualify_durable(work,env,payload,sql,lambda:schema_digest(db),lambda:schema_digest(other),result,
                        lambda:schema_digest(db, data_only=True))
        if not durable_only: stage_reads()


if __name__ == "__main__":
    qualify(sys.argv[1], durable_only="--durable-only" in sys.argv[2:],
            owner_browser_only="--owner-browser-only" in sys.argv[2:],
            stage_reads_only="--stage-reads-only" in sys.argv[2:],
            trial_only="--trial-only" in sys.argv[2:],
            updater_only="--updater-only" in sys.argv[2:],
            commercial_contracts_only="--commercial-contracts-only" in sys.argv[2:],
            campaign_comparison_only="--campaign-comparison-only" in sys.argv[2:])
