"""Private operator CLI helper for disposable CRM fixtures."""
import json
import subprocess
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]


def policy_command(config, command, document=None, code=None, output=None):
    return private_record_command("planning_policy.php", config, command, document, code, output)


def economic_command(config, command, document=None, code=None, output=None):
    return private_record_command("economic_scenarios.php", config, command, document, code, output)


def private_record_command(script, config, command, document=None, code=None, output=None):
    with tempfile.TemporaryDirectory(prefix="crm-policy-fixture-") as tmp:
        args = ["php", str(ROOT/"scripts"/script), str(config), command]
        if command == "import":
            path = Path(tmp)/"policy.json"
            path.write_text(json.dumps(document))
            path.chmod(0o600)
            args.append(str(path))
        elif command == "export":
            args.append(str(output))
        p = subprocess.run(args, text=True, capture_output=True, timeout=30)
        assert "fixture-only" not in p.stdout+p.stderr
        j = json.loads(p.stdout)
        assert all(k not in p.stdout for k in ('"treatment":','"control":','"test_accounts":','"reservations":','"evidence_ref":')), j
        if code is not None:
            assert p.returncode == 1 and not j["ok"] and j["error"]["code"] == code, (j,p.stderr)
        else:
            assert p.returncode == 0 and j["ok"], (j,p.stderr)
        return j
