(() => {
	"use strict";

	const settings = window.tadlSiteStatsTracking;
	if (!settings || settings.host !== window.location.hostname.replace(/\.$/, "") ||
		!/^G-[A-Z0-9]{1,30}$/.test(settings.measurementId) ||
		typeof settings.requireConsent !== "boolean") {
		return;
	}

	const measurementId = settings.measurementId;
	const disableKey = "ga-disable-" + measurementId;
	const googleTagUrl = "https://www.googletagmanager.com/gtag/js";
	let started = false;
	let disabledByConsent = false;

	function hasStatisticsConsent() {
		const needsConsentType = typeof window.wp_consent_type === "undefined";
		if (needsConsentType && window.waitfor_consent_hook) {
			return false;
		}
		const consentType = needsConsentType
			? window.wp_fallback_consent_type
			: window.wp_consent_type;

		// The Consent API also returns true by default in opt-out mode and without a banner.
		return consentType === "optin" &&
			typeof window.wp_has_consent === "function" &&
			window.wp_has_consent("statistics") === true;
	}

	function updateTracking() {
		if (settings.requireConsent && !hasStatisticsConsent()) {
			if (started && window[disableKey] !== true) {
				window[disableKey] = true;
				disabledByConsent = true;
			}
			return;
		}

		if (disabledByConsent) {
			window[disableKey] = false;
			disabledByConsent = false;
		}
		if (started || window[disableKey] === true) {
			return;
		}

		const googleTagScripts = Array.from(document.scripts)
			.filter((script) => script.src.startsWith(googleTagUrl + "?"));
		const alreadyConfigured = Array.isArray(window.dataLayer) &&
			window.dataLayer.some((command) => command && command[0] === "config" && command[1] === measurementId);

		if (alreadyConfigured ||
			googleTagScripts.some((script) => new URL(script.src).searchParams.get("id") === measurementId)) {
			return;
		}

		started = true;
		window.dataLayer = window.dataLayer || [];
		if (typeof window.gtag !== "function") {
			window.gtag = function () {
				window.dataLayer.push(arguments);
			};
		}

		if (googleTagScripts.length === 0) {
			window.gtag("js", new Date());
		}
		window.gtag("config", measurementId, {
			allow_google_signals: false,
			allow_ad_personalization_signals: false
		});

		if (googleTagScripts.length === 0) {
			const script = document.createElement("script");
			script.async = true;
			script.src = googleTagUrl + "?id=" + encodeURIComponent(measurementId);
			document.head.append(script);
		}
	}

	function observeTracking() {
		if (settings.requireConsent) {
			document.addEventListener("wp_consent_type_defined", updateTracking);
			document.addEventListener("wp_listen_for_consent_change", updateTracking);
			window.addEventListener("load", updateTracking, { once: true });
		}
		updateTracking();
	}

	// Let existing head and footer snippets register their Google tags first.
	if (document.readyState === "loading") {
		document.addEventListener("DOMContentLoaded", observeTracking, { once: true });
	} else {
		observeTracking();
	}
})();
