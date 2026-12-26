/**
 * Affynor Connect — attribution pixel.
 * Uses per-ref short-lived signed tokens; never exposes a server secret.
 */
(function () {
  var S = window.AFFYNOR && window.AFFYNOR.endpoint || "https://affynor.com/store/pixel";
  var T = window.AFFYNOR && window.AFFYNOR.tokenEndpoint || "https://affynor.com/store/pixel-token";
  // Modelo B (last-click): only attribute a purchase within this window of the
  // real ad click. affynor_rt is stamped only when the ref arrives via URL.
  var ATTRIBUTION_WINDOW_MS = 7 * 24 * 60 * 60 * 1000;
  // Last PAID click de-duplication: a later click from another paid channel
  // (the merchant's own ads, another affiliate network, utm_medium=cpc...) that
  // arrives WITHOUT affynor_ref owns the last click, so AFFYNOR's ref is
  // cleared and the merchant never pays twice for the same sale. Organic,
  // direct and email return visits keep AFFYNOR's credit. Same rule as the
  // manual snippet (app/src/lib/store-pixel-snippet.ts).
  var PAID_CLICK_IDS = ["gclid", "gbraid", "wbraid", "dclid", "msclkid", "fbclid", "ttclid",
    "twclid", "li_fat_id", "epik", "ScCid", "awc", "irclickid", "cjevent"];
  var PAID_MEDIUMS = ["cpc", "ppc", "cpm", "cpa", "cpv", "paid", "paidsearch", "paid_search",
    "paid-search", "paidsocial", "paid_social", "paid-social", "display", "affiliate", "retargeting"];
  function competingPaidClick() {
    try {
      var p = new URLSearchParams(window.location.search);
      if (p.get("affynor_ref")) { return false; }
      for (var i = 0; i < PAID_CLICK_IDS.length; i++) {
        if (p.get(PAID_CLICK_IDS[i])) { return true; }
      }
      return PAID_MEDIUMS.indexOf(String(p.get("utm_medium") || "").toLowerCase()) !== -1;
    } catch (e) { return false; }
  }
  function clearRef() {
    try {
      document.cookie = "affynor_ref=; path=/; max-age=0; SameSite=Lax";
      document.cookie = "affynor_rt=; path=/; max-age=0; SameSite=Lax";
    } catch (e) {}
  }

  // No tracking without a configured consent manager. WP Consent API by itself
  // defaults to allowing consent, so require an actual consent type as well.
  function hasMarketingConsent() {
    return typeof window.wp_get_consent_type === "function" &&
      Boolean(window.wp_get_consent_type()) &&
      typeof window.wp_has_consent === "function" &&
      window.wp_has_consent("marketing") === true;
  }

  function getParam() {
    try { return new URLSearchParams(window.location.search).get("affynor_ref"); }
    catch (e) { return null; }
  }
  function getCookie(n) {
    try {
      var parts = document.cookie.split("; ");
      for (var i = 0; i < parts.length; i++) {
        if (parts[i].indexOf(n + "=") === 0) {
          return decodeURIComponent(parts[i].slice(n.length + 1));
        }
      }
    } catch (e) {}
    return null;
  }

  function fire(o) {
    if (!hasMarketingConsent() || !o || !o.id) { return; }
    var ref = getParam() || getCookie("affynor_ref");
    if (!ref) { return; }
    // Last-click window: a purchase outside it is not AFFYNOR-driven, so it is
    // not attributed (and not billed). affynor_rt is the last real ad click.
    var rt = Number(getCookie("affynor_rt"));
    if (!rt || (Date.now() - rt) > ATTRIBUTION_WINDOW_MS) { return; }
    // The public endpoint mints a token only for a live, enabled store ref.
    // Failure skips telemetry without interrupting checkout.
    return fetch(T + "?ref=" + encodeURIComponent(ref), { cache: "no-store", credentials: "omit" })
      .then(function (response) {
        if (!response.ok) { throw new Error("pixel token unavailable"); }
        return response.json();
      })
      .then(function (data) {
        if (!hasMarketingConsent() || !data || !data.ok || data.ref_code !== ref || !data.token) { return; }
        return fetch(S, {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          credentials: "omit",
          body: JSON.stringify({
            order_id: o.id,
            revenue_cents: Math.round(parseFloat(o.total || "0") * 100) || 0,
            currency: o.currency || "EUR",
            ref_code: ref,
            token: data.token
          })
        });
      })
      .catch(function () {});
  }
  window.affynorPixel = fire;

  function scan() {
    var el = document.getElementById("affynor-order");
    if (el) {
      fire({
        id: el.getAttribute("data-affynor-order-id"),
        total: el.getAttribute("data-affynor-order-total") || "0",
        currency: el.getAttribute("data-affynor-order-currency") || "EUR"
      });
    }
  }
  function onConsentChange() {
    if (!hasMarketingConsent()) {
      // A later withdrawal stops telemetry and removes a previously stored ref.
      clearRef();
      return;
    }
    if (competingPaidClick()) { clearRef(); }
    // Only a real ad click (ref in the URL) (re)stamps the ref and its click
    // time; a plain page load with a stored cookie does not reset the window.
    var urlRef = getParam();
    if (urlRef) {
      try {
        document.cookie = "affynor_ref=" + encodeURIComponent(urlRef) + "; path=/; max-age=2592000; SameSite=Lax";
        document.cookie = "affynor_rt=" + Date.now() + "; path=/; max-age=2592000; SameSite=Lax";
      } catch (e) {}
    }
    var ref = urlRef || getCookie("affynor_ref");
    if (!ref) { return; }
    // WooCommerce uses /checkout/order-received/<id>/ by default.
    // The server-rendered marker is the signal, not the URL's language/path.
    setTimeout(scan, 400);
  }

  document.addEventListener("wp_listen_for_consent_change", onConsentChange);
  onConsentChange();
})();
