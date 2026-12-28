/* Share button on the product photo: the phone's own share sheet, or a small menu on desktop. */
(function () {
	var data = window.kpShare;
	var photo = document.querySelector('.woocommerce-product-gallery .wd-gallery-images') || document.querySelector('.woocommerce-product-gallery');
	if (!data || !photo) { return; }

	var box = document.createElement('div');
	box.className = 'kp-share';
	box.innerHTML =
		'<button type="button" class="kp-share__btn" aria-label="اشتراک‌گذاری" title="اشتراک‌گذاری">' +
		'<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
		'<circle cx="18" cy="5" r="3"/><circle cx="6" cy="12" r="3"/><circle cx="18" cy="19" r="3"/><path d="M8.6 13.5l6.8 4M15.4 6.5l-6.8 4"/></svg></button>' +
		'<div class="kp-share__menu" hidden>' +
		'<button type="button" class="kp-share__item" aria-live="polite">کپی پیوند</button>' +
		'<a class="kp-share__item" target="_blank" rel="noopener nofollow">تلگرام</a>' +
		'<a class="kp-share__item" target="_blank" rel="noopener nofollow">واتس‌اپ</a></div>';

	var btn = box.querySelector('.kp-share__btn');
	var menu = box.querySelector('.kp-share__menu');
	var copy = menu.querySelector('button');
	var links = menu.querySelectorAll('a');
	links[0].href = 'https://t.me/share/url?url=' + encodeURIComponent(data.url) + '&text=' + encodeURIComponent(data.title);
	links[1].href = 'https://wa.me/?text=' + encodeURIComponent(data.title + '\n' + data.url);

	function toggle(open) {
		menu.hidden = !open;
		btn.setAttribute('aria-expanded', open ? 'true' : 'false');
	}
	toggle(false);

	btn.addEventListener('click', function () {
		if (navigator.share && window.matchMedia('(pointer: coarse)').matches) {
			navigator.share({ title: data.title, url: data.url }).catch(function (e) {
				if (e.name !== 'AbortError') { toggle(true); } // closing the sheet is not a failure
			});
			return;
		}
		toggle(menu.hidden);
	});

	function copied() {
		copy.textContent = 'کپی شد';
		setTimeout(function () { copy.textContent = 'کپی پیوند'; toggle(false); }, 1200);
	}
	function manual() { window.prompt('پیوند را کپی کنید:', data.url); }
	copy.addEventListener('click', function () {
		if (navigator.clipboard) { navigator.clipboard.writeText(data.url).then(copied, manual); } else { manual(); }
	});

	document.addEventListener('click', function (e) { if (!box.contains(e.target)) { toggle(false); } });
	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape' && !menu.hidden) { toggle(false); btn.focus(); }
	});

	if (getComputedStyle(photo).position === 'static') { photo.style.position = 'relative'; }
	photo.appendChild(box);
})();
