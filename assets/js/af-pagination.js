/**
 * Arriendo Fácil — Pagination helper.
 *
 * Exposes window.afPaginate(tbodyId, pagerId, rowSel?) — a client-side paginator
 * that respects the tab-filter (inline display:none) and text-search
 * (af-row-nomatch class) systems already present in admin list views.
 */
(function () {
	'use strict';

	var i18n = window.afPaginationI18n || { prev: 'Anterior', next: 'Siguiente', of: 'de' };
	var PER_PAGE = 20;

	window.afPaginate = function (tbodyId, pagerId, rowSel) {
		var tbody = document.getElementById(tbodyId);
		var pager = document.getElementById(pagerId);
		if (!tbody || !pager) { return; }
		rowSel = rowSel || '[data-tab-group]';
		var page = 1;

		function allRows() {
			return Array.prototype.slice.call(tbody.querySelectorAll(rowSel));
		}

		function filterVisible(rows) {
			return rows.filter(function (r) {
				return r.style.display !== 'none' && !r.classList.contains('af-row-nomatch');
			});
		}

		function render(newPage, animate) {
			var rows = allRows();
			rows.forEach(function (r) { r.classList.remove('af-row-paged'); });

			var visible = filterVisible(rows);
			var total   = visible.length;
			var totalPg = Math.max(1, Math.ceil(total / PER_PAGE));
			page = Math.max(1, Math.min(newPage, totalPg));

			var start  = (page - 1) * PER_PAGE;
			var end    = start + PER_PAGE;
			var onPage = [];

			visible.forEach(function (r, i) {
				if (i < start || i >= end) {
					r.classList.add('af-row-paged');
				} else {
					onPage.push(r);
				}
			});

			if (total <= PER_PAGE) {
				pager.classList.remove('is-visible');
			} else {
				pager.classList.add('is-visible');
				buildControls(totalPg, page, total, start, Math.min(end, total));
			}

			if (animate && onPage.length && window.gsap && window.afMotion && window.afMotion.enabled) {
				window.gsap.fromTo(onPage,
					{ opacity: 0, y: 8 },
					{ opacity: 1, y: 0, duration: 0.22, stagger: 0.025, ease: 'power2.out', clearProps: 'transform,opacity' }
				);
			}
		}

		function buildControls(totalPg, curPg, total, startIdx, endIdx) {
			var prev = curPg === 1;
			var next = curPg === totalPg;
			var pages = [1];
			for (var p = curPg - 2; p <= curPg + 2; p++) {
				if (p > 1 && p < totalPg) { pages.push(p); }
			}
			if (totalPg > 1) { pages.push(totalPg); }
			pages = pages.filter(function (v, i, a) { return a.indexOf(v) === i; }).sort(function (a, b) { return a - b; });

			var phtml = '';
			var prev2 = 0;
			pages.forEach(function (p) {
				if (prev2 && p - prev2 > 1) { phtml += '<span class="af-pagination__ellipsis">…</span>'; }
				phtml += '<button type="button" class="af-pagination__page' + (p === curPg ? ' is-current' : '') + '" data-p="' + p + '">' + p + '</button>';
				prev2 = p;
			});

			pager.innerHTML =
				'<button type="button" class="af-pagination__btn af-pagination__prev" aria-label="' + i18n.prev + '"' + (prev ? ' disabled' : '') + '>' +
				'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M15 18l-6-6 6-6"/></svg></button>' +
				'<div class="af-pagination__pages">' + phtml + '</div>' +
				'<button type="button" class="af-pagination__btn af-pagination__next" aria-label="' + i18n.next + '"' + (next ? ' disabled' : '') + '>' +
				'<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 18l6-6-6-6"/></svg></button>' +
				'<span class="af-pagination__info">' + (startIdx + 1) + '–' + endIdx + ' ' + i18n.of + ' ' + total + '</span>';

			pager.querySelector('.af-pagination__prev').addEventListener('click', function () { goTo(curPg - 1); });
			pager.querySelector('.af-pagination__next').addEventListener('click', function () { goTo(curPg + 1); });
			pager.querySelectorAll('.af-pagination__page').forEach(function (btn) {
				btn.addEventListener('click', function () { goTo(parseInt(btn.getAttribute('data-p'), 10)); });
			});
		}

		function goTo(newPage) {
			var tbl = tbody.closest('table');
			if (tbl) { tbl.scrollIntoView({ behavior: 'smooth', block: 'nearest' }); }
			render(newPage, true);
		}

		function resetPage() {
			window.setTimeout(function () { render(1, true); }, 20);
		}

		var wrap = tbody.closest('.af-section') || document.body;
		var searchInput = wrap.querySelector('[data-af-listfilter]');
		if (searchInput) { searchInput.addEventListener('input', resetPage); }
		var tabsEl = wrap.querySelector('.af-status-tabs');
		if (tabsEl) { tabsEl.addEventListener('click', resetPage); }

		render(1, false);
	};
}());
