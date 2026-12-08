/**
 * Fernwood Action Center - "I Did It" button, sharing, and progress.
 *
 * - Fetches the current public count on load (the page itself may come from a
 *   page cache, so a count printed into it would be stale).
 * - The button records one anonymous completion, then shows a thank-you and a
 *   Share button. The browser remembers the action is done (localStorage) so a
 *   reload shows the thank-you instead of the button.
 * - Share uses the device's own share sheet where there is one, and copies the
 *   link otherwise. The shared link carries ?via=share; an arrival through it is
 *   counted once and the tag is removed from the address bar.
 *
 * - When the action has a goal, a progress strip at the top of the page shows the
 *   same count as the block, wherever the block itself sits.
 *
 * Nothing about the visitor is sent: only the action ID and the event name.
 */
(function () {
	'use strict';

	var cfg = window.CTA_ENGAGE;
	if (!cfg || !cfg.id) { return; }

	var storeKey = 'fac_done_' + cfg.id;

	function post(event) {
		if (!window.fetch) { return Promise.resolve(null); }
		return fetch(cfg.trackUrl, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ id: cfg.id, event: event }),
			keepalive: true,
			credentials: 'omit'
		}).then(function (r) { return r.ok ? r.json() : null; })
			.catch(function () { return null; });
	}

	function isDone() {
		try { return !!window.localStorage.getItem(storeKey); } catch (e) { return false; }
	}

	function markDone() {
		try { window.localStorage.setItem(storeKey, String(Date.now())); } catch (e) {}
	}

	// A visit through a shared link: count it, then tidy the address bar so a
	// reload or bookmark does not carry the tag.
	(function countShareVisit() {
		if (!window.URLSearchParams || !window.history || !history.replaceState) { return; }
		var params = new URLSearchParams(window.location.search);
		if (params.get('via') !== 'share') { return; }
		post('visit');
		params.delete('via');
		var qs = params.toString();
		history.replaceState(history.state, '', window.location.pathname + (qs ? '?' + qs : '') + window.location.hash);
	})();

	var sel = '[data-cta-id="' + cfg.id + '"]';
	var blocks = document.querySelectorAll('.cta-engage' + sel);
	var strips = document.querySelectorAll('.cta-engage-strip' + sel);
	if (!blocks.length) { return; }

	// Every element that shows the count: the block(s) and the top strip.
	function eachCounter(fn) {
		Array.prototype.forEach.call(blocks, fn);
		Array.prototype.forEach.call(strips, fn);
	}

	// The strip is only there to show progress, so it appears only with a count.
	function syncStrips() {
		Array.prototype.forEach.call(strips, function (s) {
			var wrap = s.querySelector('.cta-engage__progress');
			s.hidden = !wrap || wrap.hidden;
		});
	}

	function hideStripJump() {
		Array.prototype.forEach.call(strips, function (s) {
			var jump = s.querySelector('.cta-engage-strip__jump');
			if (jump) { jump.hidden = true; }
		});
	}

	function format(template, a, b) {
		return template.replace('%1$s', a).replace('%2$s', b).replace('%s', a);
	}

	function showCounts(block, data) {
		if (!data) { return; }
		var wrap = block.querySelector('.cta-engage__progress');
		var text = block.querySelector('.cta-engage__count');
		var bar = block.querySelector('.cta-engage__bar');
		var fill = block.querySelector('.cta-engage__fill');
		if (!wrap || !text) { return; }
		if (data.count === null || typeof data.count === 'undefined') {
			wrap.hidden = true;
			return;
		}
		var count = parseInt(data.count, 10) || 0;
		var goal = parseInt(data.goal, 10) || 0;
		var n = count.toLocaleString();
		if (goal > 0) {
			text.textContent = format(count >= goal && cfg.countGoalMet ? cfg.countGoalMet : cfg.countGoal, n, goal.toLocaleString());
			if (bar && fill) {
				fill.style.width = Math.min(100, Math.round(count / goal * 100)) + '%';
				bar.hidden = false;
			}
		} else {
			text.textContent = format(cfg.countOnly, n);
			if (bar) { bar.hidden = true; }
		}
		wrap.hidden = false;
	}

	function showThanks(block, moveFocus) {
		var ask = block.querySelector('.cta-engage__ask');
		var btn = block.querySelector('.cta-engage__done');
		var thanks = block.querySelector('.cta-engage__thanks');
		if (ask) { ask.hidden = true; }
		if (btn) { btn.parentNode.hidden = true; }
		if (thanks) { thanks.hidden = false; }
		if (moveFocus) {
			var t = block.querySelector('.cta-engage__thanks-text');
			if (t) { t.focus(); }
		}
	}

	function status(block, message) {
		var el = block.querySelector('.cta-engage__status');
		if (el) { el.textContent = message; }
	}

	function copyLink(block) {
		var done = function () {
			post('share');
			status(block, cfg.copied);
		};
		var fallback = function () {
			// Show the link in a field the visitor can copy by hand.
			var wrap = block.querySelector('.cta-engage__fallback');
			var label = block.querySelector('.cta-engage__fallback-label');
			var input = block.querySelector('.cta-engage__fallback-input');
			if (label) { label.textContent = cfg.copyFail; }
			if (wrap) { wrap.hidden = false; }
			if (input) {
				input.focus();
				input.select();
				try {
					if (document.execCommand('copy')) { done(); }
				} catch (e) {}
			}
		};
		if (navigator.clipboard && navigator.clipboard.writeText && window.isSecureContext) {
			navigator.clipboard.writeText(cfg.shareUrl).then(done, fallback);
		} else {
			fallback();
		}
	}

	function share(block) {
		if (navigator.share) {
			navigator.share({ title: cfg.title, url: cfg.shareUrl }).then(function () {
				post('share');
				status(block, cfg.shared);
			}, function (err) {
				// Closing the share sheet is not a failure; anything else falls back to copy.
				if (err && err.name === 'AbortError') { return; }
				copyLink(block);
			});
		} else {
			copyLink(block);
		}
	}

	var alreadyDone = isDone();

	Array.prototype.forEach.call(blocks, function (block) {
		block.hidden = false;
		if (alreadyDone) { showThanks(block, false); hideStripJump(); }

		var btn = block.querySelector('.cta-engage__done');
		if (btn) {
			btn.addEventListener('click', function () {
				btn.disabled = true;
				markDone();
				Array.prototype.forEach.call(blocks, function (b) { showThanks(b, b === block); });
				hideStripJump();
				post('done').then(function (data) {
					eachCounter(function (b) { showCounts(b, data); });
					syncStrips();
				});
			});
		}

		var shareBtn = block.querySelector('.cta-engage__share');
		if (shareBtn) {
			shareBtn.addEventListener('click', function () { share(block); });
		}
	});

	if (window.fetch) {
		// Some hosts cache REST GETs at the server and ignore Cache-Control, which
		// served a stale count and goal. A unique query string skips those caches.
		var countUrl = cfg.countUrl + (cfg.countUrl.indexOf('?') === -1 ? '?' : '&') + '_=' + Date.now();
		fetch(countUrl, { credentials: 'omit', cache: 'no-store' })
			.then(function (r) { return r.ok ? r.json() : null; })
			.then(function (data) {
				eachCounter(function (b) { showCounts(b, data); });
				syncStrips();
			})
			.catch(function () {});
	}
})();
