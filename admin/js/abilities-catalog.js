(function() {
	'use strict';

	var filterButtons = document.querySelectorAll('.smac-abilities-filter-btn');
	var cards = document.querySelectorAll('.smac-ability-card');
	var proToggle = document.getElementById('smac-show-pro-abilities');
	var proNote = document.getElementById('smac-pro-abilities-note');
	var currentFilter = 'all';

	function showPro() {
		return !!(proToggle && proToggle.checked);
	}

	function applyFilter() {
		cards.forEach(function(card) {
			var category = card.getAttribute('data-category');
			var visible;

			if ('pro' === category) {
				visible = showPro() && ('all' === currentFilter || 'pro' === currentFilter);
			} else {
				visible = 'all' === currentFilter || category === currentFilter;
			}

			card.style.display = visible ? '' : 'none';
		});

		if (proNote) {
			proNote.style.display = showPro() ? '' : 'none';
		}
	}

	filterButtons.forEach(function(btn) {
		btn.addEventListener('click', function() {
			currentFilter = this.getAttribute('data-filter');

			// Update active button.
			filterButtons.forEach(function(b) { b.classList.remove('active'); });
			this.classList.add('active');

			applyFilter();
		});
	});

	if (proToggle) {
		proToggle.addEventListener('change', applyFilter);
	}
})();
