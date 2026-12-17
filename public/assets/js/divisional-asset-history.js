(function () {
  'use strict';
  var body = document.getElementById('ar-movement-body');
  if (!body) return;
  var search = document.querySelector('[data-ar-search]');
  var direction = document.querySelector('[data-ar-direction]');
  var empty = document.querySelector('[data-ar-no-results]');
  function filter() {
    var q = search.value.trim().toLowerCase();
    var count = 0;
    body.querySelectorAll('tr').forEach(function (row) {
      var match = (!q || row.textContent.toLowerCase().includes(q)) && (!direction.value || row.dataset.direction === direction.value);
      row.dataset.filterMatch = String(match);
      row.hidden = !match;
      if (match) count++;
    });
    empty.hidden = count !== 0;
    if (window.ynPager) window.ynPager.update();
  }
  search.addEventListener('input', filter);
  direction.addEventListener('change', filter);
  filter();
})();
