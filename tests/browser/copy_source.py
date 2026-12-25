"""Browser test for copy_source(): what really lands in the clipboard.

    pip install playwright && playwright install chromium
    python tests/browser/copy_source.py
"""
import pathlib
import subprocess
import sys

from playwright.sync_api import sync_playwright

ROOT = pathlib.Path(__file__).resolve().parents[2]
URL = "https://example.com/blog/post"
LINE = "Source: My Site, " + URL
LONG = "A sentence that is long enough to matter. " * 6

RENDER = """
namespace App\\Support { final class Config { static function get($k, $d = null) {
    return ['copy_source' => true, 'site_name' => 'My Site'][$k] ?? $d; } } }
namespace { define('ENGINE_THEMES_PATH', $argv[1] . '/themes');
    require $argv[1] . '/app/Support/helpers.php'; echo copy_source(); }
"""
script = subprocess.run(["php", "-r", RENDER, str(ROOT)], capture_output=True, text=True, check=True).stdout

PAGE = f"""<!doctype html><html><head><link rel="canonical" href="{URL}"></head><body>
<p id="long" class="fancy" style="color:red">{LONG}<a href="/about">About</a><button>Share</button></p>
<p id="short">Only a few words.</p>
<ul id="list"><li>{LONG}</li><li>Second item</li></ul>
<pre id="code">{LONG}</pre>
<table id="table"><tr><td>{LONG}</td><td>7</td></tr></table>
<div id="optout" data-no-copy-source><p>{LONG}</p></div>
<textarea id="field">{LONG}</textarea>
{script}</body></html>"""

COPY = """async id => {
  await navigator.clipboard.writeText('');
  const el = document.getElementById(id);
  if (id === 'field') { el.focus(); el.select(); }
  else { document.activeElement.blur(); getSelection().selectAllChildren(el); }
}"""
READ = """async () => {
  const item = (await navigator.clipboard.read())[0], out = {};
  for (const t of item.types) out[t] = await (await item.getType(t)).text();
  return out;
}"""

failed = 0


def check(name, ok):
    global failed
    print(("[OK]   " if ok else "[FAIL] ") + name)
    failed += not ok


with sync_playwright() as p:
    # An optional path to a Chromium that is already installed.
    browser = p.chromium.launch(executable_path=sys.argv[1] if len(sys.argv) > 1 else None)
    context = browser.new_context(permissions=["clipboard-read", "clipboard-write"])
    page = context.new_page()
    page.route("**/*", lambda route: route.fulfill(body=PAGE, content_type="text/html"))
    page.goto(URL + "?utm_source=test#part")

    def copy(element_id):
        page.evaluate(COPY, element_id)
        page.keyboard.press("Control+C")
        return page.evaluate(READ)

    got = copy("long")
    text, html = got["text/plain"], got["text/html"]
    check("long passage: the line is last in plain text", text.endswith("\n\n" + LINE))
    check("long passage: the text itself is unchanged", text.startswith(LONG.strip()))
    check("long passage: a real link in HTML", f'<a href="{URL}">{URL}</a>' in html)
    check("relative links become absolute", 'href="https://example.com/about"' in html)
    check("page styling and buttons are left out", not any(s in html for s in ("fancy", "color:red", "<button")))

    html = copy("list")["text/html"]
    check("a list stays a list", html.count("<ul>") == 1 and html.count("<li>") == 2 and URL in html)

    for element_id in ("short", "code", "table", "optout", "field"):
        text = copy(element_id).get("text/plain", "")
        check(f"{element_id}: copied as it is", bool(text.strip()) and "Source:" not in text)
    browser.close()

sys.exit(1 if failed else 0)
