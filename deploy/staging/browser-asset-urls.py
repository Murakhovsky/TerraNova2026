#!/usr/bin/env python3
"""Extract browser-requested local asset URLs, never importmap specifier keys."""
import json
import sys
from html.parser import HTMLParser
from urllib.parse import urlsplit

class Assets(HTMLParser):
    def __init__(self):
        super().__init__()
        self.urls = set()
        self.importmap = None
        self.maps = 0

    def add(self, value):
        if not isinstance(value, str):
            return
        parsed = urlsplit(value)
        if not parsed.scheme and not parsed.netloc and parsed.path.startswith("/assets/") and parsed.path.endswith((".css", ".js")):
            self.urls.add(parsed.path + ("?" + parsed.query if parsed.query else ""))

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "script":
            self.add(attrs.get("src"))
            if attrs.get("type") == "importmap":
                self.importmap = []
        elif tag == "link" and set((attrs.get("rel") or "").lower().split()) & {"stylesheet", "modulepreload", "preload"}:
            self.add(attrs.get("href"))

    def handle_data(self, data):
        if self.importmap is not None:
            self.importmap.append(data)

    def handle_endtag(self, tag):
        if tag == "script" and self.importmap is not None:
            data = json.loads("".join(self.importmap))
            self.importmap = None
            self.maps += 1
            for value in data.get("imports", {}).values():
                self.add(value)
            for scope in data.get("scopes", {}).values():
                for value in scope.values():
                    self.add(value)

def extract(html):
    parser = Assets()
    parser.feed(html)
    parser.close()
    if not parser.maps or not parser.urls:
        raise ValueError("Expected importmap and browser asset URLs")
    return sorted(parser.urls)

if __name__ == "__main__":
    if sys.argv[1:] == ["--self-test"]:
        sample = """<link rel="stylesheet" href="/assets/main-123.css"><script type="importmap">{"imports":{"/assets/controllers.js":"/assets/controllers-123.js"},"scopes":{"/assets/scope.js":{"alias":"/assets/dep-123.js"}}}</script>"""
        assert extract(sample) == ["/assets/controllers-123.js", "/assets/dep-123.js", "/assets/main-123.css"]
        print("Asset URL extraction regression PASS")
    else:
        print("\n".join(extract(sys.stdin.read())))
