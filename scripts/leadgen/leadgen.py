"""Lead-gathering batch pipeline: sites -> verified D7 -> contacts -> push.

  python leadgen.py prep  NAME sites.txt [--site prod]  # filter, verify D7, scrape published emails
  python leadgen.py chunk POOL NAME [--limit 25]        # big list: take the next 25 D7 sites from a prepped pool
  (Apollo step, done by Claude with the Apollo connector:
     search people at each domain in NAME/needs-apollo.csv -> NAME/candidates.csv
     python leadgen.py pick NAME                         -> NAME/reveal.csv (who to reveal)
     reveal them, write emails                           -> NAME/revealed.csv)
  python leadgen.py build NAME                          # -> NAME/leads.csv + report
  python leadgen.py push  NAME [--site prod] [--import] # dry run, then import

Batches live in scripts/leadgen/batches/NAME/ (gitignored: names and emails).
"""
import argparse, csv, datetime, html, os, re, sys, urllib.parse
from concurrent.futures import ThreadPoolExecutor

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import verify_d7, scrape_contacts, push_leads

PROVINCES = {"alberta": "AB", "british columbia": "BC", "manitoba": "MB", "new brunswick": "NB",
             "newfoundland and labrador": "NL", "nova scotia": "NS", "northwest territories": "NT",
             "nunavut": "NU", "ontario": "ON", "prince edward island": "PE", "quebec": "QC",
             "québec": "QC", "saskatchewan": "SK", "yukon": "YT"}
# Title ranking: who should get the intro. Higher is better; 0 = don't use.
PRIMARY = [(r"web ?master|web (services|manager|development|developer|administrator|team|content)|digital (services|director|manager|strategy)|director of web|head of web|drupal", 100),
           (r"\b(cio|cto)\b|chief (information|technology|digital)|director.*(information technology|\bit\b)|\bit (director|manager)", 80),
           (r"information technology|\bit\b|systems|technolog", 60)]
CC = [(r"communications|marketing|digital|web|content", 70),
      (r"executive director|\bceo\b|president|general manager|director general", 50)]
GENERIC = ["webmaster", "web", "website", "digital", "communications", "comms", "marketing", "it", "info", "contact", "office", "general", "admin"]

def norm_site(u):
    h = urllib.parse.urlparse(u if "//" in u else "https://" + u).hostname or ""
    return h.lower().removeprefix("www.")

def bdir(name):
    d = os.path.join(HERE, "batches", name); os.makedirs(d, exist_ok=True); return d

def read(path):
    return list(csv.DictReader(open(path, encoding="utf-8-sig"))) if os.path.exists(path) else []

def write(path, rows, fields):
    with open(path, "w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=fields, extrasaction="ignore"); w.writeheader(); w.writerows(rows)

def rank(title, table):
    t = (title or "").lower()
    if re.search(r"\b(intern|student|assistant to|volunteer|seeking|aspiring|librarian|fundraising|recruitment)\b", t):
        return 0
    base = max([s for rx, s in table if re.search(rx, t)] or [0])
    if base and re.search(r"\b(director|head|chief|manager|lead|vice president|vp)\b", t):
        base += 15  # seniority: decision makers first
    return base

def site_status(site):
    base, key = push_leads.load(site)
    st, status = push_leads.call(base, key, "/api/leads/status")
    if st != 200:
        sys.exit(f"status from {site}: HTTP {st} {status.get('error')}")
    return status

# ---------------------------------------------------------------- prep
def prep(a):
    d = bdir(a.name)
    status = site_status(a.site)
    known = {norm_site(s) for s in status["known_sites"]}
    sup_dom = {x.lower() for x in status["suppressed_domains"]}
    seen, sites, skipped = set(), [], []
    for line in open(a.sites, encoding="utf-8-sig"):
        u = line.split("#")[0].strip().split(",")[0].strip()
        if not u or u.startswith("#") or u.lower() in ("url", "website", "domain"):
            continue
        s = norm_site(u)
        if not s or s in seen:
            continue
        seen.add(s)
        if s in known:
            skipped.append((s, "already a lead"))
        elif any(s == x or s.endswith("." + x) for x in sup_dom):
            skipped.append((s, "suppressed domain"))
        else:
            sites.append("https://" + (u.split("//")[-1].split("/")[0] if "//" in u else u.split("/")[0]))
    print(f"{len(seen)} sites in list, {len(skipped)} skipped (already leads / suppressed), checking {len(sites)}...")
    with ThreadPoolExecutor(6) as ex:
        checked = list(ex.map(verify_d7.check, sites))
    fields = ["site_title", "website", "http_status", "version", "version_evidence", "version_checked", "footer_year", "footer_credit"]
    write(os.path.join(d, "verified.csv"), checked, fields)
    d7 = [r for r in checked if str(r["version"]) == "7"]
    blocked = [r for r in checked if not r["version"] and str(r["http_status"]) != "200"]
    print(f"D7 confirmed: {len(d7)}; not D7: {len(checked) - len(d7) - len(blocked)}; unreachable/blocked: {len(blocked)} (see verified.csv)")
    sup_em = {x.lower() for x in status["suppressed_emails"]}
    pub = []
    def scrape(r):
        try:
            return [(r["website"], e, p) for e, p in scrape_contacts.site_emails(r["website"]).items()]
        except Exception:
            return []
    with ThreadPoolExecutor(6) as ex:
        for found in ex.map(scrape, d7):
            pub += [{"domain": norm_site(w), "email": e, "found_on": p} for w, e, p in found if e not in sup_em]
    write(os.path.join(d, "published.csv"), pub, ["domain", "email", "found_on"])
    write(os.path.join(d, "needs-apollo.csv"),
          [{"domain": norm_site(r["website"]), "site_title": r["site_title"]} for r in d7], ["domain", "site_title"])
    write(os.path.join(d, "skipped.csv"), [{"domain": s, "reason": why} for s, why in skipped], ["domain", "reason"])
    print(f"Published addresses found: {len(pub)} on {len({p['domain'] for p in pub})} sites.")
    print(f"Next: Apollo search for the {len(d7)} domains in {os.path.relpath(os.path.join(d, 'needs-apollo.csv'), HERE)}")

# ---------------------------------------------------------------- pick
def pick(a):
    d = bdir(a.name)
    cands = read(os.path.join(d, "candidates.csv"))  # domain, apollo_id, name, title, org, state, country
    out = []
    by = {}
    for c in cands:
        if c.get("has_email", "1") in ("0", "false", "False"):
            continue  # Apollo has no email for them: a reveal would be wasted
        by.setdefault(c["domain"].lower(), []).append(c)
    for dom, people in by.items():
        p = sorted(people, key=lambda c: -rank(c["title"], PRIMARY))
        chosen = []
        if p and rank(p[0]["title"], PRIMARY):
            chosen.append((p[0], "primary"))
        rest = sorted([c for c in people if all(c is not x for x, _ in chosen)],
                      key=lambda c: -max(rank(c["title"], CC), rank(c["title"], PRIMARY) - 30))
        for c in rest:
            if len(chosen) >= 1 + a.max_cc:
                break
            if max(rank(c["title"], CC), rank(c["title"], PRIMARY)):
                chosen.append((c, "primary" if not chosen else "cc"))
        out += [dict(c, role=role) for c, role in chosen]
    write(os.path.join(d, "reveal.csv"), out, ["domain", "apollo_id", "name", "title", "org", "state", "country", "role"])
    print(f"{len(out)} people to reveal ({len(out)} credits max) across {len({o['domain'] for o in out})} orgs -> reveal.csv")

# ---------------------------------------------------------------- build
def region_for(dom, state, country):
    c = (country or "").lower()
    if c in ("canada", "ca"):
        return "CA-" + PROVINCES.get((state or "").lower(), "") if PROVINCES.get((state or "").lower()) else ""
    if c in ("united states", "us", "usa"):
        return "US"
    if dom.endswith((".edu", ".gov", ".us")):
        return "US"
    return "OTHER" if c else ""

def build(a):
    d = bdir(a.name)
    ver = {norm_site(r["website"]): r for r in read(os.path.join(d, "verified.csv"))}
    pub = {}
    for p in read(os.path.join(d, "published.csv")):
        pub.setdefault(p["domain"], {})[p["email"].lower()] = p["found_on"]
    reveal = {r["apollo_id"]: r for r in read(os.path.join(d, "reveal.csv"))}
    revealed = read(os.path.join(d, "revealed.csv"))  # apollo_id, name, title, email, email_status, catchall, state, country
    today = datetime.date.today().isoformat()
    H = list(push_leads.COLUMNS)
    rows, report = [], []
    orgs = {}
    for r in revealed:
        meta = reveal.get(r["apollo_id"], {})
        dom = (meta.get("domain") or r.get("domain", "")).lower()
        if r.get("email"):
            orgs.setdefault(dom, []).append(dict(meta, **{k: v for k, v in r.items() if v}))
    for dom in [norm_site(w) for w, v in ver.items() if str(v["version"]) == "7"]:
        v = ver[dom]
        people = orgs.get(dom, [])
        published = pub.get(dom, {})
        generic = [e for e in published if e.split("@")[0] in GENERIC]
        if not people and generic:
            # No Apollo person: fall back to the most useful published role address.
            best = sorted(generic, key=lambda e: GENERIC.index(e.split("@")[0]))[0]
            people = [{"name": "", "title": "", "email": best, "role": "primary"}]
        if not people:
            report.append(f"NO CONTACT  {dom}")
            continue
        region = ""
        for p in people:
            region = region or region_for(dom, p.get("state", ""), p.get("country", ""))
        if not region and dom.endswith(".ca"):
            report.append(f"CHECK       {dom}: Canadian site, province unknown (set region on the lead)")
        notes = []
        if v.get("footer_year"):
            notes.append(f"Footer copyright year {v['footer_year']}.")
        if v.get("footer_credit"):
            notes.append(f"Footer credit: {v['footer_credit']} (ignored for targeting).")
        org = (people[0].get("org") or v.get("site_title") or dom).split("|")[0].strip()
        if not any(p.get("role") == "primary" for p in people):
            people[0]["role"] = "primary"
        for i, p in enumerate(people):
            email = p["email"].lower()
            row = {h: "" for h in H}
            row.update({"org name": org, "website": "https://" + dom, "region": region, "version": "7",
                        "version evidence": v["version_evidence"], "version checked": v["version_checked"],
                        "source": a.source, "contact name": p.get("name", ""), "title": p.get("title", ""),
                        "email": email, "status": "new",
                        "primary": "y" if p.get("role") == "primary" else "n",
                        "cc": "y" if p.get("role") == "cc" else ""})
            if email in published:
                row.update({"email source": "Published on site", "consent basis": "published",
                            "consent url": published[email], "consent note": "Address published on the organization's site"})
            else:
                row.update({"email source": "Apollo (" + (p.get("email_status") or "verified") + (", catch-all domain" if p.get("catchall") in ("1", "true", "True") else "") + ")",
                            "email verified": today})
            if i == 0:
                row["notes"] = " ".join(notes)
            rows.append(row)
        report.append(f"LEAD        {dom}: " + ", ".join(f"{p.get('name') or p['email']} ({p.get('role')})" for p in people))
    write(os.path.join(d, "leads.csv"), rows, H)
    open(os.path.join(d, "report.txt"), "w", encoding="utf-8").write("\n".join(report) + "\n")
    print("\n".join(report))
    print(f"\n{len({r['website'] for r in rows})} leads, {len(rows)} contacts -> leads.csv")

# ---------------------------------------------------------------- chunk
def chunk(a):
    """Take the next N unprocessed D7 sites from a big prepped pool batch into a new batch."""
    src, d = bdir(a.pool), bdir(a.name)
    done_path = os.path.join(src, "processed.txt")
    done = set(open(done_path, encoding="utf-8").read().split()) if os.path.exists(done_path) else set()
    status = site_status(a.site)
    if not status["gathering_enabled"]:
        sys.exit("Lead gathering is switched off on the site; no batch taken (no credits spent).")
    known = {norm_site(s) for s in status["known_sites"]}
    ver = read(os.path.join(src, "verified.csv"))
    todo = [r for r in ver if str(r["version"]) == "7" and norm_site(r["website"]) not in done | known][: a.limit]
    doms = {norm_site(r["website"]) for r in todo}
    fields = ["site_title", "website", "http_status", "version", "version_evidence", "version_checked", "footer_year", "footer_credit"]
    write(os.path.join(d, "verified.csv"), todo, fields)
    write(os.path.join(d, "published.csv"), [p for p in read(os.path.join(src, "published.csv")) if p["domain"] in doms], ["domain", "email", "found_on"])
    write(os.path.join(d, "needs-apollo.csv"), [{"domain": norm_site(r["website"]), "site_title": r["site_title"]} for r in todo], ["domain", "site_title"])
    with open(done_path, "a", encoding="utf-8") as f:
        f.writelines(x + "\n" for x in sorted(doms))
    left = sum(1 for r in ver if str(r["version"]) == "7") - len(done | doms)
    print(f"{len(todo)} sites moved to batch {a.name}; about {max(left, 0)} D7 sites left in pool {a.pool}.")

def push(a):
    sys.argv = ["push_leads.py", os.path.join(bdir(a.name), "leads.csv"), "--site", a.site] + (["--import"] if a.do_import else [])
    push_leads.main()

if __name__ == "__main__":
    ap = argparse.ArgumentParser()
    sp = ap.add_subparsers(dest="cmd", required=True)
    x = sp.add_parser("prep"); x.add_argument("name"); x.add_argument("sites"); x.add_argument("--site", default="prod"); x.set_defaults(f=prep)
    x = sp.add_parser("chunk"); x.add_argument("pool"); x.add_argument("name"); x.add_argument("--limit", type=int, default=25); x.add_argument("--site", default="prod"); x.set_defaults(f=chunk)
    x = sp.add_parser("pick"); x.add_argument("name"); x.add_argument("--max-cc", type=int, default=1); x.set_defaults(f=pick)
    x = sp.add_parser("build"); x.add_argument("name"); x.add_argument("--source", default="publicwww"); x.set_defaults(f=build)
    x = sp.add_parser("push"); x.add_argument("name"); x.add_argument("--site", default="prod"); x.add_argument("--import", dest="do_import", action="store_true"); x.set_defaults(f=push)
    a = ap.parse_args(); a.f(a)
