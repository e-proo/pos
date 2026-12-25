#!/usr/bin/env python3
"""Shadow-only proof with actual same-run GitHub needs results; no release authority."""
import json
import os

def required_succeeded(required, observed):
    """A future always-running gate must get observed from its own needs context."""
    if not required or len(set(required)) != len(required) or not isinstance(observed, dict):
        return False
    for name in required:
        row = observed.get(name)
        if not isinstance(row, dict) or row.get("result") != "success":
            return False
    return True

def main():
    # Refuse synthetic successes if invoked as the actual hosted rehearsal.
    if os.environ.get("GITHUB_ACTIONS") == "true":
        observed = json.loads(os.environ["NEEDS_JSON"])
        if set(observed) != {"shadow", "deliberately-skipped"}:
            raise AssertionError("unexpected actual needs inventory")
        assert observed["deliberately-skipped"]["result"] == "skipped"
        assert required_succeeded(["shadow"], observed), "real required shadow suite failed"
        assert not required_succeeded(["shadow","deliberately-skipped"], observed), "skipped required suite incorrectly passed"
        print("PASS actual GitHub same-run skipped-required negative case; shadow-only rehearsal")
    else:
        observed = {"shadow":{"result":"success"},"deliberately-skipped":{"result":"skipped"}}
        assert required_succeeded(["shadow"],observed)
        assert not required_succeeded(["shadow","deliberately-skipped"],observed)
        for result in ("failure","cancelled","skipped","neutral",None):
            assert not required_succeeded(["shadow"],{"shadow":{"result":result}})
        assert not required_succeeded(["missing"],observed)
        assert not required_succeeded(["shadow","shadow"],observed)
        assert not required_succeeded([],observed)
        print("PASS local decision negative cases; real GitHub rehearsal pending")

if __name__=="__main__":
    main()
