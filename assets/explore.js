(() => {
	"use strict";

	async function loadPanel(panel) {
		const link = panel.querySelector("a");
		const status = panel.querySelector("p");
		const query = new URL(link.href).searchParams;
		const endpoint = new URL(window.ajaxurl, window.location.href);
		for (const field of ["start", "end", "explore"]) {
			endpoint.searchParams.set(field, query.get(field));
		}
		link.hidden = true;
		status.hidden = false;
		try {
			const response = await fetch(endpoint, {
				method: "POST",
				body: new URLSearchParams({ action: "tadl_site_stats_panel", nonce: panel.dataset.nonce })
			});
			if (!response.ok) return;
			const result = await response.json();
			if (!result.success || typeof result.data?.html !== "string") return;

			// Use the same escaped WordPress markup as the standalone panel links.
			const markup = new DOMParser().parseFromString(result.data.html, "text/html");
			const target = result.data.rejected ? panel.closest(".site-stats-report") : panel;
			target?.replaceChildren(...markup.body.childNodes);
		} catch {
			// A network failure or an expired session leaves the ordinary link available.
		} finally {
			status.hidden = true;
			link.hidden = false;
		}
	}

	document.querySelectorAll(".site-stats-panel-loader").forEach(loadPanel);
})();
