<?php
/**
 * Cookie consent: one banner for every Bird CMS site, rendered by consent_banner().
 *
 * WHY THIS SHAPE. A tracking tag that loads and then gets "denied" has already set its cookies.
 * So nothing here switches a tag off: a theme marks each tag that needs consent as
 *
 *     <script type="text/plain" data-consent data-src="https://..."></script>
 *     <script type="text/plain" data-consent> ...inline code... </script>
 *
 * The browser does not run text/plain, so the tag stays inert until the visitor presses Accept, and
 * only then is each one turned into a real script. A site without marked scripts never sees the
 * banner, because there is nothing to ask about.
 *
 * The choice lives in localStorage under bird_cookie_consent_v1 ('all' or 'necessary'), the key the
 * older tailwind layout already used, so a choice made before this release still counts.
 * Any element with data-consent-open (a "Cookie settings" link in the footer) opens the banner again.
 *
 * Colours come from --consent-* custom properties so a theme can match its own tokens; the
 * fallbacks are neutral black on white.
 */
?>
<style>
.bird-consent{position:fixed;left:16px;right:16px;bottom:16px;z-index:9999;max-width:960px;margin:0 auto;
  display:none;align-items:center;gap:16px;flex-wrap:wrap;padding:16px 18px;
  background:var(--consent-bg,#fff);color:var(--consent-fg,#111);border:1px solid var(--consent-line,rgba(0,0,0,.12));
  border-radius:var(--consent-radius,14px);box-shadow:0 8px 30px rgba(0,0,0,.12);font:inherit;font-size:14px;line-height:1.45}
.bird-consent.is-open{display:flex}
.bird-consent p{margin:0;flex:1 1 280px}
.bird-consent a{color:inherit;text-decoration:underline;text-underline-offset:3px}
.bird-consent .bc-actions{display:flex;gap:8px;flex-wrap:wrap}
.bird-consent button{font:inherit;font-size:14px;cursor:pointer;padding:8px 16px;border-radius:999px;
  border:1px solid var(--consent-accent,#111);background:transparent;color:var(--consent-fg,#111)}
.bird-consent button.bc-accept{background:var(--consent-accent,#111);color:var(--consent-on-accent,#fff)}
/* Phone: the two buttons share the full width of the card, half each, text centred. */
@media (max-width:600px){
  .bird-consent .bc-actions{flex:1 1 100%;flex-wrap:nowrap}
  .bird-consent button{flex:1 1 0;padding:10px 8px;text-align:center;line-height:1.25}
}
</style>
<?php
// Strings come from consent_banner($text); the defaults live there. Read with ?? so the partial
// still renders if something includes it directly without going through the helper.
$ct = static fn(string $k, string $d): string => htmlspecialchars((string) (($consentText ?? [])[$k] ?? $d), ENT_QUOTES);
?>
<div class="bird-consent" id="bird-consent" role="dialog" aria-live="polite" aria-label="<?= $ct('label', 'Cookie consent') ?>">
  <p><?= $ct('message', 'We use advertising cookies (Google Ads) to measure which ads bring visitors. They load only if you accept.') ?> <a href="<?= $ct('policy_url', '/cookies') ?>"><?= $ct('policy_label', 'Cookie policy') ?></a></p>
  <div class="bc-actions">
    <button type="button" class="bc-decline" data-consent-choice="necessary"><?= $ct('essential', 'Use essential only') ?></button>
    <button type="button" class="bc-accept" data-consent-choice="all"><?= $ct('accept', 'Accept all cookies') ?></button>
  </div>
</div>
<script>
(function () {
  var KEY = 'bird_cookie_consent_v1';
  var box = document.getElementById('bird-consent');
  if (!box) return;

  function read() { try { return localStorage.getItem(KEY); } catch (e) { return null; } }
  function write(v) { try { localStorage.setItem(KEY, v); } catch (e) { /* private mode: ask again next page */ } }

  // Each marked script is turned into a real one exactly once, in document order.
  function enable() {
    var list = document.querySelectorAll('script[type="text/plain"][data-consent]');
    for (var i = 0; i < list.length; i++) {
      var old = list[i], s = document.createElement('script');
      if (old.getAttribute('data-src')) { s.src = old.getAttribute('data-src'); s.async = true; }
      else { s.text = old.text; }
      old.parentNode.replaceChild(s, old);
    }
  }

  function open() { box.classList.add('is-open'); }
  function choose(v) {
    write(v);
    box.classList.remove('is-open');
    if (v === 'all') { enable(); }
    // 'necessary' after an earlier 'all': tags already running cannot be unloaded from this page,
    // so reload once to come back without them.
    else if (window.__birdConsentEnabled) { location.reload(); }
    if (v === 'all') window.__birdConsentEnabled = true;
  }

  box.addEventListener('click', function (e) {
    var v = e.target.getAttribute && e.target.getAttribute('data-consent-choice');
    if (v) choose(v);
  });
  document.addEventListener('click', function (e) {
    var t = e.target.closest ? e.target.closest('[data-consent-open]') : null;
    if (t) { e.preventDefault(); open(); }
  });

  var stored = read();
  var hasTags = document.querySelector('script[type="text/plain"][data-consent]');
  if (stored === 'all') { enable(); window.__birdConsentEnabled = true; }
  else if (!stored && hasTags) { open(); }
})();
</script>
