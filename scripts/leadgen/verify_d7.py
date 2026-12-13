"""Check candidate sites for Drupal 7 and record the evidence.

Usage: python verify_d7.py sites.txt > verified.csv
One URL per line in sites.txt. Read-only HTTP GETs, polite timeouts.
"""
import csv, re, sys, datetime, urllib.request, ssl

UA = "Mozilla/5.0 (compatible; LiquidCMS-site-check/1.0)"
CTX = ssl.create_default_context()

def get(url, limit=400_000):
    req = urllib.request.Request(url, headers={"User-Agent": UA})
    try:
        with urllib.request.urlopen(req, timeout=15, context=CTX) as r:
            return r.status, dict(r.headers), r.read(limit).decode("utf-8", "replace"), r.geturl()
    except urllib.error.HTTPError as e:
        return e.code, dict(e.headers or {}), "", url
    except Exception as e:
        return None, {}, str(e), url

def check(url):
    base = url.rstrip("/")
    status, headers, html, final = get(base + "/")
    ev, version = [], ""
    h = {k.lower(): v for k, v in headers.items()}
    gen = h.get("x-generator", "")
    m = re.search(r'<meta[^>]+name=["\']generator["\'][^>]+content=["\']([^"\']+)', html, re.I)
    meta = m.group(1) if m else ""
    for label, val in (("X-Generator header", gen), ("generator meta", meta)):
        mv = re.search(r"Drupal (\d+)", val)
        if mv:
            version = version or mv.group(1)
            ev.append(f"{label}: {val}")
    if re.search(r"/misc/drupal\.js", html):
        ev.append("misc/drupal.js")
        version = version or "7"
    if re.search(r"/sites/(all|default)/(themes|modules)/", html):
        ev.append("sites/all paths")
    cl_status, _, cl, _ = get(base + "/CHANGELOG.txt", 2000)
    mc = re.search(r"Drupal (7\.\d+)", cl or "") if cl_status == 200 else None
    if mc:
        ev.append(f"CHANGELOG.txt: Drupal {mc.group(1)}")
        version = version or "7"
    years = [int(y) for y in re.findall(r"(?:©|&copy;|copyright)\s*(?:\d{4}\s*[-–]\s*)?((?:19|20)\d{2})", html, re.I)]
    footer_year = max(years) if years else ""
    credit = re.search(r"(?:site|website|web site|design(?:ed)?|developed|built|powered)\s+by\s*:?\s*(?:<[^>]+>\s*)*([A-Z][\w&.\- ]{2,40})", html)
    t = re.search(r"<title[^>]*>(.*?)</title>", html, re.I | re.S)
    return {
        "site_title": re.sub(r"\s+", " ", t.group(1)).strip()[:120] if t else "",
        "website": final if status else url,
        "http_status": status or html[:80],
        "version": version,
        "version_evidence": "; ".join(ev),
        "version_checked": datetime.date.today().isoformat(),
        "footer_year": footer_year,
        "footer_credit": credit.group(1).strip() if credit else "",
    }

if __name__ == "__main__":
    sites = [l.strip() for l in open(sys.argv[1]) if l.strip() and not l.startswith("#")]
    w = csv.DictWriter(sys.stdout, fieldnames=["site_title","website","http_status","version","version_evidence","version_checked","footer_year","footer_credit"])
    w.writeheader()
    for s in sites:
        w.writerow(check(s)); sys.stdout.flush()
