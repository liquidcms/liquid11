"""Find published email addresses on a site (home + contact/about/staff pages).

Usage: python scrape_contacts.py https://example.ca [more urls]  -> CSV on stdout
Read-only, max ~6 pages per site.
"""
import csv, re, sys, urllib.parse, urllib.request, ssl
UA = "Mozilla/5.0 (compatible; LiquidCMS-site-check/1.0)"
CTX = ssl.create_default_context()
EMAIL = re.compile(r"[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}")
KEYS = re.compile(r"contact|about|staff|team|directory|people|web|communications|office", re.I)

def get(url):
    try:
        req = urllib.request.Request(url, headers={"User-Agent": UA})
        with urllib.request.urlopen(req, timeout=15, context=CTX) as r:
            return r.read(600_000).decode("utf-8", "replace"), r.geturl()
    except Exception:
        return "", url

def site_emails(base):
    host = urllib.parse.urlparse(base).hostname.removeprefix("www.")
    root = ".".join(host.split(".")[-2:])
    html, final = get(base)
    links = []
    for href, text in re.findall(r'<a[^>]+href=["\']([^"\'#]+)["\'][^>]*>(.*?)</a>', html, re.I | re.S):
        u = urllib.parse.urljoin(final, href)
        if root in (urllib.parse.urlparse(u).hostname or "") and (KEYS.search(href) or KEYS.search(re.sub("<[^>]+>", "", text))):
            if u not in links:
                links.append(u)
    found = {}
    for page, h in [(final, html)] + [(u, get(u)[0]) for u in links[:5]]:
        h = h.replace("&#64;", "@").replace("[at]", "@")
        for e in EMAIL.findall(h):
            e = e.lower().rstrip(".")
            if e.endswith(root) and not e.endswith((".png", ".jpg")):
                found.setdefault(e, page)
    return found

if __name__ == "__main__":
    w = csv.writer(sys.stdout); w.writerow(["website", "email", "found_on"])
    for s in sys.argv[1:]:
        for e, p in site_emails(s).items():
            w.writerow([s, e, p])
        sys.stdout.flush()
