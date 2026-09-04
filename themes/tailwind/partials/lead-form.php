<?php
/**
 * Opt-in lead capture form (tailwind theme).
 *
 * Batteries-included but NOT auto-rendered anywhere -- include it where you want
 * lead capture:
 *
 *   <?php include __DIR__ . '/../partials/lead-form.php'; ?>
 *
 * Posts JSON to the site-level `/lead-proxy.php` (scaffolded by install-site.sh,
 * signs HMAC, forwards to the backend). Until STATIO_* is set in .env the proxy
 * returns 503 and this form hides itself.
 *
 * Optional overrides (set before include):
 *   $lead_heading, $lead_subheading, $lead_cta, $lead_source
 */
$lead_heading    = $lead_heading    ?? 'Get in touch';
$lead_subheading = $lead_subheading ?? 'Tell us what you need and we will get back to you.';
$lead_cta        = $lead_cta        ?? 'Send';
$lead_source     = $lead_source     ?? 'contact_form';
$lead_id         = 'lead-form-' . substr(md5((string) mt_rand()), 0, 6);
?>
<form id="<?= $lead_id ?>" class="rounded-2xl border border-slate-200 bg-white p-8 shadow-sm dark:border-slate-700 dark:bg-slate-900/80"
      novalidate data-lead-source="<?= htmlspecialchars($lead_source, ENT_QUOTES) ?>">
    <h3 class="text-2xl font-semibold text-slate-900 dark:text-slate-100"><?= htmlspecialchars($lead_heading) ?></h3>
    <p class="mt-2 text-sm text-slate-600 dark:text-slate-400"><?= htmlspecialchars($lead_subheading) ?></p>

    <div class="mt-6 grid gap-4">
        <input name="name" type="text" placeholder="Your name" autocomplete="name"
               class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-base text-slate-900 placeholder:text-slate-400 focus:border-brand-400 focus:outline-none focus:ring-2 focus:ring-brand-200 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100" />
        <input name="email" type="email" placeholder="you@example.com" autocomplete="email" required
               class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-base text-slate-900 placeholder:text-slate-400 focus:border-brand-400 focus:outline-none focus:ring-2 focus:ring-brand-200 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100" />
        <input name="phone" type="tel" placeholder="Phone (optional)" autocomplete="tel"
               class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-base text-slate-900 placeholder:text-slate-400 focus:border-brand-400 focus:outline-none focus:ring-2 focus:ring-brand-200 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100" />
        <textarea name="message" rows="4" placeholder="How can we help?"
                  class="w-full rounded-xl border border-slate-300 bg-white px-4 py-3 text-base text-slate-900 placeholder:text-slate-400 focus:border-brand-400 focus:outline-none focus:ring-2 focus:ring-brand-200 dark:border-slate-600 dark:bg-slate-800 dark:text-slate-100"></textarea>

        <label class="flex items-start gap-2 text-sm text-slate-600 dark:text-slate-400">
            <input name="consent" type="checkbox" value="true" required class="mt-1 h-4 w-4 rounded border-slate-300" />
            <span>I agree to be contacted about my enquiry.</span>
        </label>

        <!-- honeypot: bots fill every field; humans never see this -->
        <input name="_h" type="text" tabindex="-1" autocomplete="off" aria-hidden="true"
               class="absolute left-[-9999px] h-0 w-0 opacity-0" />

        <button type="submit"
                class="w-full rounded-full bg-brand-500 px-5 py-3 text-sm font-semibold text-white transition hover:bg-brand-400 focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-200"><?= htmlspecialchars($lead_cta) ?></button>
    </div>

    <p data-lead-status class="mt-4 hidden text-sm"></p>
</form>
<script>
(function () {
    var form = document.getElementById('<?= $lead_id ?>');
    if (!form) return;
    var status = form.querySelector('[data-lead-status]');
    var btn = form.querySelector('button[type="submit"]');
    var origLabel = btn ? btn.textContent : '';

    function uuid() {
        if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, function (c) {
            var r = Math.random() * 16 | 0, v = c === 'x' ? r : (r & 0x3 | 0x8);
            return v.toString(16);
        });
    }
    function setStatus(msg, ok) {
        if (!status) return;
        status.textContent = msg;
        status.className = 'mt-4 text-sm ' + (ok ? 'text-emerald-600' : 'text-rose-600');
    }
    function statioToken() {
        try {
            var raw = localStorage.getItem('statio-s');
            if (!raw) return '';
            var p = JSON.parse(raw);
            return p && p.token ? p.token : '';
        } catch (_) { return ''; }
    }

    form.addEventListener('submit', async function (e) {
        e.preventDefault();
        var fd = new FormData(form);
        if (!fd.get('email')) { setStatus('Please enter your email.', false); return; }
        if (!form.querySelector('[name=consent]').checked) { setStatus('Please agree to be contacted.', false); return; }

        var payload = {
            request_id: uuid(),
            name: fd.get('name') || '',
            email: fd.get('email') || '',
            phone: fd.get('phone') || '',
            message: fd.get('message') || '',
            consent: 'true',
            source: form.dataset.leadSource || 'contact_form',
            _h: fd.get('_h') || '',
            page: window.location.pathname
        };
        var tok = statioToken();
        if (tok) payload.session_token = tok;

        if (btn) { btn.disabled = true; btn.textContent = 'Sending...'; }
        try {
            var resp = await fetch('/lead-proxy.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(payload)
            });
            if (resp.status === 503) { form.style.display = 'none'; return; } // not provisioned
            var data = await resp.json().catch(function () { return {}; });
            if (resp.ok && (data.ok || data.success || data.lead_id)) {
                form.reset();
                setStatus('Thanks -- we will be in touch shortly.', true);
            } else {
                setStatus('Sorry, something went wrong. Please try again.', false);
            }
        } catch (_) {
            setStatus('Connection error. Please try again.', false);
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = origLabel; }
        }
    });
})();
</script>
