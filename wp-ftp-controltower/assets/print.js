(function () {
  var panels = Array.prototype.slice.call(document.querySelectorAll('details'));
  var opened = [];
  document.querySelector('[data-print]').addEventListener('click', function () {
    window.print();
  });
  window.addEventListener('beforeprint', function () {
    opened = panels.map(function (panel) { return panel.open; });
    panels.forEach(function (panel) { panel.open = true; });
  });
  window.addEventListener('afterprint', function () {
    panels.forEach(function (panel, index) { panel.open = opened[index]; });
  });
})();
