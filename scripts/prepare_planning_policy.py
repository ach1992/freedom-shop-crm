"""Normalize verified immutable JSON arms into a private CRM planning import document.

Usage: python3 scripts/prepare_planning_policy.py SPEC.json OUTPUT.json
Paths in SPEC are relative to SPEC's directory (or absolute). OUTPUT is a
new private file. No source file is changed and no identities are printed.
"""
import hashlib
import json
import os
from pathlib import Path
import sys


def exact_ids(values):
    if not isinstance(values, list) or any(type(v) is not int or v <= 0 for v in values):
        raise ValueError("invalid_identity_list")
    if len(set(values)) != len(values):
        raise ValueError("duplicate_identity")
    return values


def normalize(spec, base):
    if not isinstance(spec, dict) or type(spec.get("format_version")) is not int or spec["format_version"] != 1:
        raise ValueError("invalid_policy_version")
    sets = spec.get("reservations")
    if sets is not None and not isinstance(sets, list):
        raise ValueError("invalid_reservations")
    reservations = None if sets is None else []
    seen = set()
    for entry in sets if sets is not None else []:
        if not isinstance(entry, dict):
            raise ValueError("invalid_reservation")
        cid = entry["campaign_id"]
        if not isinstance(cid, str) or not cid or cid in seen:
            raise ValueError("invalid_campaign_id")
        seen.add(cid)
        source = entry["source"]
        if not isinstance(source, dict) or not isinstance(source.get("selector"), list):
            raise ValueError("invalid_reservation_source")
        raw = (base / source["path"]).read_bytes()
        if hashlib.sha256(raw).hexdigest() != source["sha256"]:
            raise ValueError("reservation_source_digest_mismatch")
        value = json.loads(raw)
        for selector in source["selector"]:
            value = value[selector]
        if not isinstance(value, dict):
            raise ValueError("invalid_reservation_arms")
        t, c = exact_ids(value["treatment"]), exact_ids(value["control"])
        if set(t) & set(c):
            raise ValueError("reservation_arm_overlap")
        counts = entry.get("expected_counts")
        if counts is not None and counts != {"treatment": len(t), "control": len(c)}:
            raise ValueError("reservation_count_mismatch")
        item = {"campaign_id": cid, "instance": entry["instance"],
                "treatment": t, "control": c}
        if "measurement_end" in entry:
            item["measurement_end"] = entry["measurement_end"]
        reservations.append(item)
    tests = spec.get("test_accounts")
    return {"format_version": 1, "reservations": reservations,
            "test_accounts": None if tests is None else exact_ids(tests),
            "proposals": spec.get("proposals", [])}


def main():
    if len(sys.argv) != 3:
        raise SystemExit(__doc__)
    spec = Path(sys.argv[1]).resolve()
    output = Path(sys.argv[2])
    try:
        result = normalize(json.loads(spec.read_bytes()), spec.parent)
        # Exclusive creation preserves any existing configuration/evidence.
        with os.fdopen(os.open(output, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600),
                       "w", encoding="utf-8") as f:
            json.dump(result, f, indent=2)
            f.write("\n")
    except (OSError, ValueError, KeyError, TypeError, IndexError) as error:
        # No filesystem paths, customer rows or raw JSON in error output.
        print("Planning policy preparation failed:", type(error).__name__, file=sys.stderr)
        return 1
    print("Private planning input prepared; verify test identities and proposals before importing into the CRM database.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
