"""Tests a built PurgeCloudFlare package on a real MODX site.

run.py <site folder> <stand-in folder> <new package> [<2.1.1 package>]

With the 2.1.1 package: that version first, then the upgrade, going back, and upgrading again.
Without it: the new package alone on a blank site.
"""
import json, pathlib, re, subprocess, sys

site, stand_in, package = map(pathlib.Path, sys.argv[1:4])
old_package = pathlib.Path(sys.argv[4]) if len(sys.argv) > 4 else None
root, requests_log = pathlib.Path(__file__).parent.parent, stand_in / "requests.jsonl"
signature = package.name[: -len(".transport.zip")]
version = signature.split("-")[1]
MODX_COM_NAME = "CloudFlare API Integration"  # what modx.com calls it; added by hand, a package is named after its file
SECRETS = ["good-token", "no-purge-token", "other-zone-token", "wrong-token", "0123456789abcdef", "cfk_test-global-key", "owner@example.test"]
EVENTS = {"PurgeCache": ["OnBeforeCacheUpdate"], "PurgeSingleFile": ["OnDocFormSave"]}
failures, passed = [], 0


def check(label, condition, detail=""):
    global passed
    if condition:
        passed += 1
        print("  ok   " + label)
    else:
        failures.append(label)
        print(f"  FAIL {label}\n       {str(detail)[:2500]}")


def heading(text):
    print("\n" + text, flush=True)


def modx(command, *args):
    """Returns what the command gives back, the log lines about CloudFlare and PHP faults in a plugin, and the API requests."""
    requests_log.write_text("")
    result = subprocess.run(["php", str(root / "tests/site.php"), str(site), command, *map(str, args)], capture_output=True, text=True)
    if "\nJSON:" not in result.stdout:
        sys.exit(f"site.php {command} failed\n{result.stdout[-3000:]}\n{result.stderr[-3000:]}")
    text, out = result.stdout.rsplit("\nJSON:", 1)
    log = [re.sub(r"<[^>]+>", "", line) for line in (text + "\n" + result.stderr).splitlines()]
    log = [line for line in log if re.search(r"cloudflare|PHP fault", line, re.I)]
    return json.loads(out), "\n".join(log), [json.loads(line) for line in requests_log.read_text().splitlines()]


def state():
    return modx("state")[0]


def by_name(now):
    return {p["name"]: p for p in now["plugins"]}


def settings(**values):
    for key, value in values.items():
        modx("set", "cloudflare." + key, value)


def purges(calls):
    return [c["body"] for c in calls if c["path"] == "/client/v4/zones/zone1/purge_cache" and c["method"] == "POST"]


def check_installed(listed_as):
    now, plugins = state(), by_name(state())
    check("two plugins, one of each", sorted(p["name"] for p in now["plugins"]) == sorted(EVENTS), [p["name"] for p in now["plugins"]])
    for name, events in EVENTS.items():
        source = re.sub(r"^<\?php", "", (root / f"elements/plugins/{name}.php").read_text()).strip()
        check(f"{name} is this version's code, on its event, in its category",
              plugins[name]["code"].replace("\r\n", "\n").strip() == source and plugins[name]["events"] == events and plugins[name]["category"] == "CloudFlare" and plugins[name]["description"], plugins[name])
    check("one category and one namespace", (now["categories"], now["namespaces"]) == (1, 1), now)
    check("version setting is " + version, now["settings"]["cloudflare.version"] == version, now["settings"])
    check("listed once in the package manager", now.get("listed") == [f"{signature} as {listed_as}"], now.get("listed"))
    check("files are in place", all((site / "core/components/cloudflare" / f).is_file() for f in ("README.md", "LICENSE", "docs/changelog.txt", "elements/plugins/PurgeCache.php")))


def test_behaviour():
    everything, cleared = [{"purge_everything": True}], "CloudFlare: cache for example.test successfully cleared"

    def clear(label, wanted, not_wanted="ERROR"):
        _, log, calls = modx("clear-cache")
        check(label, wanted in log and (not not_wanted or not_wanted not in log), log)
        check(label + ": no PHP faults, no credentials in the log", "PHP fault" not in log and not any(s in log for s in SECRETS), log)
        return calls

    heading("Clear Cache")
    settings(api_key="good-token", email_address="", use_dev="0")
    calls = clear("API token: confirms the clear", cleared)
    check("API token: sent as a token, clears everything once", purges(calls) == everything and {c["auth"] for c in calls} == {"token"}, calls)
    settings(email_address="owner@example.test")
    for key in ("0123456789abcdef0123456789abcdef01234", "cfk_test-global-key"):
        settings(api_key=key)
        calls = clear(f"Global API Key ({key[:4]}...): confirms the clear", cleared)
        check("Global API Key: sent as a key, clears everything once", purges(calls) == everything and {c["auth"] for c in calls} == {"key"}, calls)
    settings(api_key="good-token", use_dev="1")
    calls = clear("Development mode: confirms it", "Development mode activated")
    check("Development mode: switched on after the clear", [c["method"] for c in calls] == ["GET", "POST", "PATCH"] and calls[-1]["body"] == {"value": "on"}, calls)
    settings(use_dev="0")

    heading("Clear Cache, when CloudFlare says no")
    for key, message, count in (("wrong-token", "zone lookup failed: Invalid access token (code 9109)", 0), ("other-zone-token", "no active zone found", 0),
                                ("no-purge-token", "cache not cleared: Authentication error (code 10000)", 1), ("", "the cloudflare.api_key setting is empty", 0)):
        settings(api_key=key)
        calls = clear(f"{key or 'no key'}: says why", message, "successfully")
        check(f"{key or 'no key'}: {count} purge requests", len(purges(calls)) == count, calls)
    settings(api_key="good-token")
    modx("set-web", "cf_skip", "1")
    _, log, calls = modx("clear-cache")
    check("cf_skip: nothing sent, nothing logged", not calls and "CloudFlare" not in log, (calls, log))
    modx("set-web", "cf_skip", "0")

    heading("Saving pages")
    parent = modx("create-page", 0)[0]["id"]
    _, log, calls = modx("save-page", parent)
    files = [p["files"] for p in purges(calls)]
    check("saving a page clears that page only", len(files) == 1 and len(files[0]) == 1 and re.search(rf"[?&]id={parent}$", files[0][0]) and "ERROR" not in log and "PHP fault" not in log, (calls, log))
    _, log, calls = modx("create-page", parent)
    files = [p["files"] for p in purges(calls)]
    check("a new page clears its parent", len(files) == 1 and re.search(rf"[?&]id={parent}$", files[0][0]) and "ERROR" not in log and "PHP fault" not in log, (calls, log))
    _, log, calls = modx("create-page", 0)
    check("a new top-level page clears nothing, without a fault", not purges(calls) and not log, (calls, log))
    settings(api_key="no-purge-token")
    _, log, _ = modx("save-page", parent)
    check("a refused page clear says why", "not cleared: Authentication error (code 10000)" in log and "PHP fault" not in log, log)
    settings(api_key="good-token")


modx("set-web", "http_host", "www.example.test")
if old_package:
    heading("Version 2.1.1")
    modx("install", old_package)
    modx("name-package", old_package.name[: -len(".transport.zip")], MODX_COM_NAME)
    settings(api_key="good-token", email_address="owner@example.test")
    _, log, calls = modx("clear-cache")
    check("the old fault: an API token clears nothing and nothing says so", calls and not purges(calls) and "CloudFlare" not in log, (calls, log))
    before = state()

    heading("Upgrade")
    modx("install", package)
    check_installed(MODX_COM_NAME)
    check("the site's settings are kept", {**state()["settings"], "cloudflare.version": ""} == {**before["settings"], "cloudflare.version": ""}, state()["settings"])

    heading("Going back: Uninstall, with the restore choice")
    modx("uninstall", signature, 2)
    after = state()
    check("2.1.1's plugins and settings are back", by_name(after) == by_name(before) and after["settings"] == before["settings"], after)
    heading("Upgrade again")
else:
    heading("New install")
modx("install", package)
check_installed(MODX_COM_NAME if old_package else "purgecloudflare")

heading("Install again over a disabled plugin")
modx("disable", "PurgeSingleFile", 1)
modx("install", package)
now = by_name(state())
check("the disabled plugin stays disabled, the other stays on", now["PurgeSingleFile"]["disabled"] and not now["PurgeCache"]["disabled"], now)
modx("disable", "PurgeSingleFile", 0)
modx("install", package)
check("once enabled, it stays enabled", not by_name(state())["PurgeSingleFile"]["disabled"])

test_behaviour()

heading("Uninstall")
modx("uninstall", signature, 1)
check("both plugins are gone", not state().get("plugins"), state())

print(f"\n{passed} passed, {len(failures)} failed")
sys.exit(1 if failures else 0)
