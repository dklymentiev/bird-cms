<?php
/**
 * Source line on copied text, rendered by copy_source() when config('copy_source') is on.
 *
 * A reader who copies a long passage gets one more line at the end of it:
 *
 *     Source: My Site, https://example.com/blog/my-post
 *
 * WHY THIS SHAPE. Changing what people copy is easy to overdo, so the rules lean towards the reader:
 *   - only passages of MIN characters and more: a name, a number or a command is copied as it is;
 *   - never inside code, tables, form fields or [data-no-copy-source];
 *   - the line is visible, never hidden text, and one keystroke removes it;
 *   - nothing is counted and nothing is sent anywhere.
 *
 * Both clipboard formats are written: plain text for chats, and HTML so that an editor gets a real
 * link. Writing either one replaces what the browser would have put there, so the HTML is rebuilt
 * from the selection: page styling dropped, relative addresses made absolute.
 */
$copySource = json_encode(
    ['label' => $label, 'site' => site_name()],
    JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
);
?>
<script>
(function () {
  var SOURCE = <?= $copySource ?>;
  var MIN = 200;
  var SKIP = 'pre,code,table,input,textarea,[contenteditable],[data-no-copy-source]';
  var DROP = 'script,style,noscript,template,button,svg,[hidden],[aria-hidden="true"]';
  var KEEP = ['href', 'src', 'alt', 'colspan', 'rowspan'];

  function pageUrl() {
    var link = document.querySelector('link[rel="canonical"]');
    return link ? link.href : location.origin + location.pathname;
  }

  function selectedHtml(range, parent) {
    var box = document.createElement('div');
    // A selection inside one list starts at its items: bring the list itself along.
    var into = /^(UL|OL)$/.test(parent.tagName) ? box.appendChild(parent.cloneNode(false)) : box;
    into.appendChild(range.cloneContents());
    box.querySelectorAll(DROP).forEach(function (el) { el.remove(); });
    box.querySelectorAll('*').forEach(function (el) {
      if (el.hasAttribute('href')) el.setAttribute('href', el.href);
      if (el.hasAttribute('src')) el.setAttribute('src', el.src);
      Array.from(el.attributes).forEach(function (a) {
        if (KEEP.indexOf(a.name) < 0) el.removeAttribute(a.name);
      });
    });
    return box;
  }

  document.addEventListener('copy', function (e) {
    var selection = window.getSelection();
    if (e.defaultPrevented || !e.clipboardData || !selection.rangeCount) return;
    if (e.target.closest && e.target.closest(SKIP)) return;

    var text = selection.toString().trim();
    if (text.length < MIN) return;

    var range = selection.getRangeAt(0);
    var parent = range.commonAncestorContainer;
    if (parent.nodeType !== 1) parent = parent.parentElement;
    if (!parent || parent.closest(SKIP)) return;

    var url = pageUrl();
    var line = SOURCE.label + ': ' + SOURCE.site + ', ';
    var box = selectedHtml(range, parent);
    var p = document.createElement('p');
    var a = document.createElement('a');
    a.href = url;
    a.textContent = url;
    p.append(line, a);
    box.appendChild(p);

    e.clipboardData.setData('text/plain', text + '\n\n' + line + url);
    e.clipboardData.setData('text/html', box.innerHTML);
    e.preventDefault();
  });
})();
</script>
