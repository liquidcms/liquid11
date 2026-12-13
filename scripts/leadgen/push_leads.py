"""Push a leads CSV to liquidcms.ca through the key-protected import API.

Usage:
  python push_leads.py --site ddev|prod leads.csv            # status + dry run (nothing saved)
  python push_leads.py --site ddev|prod leads.csv --import   # status + dry run + real import

Reads url/key from config.local.ini (gitignored). Stops if lead gathering is
switched off on the site.
"""
import argparse, configparser, csv, io, json, os, sys, urllib.request, urllib.error, ssl

HERE = os.path.dirname(os.path.abspath(__file__))

def call(base, key, path, data=None, ctype=None):
    req = urllib.request.Request(base.rstrip("/") + path, data=data, method="POST" if data is not None else "GET",
                                 headers={"X-Leads-Key": key, "Accept": "application/json", "User-Agent": "liquid-leadgen/1.0", **({"Content-Type": ctype} if ctype else {})})
    ctx = ssl.create_default_context()
    if "ddev.site" in base:
        ctx = ssl._create_unverified_context()  # DDEV's local CA
    try:
        with urllib.request.urlopen(req, timeout=60, context=ctx) as r:
            return r.status, json.loads(r.read() or b"{}")
    except urllib.error.HTTPError as e:
        try:
            return e.code, json.loads(e.read() or b"{}")
        except ValueError:
            return e.code, {"error": e.reason}

def show(result):
    for r in result.get("rows", []):
        notes = "; ".join(r.get("notes", []))
        nid = f" -> lead {r['nid']}" if r.get("nid") else ""
        print(f"  {r['action'].upper():13} {r['org'][:40]:40} {r['site'][:28]:28} {r['contacts']} contact(s){nid}{'  | ' + notes if notes else ''}")
    for w in result.get("warnings", []):
        print("  note:", w)
    print("  counts:", result.get("counts"))

def prepare(text):
    """Canadian contacts whose email came from Apollo and has no consent basis
    get "unpublished_risk_accepted" (Peter's decision, 2026-12-13). Addresses
    found published on the site must already carry "published" + consent url."""
    rows = list(csv.reader(io.StringIO(text)))
    if not rows:
        return text
    head = [h.strip().lower() for h in rows[0]]
    col = {h: i for i, h in enumerate(head)}
    for need in ("consent basis", "consent note"):
        if need not in col:
            rows[0].append(need); col[need] = len(rows[0]) - 1
            for r in rows[1:]:
                r.append("")
    changed = 0
    for r in rows[1:]:
        r += [""] * (len(rows[0]) - len(r))
        region = r[col["region"]].strip().upper() if "region" in col else ""
        src = r[col["email source"]].lower() if "email source" in col else ""
        if region.startswith("CA-") and not r[col["consent basis"]].strip() and "apollo" in src and r[col.get("email", 0)].strip():
            r[col["consent basis"]] = "unpublished_risk_accepted"
            r[col["consent note"]] = (r[col["consent note"]] + " " if r[col["consent note"]] else "") + "Email from Apollo, not found published on the site; sent under accepted CASL risk."
            changed += 1
    if changed:
        print(f"{changed} Canadian Apollo contact(s) marked 'Not published (Apollo; risk accepted)'.")
    out = io.StringIO(); csv.writer(out, lineterminator="\n").writerows(rows)
    return out.getvalue()

COLUMNS = ["org name", "website", "region", "version", "version evidence", "version checked", "source",
           "contact name", "title", "email", "email source", "email verified", "consent basis", "consent url",
           "consent note", "primary", "cc", "status", "notes"]

def load(site):
    cfg = configparser.ConfigParser()
    cfg.read(os.path.join(HERE, "config.local.ini"))
    if site not in cfg or not cfg[site].get("key"):
        sys.exit(f"No url/key for [{site}] in config.local.ini")
    return cfg[site]["url"], cfg[site]["key"]

def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("csv")
    ap.add_argument("--site", default="ddev")
    ap.add_argument("--import", dest="do_import", action="store_true")
    a = ap.parse_args()
    base, key = load(a.site)

    st, status = call(base, key, "/api/leads/status")
    if st != 200:
        sys.exit(f"status: HTTP {st} {status.get('error')}")
    print(f"{base}: gathering {'ON' if status['gathering_enabled'] else 'OFF'}, sending {'ON' if status['sending_enabled'] else 'OFF'}, "
          f"{len(status['known_sites'])} existing leads, {len(status['suppressed_emails'])} suppressed addresses")
    if not status["gathering_enabled"]:
        sys.exit("Lead gathering is switched off on the site; nothing pushed.")

    body = prepare(open(a.csv, encoding="utf-8-sig").read()).encode("utf-8")
    st, res = call(base, key, "/api/leads/import?dry_run=1", body, "text/csv; charset=utf-8")
    if st != 200:
        sys.exit(f"dry run: HTTP {st} {res.get('error')}")
    print("Dry run (nothing saved):"); show(res)
    if not a.do_import:
        return
    st, res = call(base, key, "/api/leads/import", body, "text/csv; charset=utf-8")
    if st != 200:
        sys.exit(f"import: HTTP {st} {res.get('error')}")
    print("Imported:"); show(res)

if __name__ == "__main__":
    main()
